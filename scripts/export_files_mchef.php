<?php
// This file is part of mchef - Modular Chef
//
// This CLI script copies the files the site's database uses into a zip that Moodle Playground can unzip into its
// moodledata/filedir. Each file is added as aa/bb/<contenthash>, its path under filedir.
// It is run by "mchef database --export-files". With a SQLite file (made by "mchef database --export-sqlite"), only
// the files listed in that file's mdl_files table are added, so files whose rows were removed from it are left out.
//
// Usage: php export_files_mchef.php <moodle-path> <output-file> [<sqlite-file>]

define('CLI_SCRIPT', true);
define('CACHE_DISABLE_ALL', true);

// The playground refuses a zip with 65,535 entries or more.
const EXPORT_FILES_MAX_ENTRIES = 65534;

// Content hash of an empty file. Folder rows in the files table use it too, and no file is stored for them, so it is
// added only when an empty file is on disk.
const EXPORT_FILES_EMPTY_HASH = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';

if ($argc !== 3 && $argc !== 4) {
    fwrite(STDERR, "Usage: php export_files_mchef.php <moodle-path> <output-file> [<sqlite-file>]\n");
    exit(1);
}
$moodlePath = $argv[1];
$outFile = $argv[2];
$sqliteFile = $argv[3] ?? null;

if (!is_file($moodlePath . '/config.php')) {
    fwrite(STDERR, "config.php not found in $moodlePath\n");
    exit(1);
}

require($moodlePath . '/config.php');
require_once($CFG->libdir . '/clilib.php');

if (file_exists($outFile)) {
    cli_error("Output file already exists: $outFile");
}
// Files are read from filedir, where Moodle's default file system keeps them.
if (!empty($CFG->alternative_file_system_class)) {
    cli_error("The site stores its files with {$CFG->alternative_file_system_class}, not in filedir.");
}
$fileDir = isset($CFG->filedir) ? $CFG->filedir : $CFG->dataroot . '/filedir';

// Two more than the limit are read: the empty file's hash may be dropped below, and one more shows the list is over
// the limit, without reading it all.
$limit = EXPORT_FILES_MAX_ENTRIES + 2;
$hashes = $sqliteFile === null ? exportFilesSiteHashes($limit) : exportFilesSqliteHashes($sqliteFile, $limit);
// The hashes become paths in the zip, so anything else is refused.
foreach ($hashes as $hash) {
    if (!is_string($hash) || !preg_match('/^[0-9a-f]{40}$/D', $hash)) {
        cli_error('The files table has a content hash that is not 40 hex characters: ' .
            (is_string($hash) ? bin2hex(substr($hash, 0, 50)) . ' (hex)' : gettype($hash)));
    }
}
if (in_array(EXPORT_FILES_EMPTY_HASH, $hashes) && !is_file(exportFilesPath($fileDir, EXPORT_FILES_EMPTY_HASH))) {
    $hashes = array_values(array_diff($hashes, [EXPORT_FILES_EMPTY_HASH]));
}
if (!$hashes) {
    cli_error('The database lists no files to export.');
}
if (count($hashes) > EXPORT_FILES_MAX_ENTRIES) {
    cli_error('The database lists more than ' . EXPORT_FILES_MAX_ENTRIES . ' files, the most Moodle Playground reads ' .
        'from one zip.');
}

// Each file is checked against its hash, so a file that is damaged, or was replaced (for example by a link to
// another file), fails the export. The zip is checked again once it is written.
$entries = [];
$missing = [];
$wrong = [];
foreach ($hashes as $hash) {
    $path = exportFilesPath($fileDir, $hash);
    if (!is_readable($path)) {
        $missing[] = $hash;
        continue;
    }
    // Moodle Playground cannot unzip a file of 4 GB or more (no ZIP64), so it is refused before it is read.
    if (filesize($path) >= 0xffffffff) {
        cli_error("File $hash is 4 GB or more, which Moodle Playground cannot unzip.");
    }
    if (sha1_file($path) !== $hash) {
        $wrong[] = $hash;
        continue;
    }
    $entries[substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash] = $path;
}
if ($missing) {
    cli_error(count($missing) . " files listed in the database are not in $fileDir: " .
        implode(', ', array_slice($missing, 0, 10)) . (count($missing) > 10 ? ', ...' : ''));
}
if ($wrong) {
    cli_error(count($wrong) . " files in $fileDir do not match their content hash: " .
        implode(', ', array_slice($wrong, 0, 10)) . (count($wrong) > 10 ? ', ...' : ''));
}

// ZipArchive writes to a file it can seek in, so the entries have no data descriptors. It uses ZIP64 only for a file
// of 4 GB or more, 65,535 entries or more, or a zip past 4 GB: the checks here rule out the first two, and the zip is
// far over the 50 MB Moodle Playground downloads long before the third.
$zip = new ZipArchive();
$result = $zip->open($outFile, ZipArchive::CREATE | ZipArchive::EXCL);
if ($result !== true) {
    cli_error("Could not create $outFile (ZipArchive error $result)");
}
$bytes = 0;
foreach ($entries as $entry => $path) {
    if (!$zip->addFile($path, $entry)) {
        $zip->close();
        exportFilesFail($outFile, "Could not add $path to the zip.");
    }
    $bytes += filesize($path);
}
// The files are read here, when the zip is written.
if (!$zip->close()) {
    exportFilesFail($outFile, "Could not write $outFile: " . $zip->getStatusString());
}

// A file replaced between the check above and the writing of the zip fails the export too.
$check = new ZipArchive();
if ($check->open($outFile) !== true || $check->numFiles !== count($entries)) {
    exportFilesFail($outFile, "The zip written to $outFile does not hold the " . count($entries) . ' files expected.');
}
for ($i = 0; $i < $check->numFiles; $i++) {
    $entry = $check->getNameIndex($i);
    $stream = $check->getStream($entry);
    $context = hash_init('sha1');
    if ($stream === false || hash_update_stream($context, $stream) === false) {
        exportFilesFail($outFile, "Could not read $entry back from $outFile.");
    }
    fclose($stream);
    if (!isset($entries[$entry]) || hash_final($context) !== basename($entry)) {
        $check->close();
        exportFilesFail($outFile, "File $entry changed while the zip was written. Run the export again.");
    }
}
$check->close();

mtrace('Exported ' . count($entries) . " files ($bytes bytes) to $outFile (" . filesize($outFile) . ' bytes)');

/**
 * Remove a zip that was not written in full, and stop.
 *
 * @param string $outFile
 * @param string $message
 */
function exportFilesFail($outFile, $message) {
    if (file_exists($outFile)) {
        unlink($outFile);
    }
    cli_error($message);
}

/**
 * Path of a file in filedir, from its content hash.
 *
 * @param string $fileDir
 * @param string $hash
 * @return string
 */
function exportFilesPath($fileDir, $hash) {
    return $fileDir . '/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash;
}

/**
 * Content hashes of the files the site's database uses.
 *
 * @param int $limit
 * @return string[]
 */
function exportFilesSiteHashes($limit) {
    global $DB;
    $hashes = [];
    $rs = $DB->get_recordset_sql('SELECT DISTINCT contenthash FROM {files}', null, 0, $limit);
    foreach ($rs as $record) {
        $hashes[] = $record->contenthash;
    }
    $rs->close();
    return $hashes;
}

/**
 * Content hashes of the files listed in a SQLite export's mdl_files table.
 *
 * @param string $sqliteFile
 * @param int $limit
 * @return string[]
 */
function exportFilesSqliteHashes($sqliteFile, $limit) {
    if (!is_file($sqliteFile)) {
        cli_error("SQLite file not found: $sqliteFile");
    }
    try {
        $pdo = new PDO('sqlite:' . $sqliteFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $hashes = $pdo->query('SELECT DISTINCT contenthash FROM mdl_files LIMIT ' . (int)$limit)->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        // The message can quote text from the file, so only printable characters are shown.
        cli_error("Could not read the files table from $sqliteFile: " . preg_replace('/[^\x20-\x7e]/', '?', $e->getMessage()));
    }
    return $hashes;
}
