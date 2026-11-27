# Feature Implementation: Database Export to SQLite

## Overview

`mchef database --export-sqlite=<file> --playground=<path>` copies the instance's database into a SQLite file for
Moodle Playground. The copy is made inside the Moodle container, by Moodle itself, using the playground's SQLite
driver. Requirements are in `features/requirements/database-export-sqlite.md`.

## Implementation Details

- **Database Command** (`src/Command/Database.php`): registers `--export-sqlite` and `--playground`, refuses them
  after the instance name (splitbrain/phpcli does not parse options there), an empty file name, a missing
  `--playground`, `--playground` on its own, and `--export-sqlite` with another option (those are handled first),
  then calls the export service with the instance's Moodle container.
- **DatabaseExport Service** (`src/Service/DatabaseExport.php`), `exportToSqlite()`. Every shell call goes through the
  `Docker` service (`checkContainerRunning()`, `execute()`, `copyFileToContainer()`, `copyFileFromContainer()`,
  `executePhpScriptPassthru()`):
  1. Refuses a `dbType` not in `DatabaseType`, an existing export file, a missing folder for it, a playground checkout
     without the two driver files, and a container that is not running. Host paths are made absolute, so `docker cp`
     cannot read a `:` in them as a container name.
  2. Checks the two core files are tracked by git in the container (`git ls-files --error-unmatch`), then restores
     them (`git checkout --`) in case an earlier export was interrupted.
  3. Makes a temporary folder in the container (`mktemp -d /tmp/mchef-export-sqlite.XXXXXX`).
  4. Copies the driver files over core's copies (under `public/` when Moodle uses it, from
     `Moodle::getDockerMoodlePublicPath()`), and copies the export script into the temporary folder, by way of a
     temporary file on the host, since `docker cp` cannot read a file inside `mchef.phar`.
  5. Runs the script, then copies the SQLite file out.
  6. In a `finally`: restores core's files and removes the temporary folder. Each step warns instead of throwing, so
     the export's own error is the one shown.
  7. Sets the file's permissions to `0600`.
- **Docker Service** (`src/Service/Docker.php`): adds `copyFileFromContainer()`, the mirror of `copyFileToContainer()`,
  and optional error message and silent arguments on `execute()`.
- **Export Script** (`scripts/export_sqlite_mchef.php`), run inside the container:
  - loads the site's `config.php`, so `$DB` is the site's database;
  - refuses when core's or a plugin's code version differs from the database, or a plugin is not installed yet
    (`core_plugin_manager` statuses `new`, `upgrade` and `downgrade`). Not `moodle_needs_upgrading()`: Moodle blanks
    `allversionshash` when a plugin is uninstalled, so that reports an upgrade on sites whose versions all match;
  - opens a new SQLite file with `sqlite3_pdo_moodle_database`, prefix `mdl_`;
  - creates tables from core's `lib/db/install.xml` and every component's `db/install.xml`, skipping tables the site
    does not have; then tables with no `install.xml`, built from `$DB->get_columns()` with `id` as the primary key
    (skipped with a warning if that fails);
  - copies every row with `export_table_recordset()` and `import_record()`, which keeps ids, in one transaction,
    counting the rows copied;
  - closes the file and counts the rows of every table again through a new connection, failing on any difference,
    since a failed commit is not always reported.

## Code Examples

```php
$outFile = $this->databaseExportService->exportToSqlite($recipe, $moodleContainer, 'db.sq3', '../moodle-playground');
```

## Testing

- `DatabaseExportTest` mocks `Moodle` and `Docker` and records every Docker call, so it checks the calls and their
  order, including the clean-up after a failed export and after a failed restore.
- `DatabaseCommandTest` parses real options, checks `execute()` reaches the export, and checks each refusal.

## Configuration

- No global config. The playground checkout is given each time with `--playground`.

## Usage

```sh
mchef database --export-sqlite=db.sq3 --playground=../moodle-playground
mchef database --export-sqlite=db.sq3 --playground=../moodle-playground myinstance
```

## Future Considerations

- The file is a raw export: Moodle Playground loads it with a blueprint step that restores a database, and the playground's
  preparation of the file (queued tasks, settings, version hashes) is for files others will use.
- Run by hand on PostgreSQL and MySQL; MariaDB and Moodle 5.1+ not yet.
- `import_record()` looks up the table's columns for every row; reading them once per table would be faster on big
  sites.
- `RestoreData` copies its script straight from mchef's folder, which `docker cp` cannot read when mchef runs as
  `mchef.phar`.
