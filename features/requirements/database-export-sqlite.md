# Database Export to SQLite

## Status - in progress

## Description

Export an instance's database to a SQLite file that [Moodle Playground](https://github.com/ateeducacion/moodle-playground)
can load, so a site built with mchef can be opened in the browser with its data.

```sh
mchef database --export-sqlite=db.sq3 --playground=<playground-checkout> [instance]
```

## Requirements

- `--export-sqlite=<file>` writes the instance's database to `<file>` as SQLite. It reads whatever `dbType` the recipe
  uses (`pgsql`, `mysql` or `mariadb`).
- `--playground=<path>` names a Moodle Playground checkout. The playground's SQLite driver files are taken from it:
  `patches/shared/lib/dml/sqlite3_pdo_moodle_database.php` and `patches/shared/lib/ddl/sqlite_sql_generator.php`.
- The export stops with a message, before changing anything, when:
  - `--export-sqlite` has an empty value, or `--playground` is missing, or either is put after the instance name;
  - `--export-sqlite` is combined with `--droptables`, `--exec`, `--info` or `--client`;
  - `--playground` is given without `--export-sqlite`;
  - the playground checkout or either driver file is missing;
  - `<file>` already exists, or its folder does not;
  - the Moodle container is not running;
  - core's two driver files are not tracked by git in the container.
- The export script stops, before writing the file, when core's or a plugin's code version differs from its version in
  the database, or a plugin's code is there but it is not installed yet (upgrade first).
- The driver files are copied over core's copies in the Moodle container (Moodle loads the SQL generator by its path).
  Core's copies are put back with `git checkout --` after the export, whether it worked or not, and once before the
  files are copied, so an interrupted export is undone. Edits made to those two files inside the container are lost.
- Moodle 5.1+ (`public/` folder): the files are copied to and restored under `public/`.
- A failure while cleaning up after the export is shown as a warning, with what to do by hand; the export's own error
  is not hidden.
- Tables are created from each component's `install.xml` (core's from `lib/db/install.xml`), so keys and indexes match
  a normal install. Tables with no `install.xml` are built from their columns, with `id` as the primary key; one that
  cannot be built is skipped with a warning.
- The SQLite file always uses the `mdl_` table prefix, which Moodle Playground reads, whatever the site's prefix is.
- Rows are copied with their ids, reading each table without loading it all into memory, and counted as they are
  copied. After the copy, each table is counted again through a new connection to the file; any difference fails the
  export and removes the file.
- The file is written readable by its owner only (it holds password hashes and keys).

## User Stories

- As a developer, I want to export my mchef site's database so that I can open the site in Moodle Playground.

## Implementation Notes

- The file is a raw export. Moodle Playground loads it with its `restoreDatabase` blueprint step.
  Before others use the file, run it through the playground's preparation (`scripts/generate-install-snapshot.sh` with
  `PREBUILT_DB_PATH`): it clears the site's queued tasks without running them, fills in missing settings and records
  the version hashes.
- Flags go before the instance name.

## Testing

- `src/Tests/DatabaseExportTest.php`: the order of the Docker calls, quoting, restoring core's files before and after
  (also when the export or the restore fails), public folder paths, file permissions, absolute paths, refusals.
- `src/Tests/DatabaseCommandTest.php`: option parsing, routing from `execute()`, refusals.
- By hand on a PostgreSQL site (Moodle 4.5.16) and a MySQL site (Moodle 4.5.13+), running `mchef.phar`: row counts and
  ids match the site table by table, primary keys and indexes are in place, core's files are clean afterwards, and an
  export with a broken driver file fails and cleans up. Both exports load in Moodle Playground with its
  `restoreDatabase` blueprint step. Not yet run on MariaDB or Moodle 5.1+.
