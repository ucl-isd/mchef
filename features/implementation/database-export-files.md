# Feature Implementation: Database Export of Files

## Overview

`mchef database --export-files=<zip> [--files-from=<file.sq3>]` copies the files the instance's database uses into a
zip for Moodle Playground. The zip is made inside the Moodle container, where the files are, and copied out.
Requirements are in `features/requirements/database-export-files.md`.

## Implementation Details

- **Database Command** (`src/Command/Database.php`): registers `--export-files` and `--files-from`, refuses them
  after the instance name, an empty file name, `--files-from` or `--playground` without its export, and
  `--export-files` with `--export-sqlite` or another option, then calls the export service with the instance's
  Moodle container.
- **DatabaseExport Service** (`src/Service/DatabaseExport.php`), `exportFilesToZip()`, sharing the path, container and
  clean-up helpers with `exportToSqlite()`:
  1. Refuses an existing zip, a missing folder for it, a missing `--files-from` file and a container that is not
     running. Host paths are made absolute, so `docker cp` cannot read a `:` in them as a container name.
  2. Makes a temporary folder in the container (`mktemp -d /tmp/mchef-export-files.XXXXXX`), copies the
     `--files-from` file and the export script into it (the script by way of a temporary file on the host, since
     `docker cp` cannot read a file inside `mchef.phar`).
  3. Runs the script, then copies the zip out.
  4. In a `finally`: removes the temporary folder, warning instead of throwing.
  5. Sets the zip's permissions to `0600`, and warns when it is over `PLAYGROUND_MAX_DOWNLOAD` (52,428,800 bytes).
- **Export Script** (`scripts/export_files_mchef.php`), run inside the container:
  - loads the site's `config.php`, for `$CFG->dataroot` (or `$CFG->filedir`) and `$DB`; refuses
    `$CFG->alternative_file_system_class`;
  - reads up to 65,536 distinct content hashes from `{files}`, or from `mdl_files` in the SQLite file with PDO;
  - refuses a hash that is not 40 hex characters (they become paths), leaves out `sha1('')` unless an empty file is
    stored, refuses no hashes or more than 65,534, any file missing from `filedir`, any file of 4 GB or more, and any
    file whose `sha1_file()` is not its hash;
  - adds each file with `ZipArchive::addFile()` as `aa/bb/<contenthash>`; the files are read when the zip is closed;
  - reads each entry back and checks its SHA-1 against its name, removing the zip on any difference (a file replaced
    after the first check).
  - `ZipArchive` writes to a file it can seek in, so there are no data descriptors, and it uses ZIP64 only for a file
    of 4 GB or more, 65,535 entries or more, or a zip past 4 GB: the checks rule out the first two, and the third is
    far past the 50 MB warning.

## Code Examples

```php
$zip = $this->databaseExportService->exportFilesToZip($recipe, $moodleContainer, 'files.zip', 'db.sq3');
```

Blueprint steps to load an export with its files (the files first, so the theme is built with them;
`restoreDatabase` is not in upstream Moodle Playground yet):

```json
{ "step": "unzip", "data": { "url": "https://example.com/files.zip" }, "destination": "/persist/moodledata/filedir", "critical": true },
{ "step": "restoreDatabase", "url": "https://example.com/db.sq3" }
```

`"critical": true` makes a failed download stop the boot instead of starting a site with no files. Moodle Playground
gives a download 30 seconds a try, with up to three tries.

## Testing

- `DatabaseExportTest` records every Docker call, so it checks the calls and their order, with and without
  `--files-from`, and the clean-up after a failed export.
- `ExportFilesScriptTest` runs the real script with PHP against a stand-in Moodle (a `config.php` that sets `$CFG`
  and a `$DB` returning a list of hashes, and a `filedir`), covering each refusal, the empty file, `$CFG->filedir`,
  repeated hashes, the 65,534 limit, a 4 GB sparse file and a file replaced while the zip is written. It needs the
  `zip` extension, and `pdo_sqlite` for the `--files-from` cases (skipped without it); the unit-test workflow loads
  both.
- `DatabaseCommandTest` parses real options, checks `execute()` reaches the export, and checks each refusal.

## Configuration

- No global config.

## Usage

```sh
mchef database --export-files=files.zip
mchef database --export-files=files.zip --files-from=db.sq3 myinstance
```

## Future Considerations

- Run by hand on PostgreSQL and MySQL; MariaDB and Moodle 5.1+ not yet.
- A site over 50 MB of files needs its zip split, or a Moodle Playground that downloads bigger files.
- Interrupting mchef (Ctrl-C) leaves the temporary folder in the container, as with `--export-sqlite`: the script
  keeps running there.
