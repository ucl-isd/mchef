# Database Export of Files

## Status - in progress

## Description

Export the files an instance's database uses to a zip that [Moodle Playground](https://github.com/ateeducacion/moodle-playground)
can unzip into its `moodledata/filedir`, so a site exported with `mchef database --export-sqlite` opens with its
uploads, images and submissions.

```sh
mchef database --export-files=files.zip [--files-from=db.sq3] [instance]
```

## Requirements

- `--export-files=<file>` writes a zip with every file the site's `files` table lists, once per content hash, as
  `aa/bb/<contenthash>` (its path under `filedir`, or `$CFG->filedir` when set). The empty file's hash, which folder
  rows use too, is added only when an empty file is stored. No folder entries are added (the playground makes folders
  as it unzips).
- `--files-from=<file.sq3>` takes the content hashes from the `mdl_files` table of a SQLite export instead of the
  site's database, so files whose rows were removed from that export are left out. The files themselves still come
  from the site.
- The export stops with a message, before writing the zip, when:
  - `--export-files` or `--files-from` has an empty value, or either is put after the instance name;
  - `--export-files` is combined with `--export-sqlite`, `--droptables`, `--exec`, `--info` or `--client`;
  - `--files-from` is given without `--export-files`, or `--playground` with it;
  - `<file>` already exists, or its folder does not; the `--files-from` file does not exist;
  - the Moodle container is not running;
  - the site keeps its files elsewhere (`$CFG->alternative_file_system_class`);
  - a content hash is not 40 hex characters (it is shown in hex, so text from the file cannot reach the terminal);
  - no files are listed, or more than 65,534 (Moodle Playground refuses a zip with 65,535 entries or more); at most
    65,536 hashes are read;
  - a listed file is not in `filedir`, or its SHA-1 is not its content hash (damaged, or replaced by another file or
    a link); the message names up to 10 of them;
  - a file is 4 GB or more (checked before the file is read).
- After the zip is written, each entry is read back and its SHA-1 checked against its name, so a file replaced while
  the zip was written fails the export and the zip is removed.
- The zip has no data descriptors, and no ZIP64 up to 4 GB (Moodle Playground's zip reader refuses both; a zip that
  big is far over the 50 MB it downloads).
- A zip over 52,428,800 bytes (50 MB) gives a warning: Moodle Playground does not download a bigger file.
- The zip is written readable by its owner only (it holds the files users uploaded).
- The temporary folder in the container (with the zip and the `--files-from` copy) is removed whether the export
  worked or not. A failure to remove it is a warning, so the export's own error is not hidden.

## User Stories

- As a developer, I want to export my mchef site's files with its database so that the site opens in Moodle
  Playground with its uploads.
- As a developer, I want to leave out the files of rows I removed from an export (for example, rows removed to scrub
  the data), so they are not shared with it.

## Implementation Notes

- Load the zip with a blueprint `unzip` step into `/persist/moodledata/filedir`, before the step that restores the
  database (which builds the theme, and may need its files), with `"critical": true` so a failed download stops the
  boot. Moodle Playground gives a download 30 seconds a try, with up to three tries.
- Upstream Moodle Playground has no step that restores a database yet; it is offered there as a separate change.
- Flags go before the instance name.

## Testing

- `src/Tests/DatabaseExportTest.php`: the order of the Docker calls, the `--files-from` copy, absolute paths, the
  script copied from a temporary file, clean-up when the export, the `--files-from` copy or the clean-up fails, file
  permissions, the 50 MB warning, refusals.
- `src/Tests/DatabaseCommandTest.php`: option parsing, routing from `execute()`, refusals.
- By hand on a PostgreSQL site (Moodle 4.5.16) and a MySQL site (Moodle 4.5.13+), running `mchef.phar`: Moodle
  Playground's own zip reader accepts the zip, which holds exactly the site's files with each entry's SHA-1 matching
  its name; `--files-from` with rows removed leaves those files out; a listed file not on disk fails, names it and
  cleans up. 3,008 files (63 MB) pass the reader and give the warning; 65,535 hashes are refused. In Moodle Playground,
  a private file is served with its content after `unzip`; without the `unzip`, it is not found. A 40 MB zip loaded
  `unzip` first, then `restoreDatabase`: both steps succeed, and its files are still there after two reloads. Not yet
  run on MariaDB or Moodle 5.1+.
- `src/Tests/ExportFilesScriptTest.php`: the script itself, run with PHP against a stand-in Moodle: each refusal,
  the empty file, `$CFG->filedir`, repeated hashes, the 65,534 limit, a 4 GB sparse file, a file replaced while the
  zip is written, `--files-from`.
