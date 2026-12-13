<?php
// This file is part of mchef - Modular Chef
//
// This CLI script copies the site's database into a new SQLite file that Moodle Playground can load.
// It is run by "mchef database --export-sqlite", which first copies Moodle Playground's SQLite driver files over
// core's copies (lib/dml/sqlite3_pdo_moodle_database.php and lib/ddl/sqlite_sql_generator.php).
//
// Usage: php export_sqlite_mchef.php <moodle-path> <output-file>

define('CLI_SCRIPT', true);
// Stops the export writing cache files into the site's moodledata.
define('CACHE_DISABLE_ALL', true);

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php export_sqlite_mchef.php <moodle-path> <output-file>\n");
    exit(1);
}
list(, $moodlePath, $outFile) = $argv;

if (!is_file($moodlePath . '/config.php')) {
    fwrite(STDERR, "config.php not found in $moodlePath\n");
    exit(1);
}

require($moodlePath . '/config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/dml/sqlite3_pdo_moodle_database.php');

if (file_exists($outFile)) {
    cli_error("Output file already exists: $outFile");
}
// Tables are built from the code's install.xml, so the database must match the code.
$outOfDate = exportSqliteOutOfDateComponents();
if ($outOfDate) {
    cli_error('The code and the database are not at the same version for: ' . implode(', ', $outOfDate) .
        '. Run admin/cli/upgrade.php before exporting.');
}

// Moodle Playground always reads the tables with the mdl_ prefix, whatever the site uses.
$sqliteDB = new sqlite3_pdo_moodle_database();
$sqliteDB->connect('', '', '', '', 'mdl_', ['file' => $outFile]);

$sqliteManager = $sqliteDB->get_manager();
$siteManager = $DB->get_manager();

// Create the tables from each component's install.xml, so keys and indexes match a normal install.
// Core's schema is in lib/db, not in the folder core_component gives for it, so it is listed first.
$xmldbFiles = [$CFG->libdir . '/db/install.xml'];
foreach (core_component::get_component_list() as $components) {
    foreach ($components as $componentDir) {
        $xmldbFiles[] = $componentDir . '/db/install.xml';
    }
}

$tables = [];
foreach ($xmldbFiles as $xmldbFile) {
    if (!is_file($xmldbFile)) {
        continue;
    }
    $xmldb = new xmldb_file($xmldbFile);
    $xmldb->loadXMLStructure();
    $structure = $xmldb->getStructure();
    if (!$structure) {
        continue;
    }
    foreach ($structure->getTables() as $table) {
        $tableName = $table->getName();
        if (isset($tables[$tableName]) || !$siteManager->table_exists($table)) {
            continue;
        }
        $sqliteManager->create_table($table);
        $tables[$tableName] = true;
    }
}

// Tables in the site's database with no install.xml (left by removed plugins, or made outside Moodle): built from
// their columns, with id as the primary key so new rows still get one. A table that cannot be built this way is
// skipped: with no plugin code, the playground does not use it.
foreach ($DB->get_tables(false) as $tableName) {
    if (isset($tables[$tableName])) {
        continue;
    }
    $xmldbTable = new xmldb_table($tableName);
    $hasId = false;
    foreach ($DB->get_columns($tableName, false) as $column) {
        $field = new xmldb_field($column->name);
        $field->setType(exportSqliteFieldType($column->meta_type));
        $field->setLength($column->max_length > 0 ? $column->max_length : null);
        $field->setDecimals($column->scale !== null && $column->scale >= 0 ? $column->scale : null);
        $field->setNotNull($column->not_null);
        $field->setDefault($column->has_default ? $column->default_value : null);
        if ($column->name === 'id') {
            $field->setSequence(true);
            $field->setDefault(null);
            $hasId = true;
        }
        $xmldbTable->addField($field);
    }
    if ($hasId) {
        $xmldbTable->addKey(new xmldb_key('primary', XMLDB_KEY_PRIMARY, ['id']));
    }
    try {
        $sqliteManager->create_table($xmldbTable);
        $tables[$tableName] = true;
        cli_problem("Table $tableName has no install.xml, built from its columns");
    } catch (Throwable $e) {
        cli_problem("Table $tableName has no install.xml and could not be built from its columns, skipped: " .
            $e->getMessage());
    }
}

// Copy the rows, keeping their ids: every foreign key points at one. One transaction, or SQLite commits each row.
// export_table_recordset() reads the table without loading it all into memory.
// Rows are counted as they are copied, so a row added to the site meanwhile does not count as lost.
$counts = [];
$transaction = $sqliteDB->start_delegated_transaction();
foreach (array_keys($tables) as $tableName) {
    $counts[$tableName] = 0;
    $rs = $DB->export_table_recordset($tableName);
    foreach ($rs as $record) {
        $sqliteDB->import_record($tableName, $record);
        $counts[$tableName]++;
    }
    $rs->close();
    if ($counts[$tableName]) {
        mtrace("  $tableName ({$counts[$tableName]} rows)");
    }
}
$transaction->allow_commit();
$sqliteDB->dispose();
// The driver locks the file for its connection, and objects that refer to each other keep that connection open after
// dispose(), so they are freed before the file is opened again.
unset($transaction, $sqliteManager, $sqliteDB, $rs);
gc_collect_cycles();

// A failed commit is not always reported, so count the rows again through a new connection to the file.
$checkDB = new sqlite3_pdo_moodle_database();
$checkDB->connect('', '', '', '', 'mdl_', ['file' => $outFile]);
foreach ($counts as $tableName => $count) {
    $exported = $checkDB->count_records($tableName);
    if ($exported !== $count) {
        $checkDB->dispose();
        unlink($outFile);
        cli_error("Export failed: table $tableName has $exported rows in the SQLite file, $count were copied.");
    }
}
$checkDB->dispose();

mtrace('Exported ' . count($tables) . " tables to $outFile (" . filesize($outFile) . ' bytes)');

/**
 * Find core and plugins whose code version differs from the version in the database.
 *
 * @return array Component names
 */
function exportSqliteOutOfDateComponents() {
    global $CFG;

    $components = [];
    $version = null;
    require($CFG->dirroot . '/version.php');
    if ($version != $CFG->version) {
        $components[] = 'core';
    }
    // List plugins waiting to install, upgrade or downgrade.
    // New plugins have no tables in the database yet.
    $statuses = [
        core_plugin_manager::PLUGIN_STATUS_NEW,
        core_plugin_manager::PLUGIN_STATUS_UPGRADE,
        core_plugin_manager::PLUGIN_STATUS_DOWNGRADE,
    ];
    foreach (core_plugin_manager::instance()->get_plugins() as $plugins) {
        foreach ($plugins as $plugin) {
            if (in_array($plugin->get_status(), $statuses, true)) {
                $components[] = $plugin->component;
            }
        }
    }
    return $components;
}

/**
 * Map a database_column_info meta type to an XMLDB field type.
 *
 * @param string $metaType
 * @return int
 */
function exportSqliteFieldType($metaType) {
    switch ($metaType) {
        case 'I':
        case 'R':
            return XMLDB_TYPE_INTEGER;
        case 'F':
            return XMLDB_TYPE_FLOAT;
        case 'N':
            return XMLDB_TYPE_NUMBER;
        case 'B':
            return XMLDB_TYPE_BINARY;
        case 'X':
            return XMLDB_TYPE_TEXT;
        default:
            return XMLDB_TYPE_CHAR;
    }
}
