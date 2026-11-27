<?php

namespace App\Service;

use App\Enums\DatabaseType;
use App\Exceptions\CliRuntimeException;
use App\Model\Recipe;

class DatabaseExport extends AbstractService {

    // Dependencies
    private Moodle $moodleService;
    private Docker $dockerService;

    // Moodle Playground's SQLite driver files, relative to Moodle's code folder.
    // The playground keeps them under patches/shared/ at the same paths.
    const DRIVER_FILES = [
        'lib/dml/sqlite3_pdo_moodle_database.php',
        'lib/ddl/sqlite_sql_generator.php',
    ];

    const PLAYGROUND_PATCH_DIR = 'patches/shared';

    // Moodle Playground refuses to download a file bigger than this, in bytes (src/blueprint/resources.js in its repo).
    const PLAYGROUND_MAX_DOWNLOAD = 52428800;

    final public static function instance(bool $reset = false): DatabaseExport {
        return self::setup_singleton($reset);
    }

    /**
     * Export the instance's database to a SQLite file that Moodle Playground can load.
     *
     * The playground's two SQLite driver files are copied over core's copies in the container, the export script
     * runs, and core's files are put back with git, whether the export worked or not.
     *
     * @param Recipe $recipe
     * @param string $moodleContainer
     * @param string $outFile SQLite file to write on the host
     * @param string $playgroundPath Moodle Playground checkout to take the driver files from
     * @return string Absolute path of the SQLite file
     */
    public function exportToSqlite(Recipe $recipe, string $moodleContainer, string $outFile, string $playgroundPath): string {
        if (DatabaseType::tryFrom($recipe->dbType) === null) {
            throw new CliRuntimeException("Cannot export a {$recipe->dbType} database to SQLite");
        }
        $outFile = $this->getOutFilePath($outFile);
        $driverFiles = $this->getDriverFiles($playgroundPath);

        $this->ensureContainerRunning($moodleContainer);

        // Docker::execute() puts the container name into the command as given, so it is quoted here.
        $container = escapeshellarg($moodleContainer);
        $moodlePath = $this->moodleService->getDockerMoodlePath($recipe);
        $codePath = $this->moodleService->getDockerMoodlePublicPath($recipe);
        $codeFolder = ltrim(substr($codePath, strlen($moodlePath)), '/');
        $coreFiles = array_map(fn($file) => ltrim($codeFolder . '/' . $file, '/'), self::DRIVER_FILES);

        // Staged files are put back with git, so they must be tracked. Restoring them first also undoes an earlier
        // export that was interrupted.
        $this->dockerService->execute(
            $container,
            'git -C ' . escapeshellarg($moodlePath) . ' ls-files --error-unmatch -- ' . $this->quotePaths($coreFiles),
            null,
            "Cannot export: could not find Moodle's SQLite driver files with git in $moodlePath, so they could not be " .
            "put back after the export: {{output}}",
            true
        );
        $this->restoreCoreFiles($container, $moodlePath, $coreFiles);

        $remoteDir = $this->dockerService->execute(
            $container,
            'mktemp -d /tmp/mchef-export-sqlite.XXXXXX',
            null,
            'Failed to create export directory in container'
        );
        $remoteScript = $remoteDir . '/export_sqlite_mchef.php';
        $remoteOut = $remoteDir . '/export.sq3';

        $localScript = null;
        try {
            foreach ($driverFiles as $file => $source) {
                $this->dockerService->copyFileToContainer($source, $moodleContainer, $codePath . '/' . $file);
            }
            $localScript = $this->getLocalScript('export_sqlite_mchef.php');
            $this->dockerService->copyFileToContainer($localScript, $moodleContainer, $remoteScript);

            $this->cli->notice('Exporting database to SQLite...');
            $this->dockerService->executePhpScriptPassthru($moodleContainer, $remoteScript, [$moodlePath, $remoteOut]);
            $this->dockerService->copyFileFromContainer($moodleContainer, $remoteOut, $outFile);
        } finally {
            $this->cleanUp(fn() => $this->restoreCoreFiles($container, $moodlePath, $coreFiles),
                'Run "git checkout -- ' . implode(' ', $coreFiles) . "\" in $moodlePath in the container to put them back.");
            $this->cleanUp(fn() => $this->dockerService->execute($container, 'rm -rf ' . escapeshellarg($remoteDir)),
                "Remove $remoteDir in the container.");
            if ($localScript !== null) {
                unlink($localScript);
            }
        }

        if (!is_file($outFile)) {
            throw new CliRuntimeException("Export did not produce a SQLite file at: $outFile");
        }
        // The file holds the site's data, including password hashes and keys.
        if (!chmod($outFile, 0600)) {
            $this->cli->warning("Could not make $outFile readable by you only. It holds the site's data, including password hashes and keys.");
        }

        return $outFile;
    }

    /**
     * Export the files the instance's database uses to a zip that Moodle Playground can unzip into its filedir.
     *
     * @param Recipe $recipe
     * @param string $moodleContainer
     * @param string $outFile Zip file to write on the host
     * @param string|null $filesFrom SQLite export whose mdl_files table lists the files, instead of the site's database
     * @return string Absolute path of the zip file
     */
    public function exportFilesToZip(Recipe $recipe, string $moodleContainer, string $outFile, ?string $filesFrom = null): string {
        $outFile = $this->getOutFilePath($outFile);
        if ($filesFrom !== null) {
            $filesFrom = $this->getFilesFromPath($filesFrom);
        }
        $this->ensureContainerRunning($moodleContainer);

        // Docker::execute() puts the container name into the command as given, so it is quoted here.
        $container = escapeshellarg($moodleContainer);
        $moodlePath = $this->moodleService->getDockerMoodlePath($recipe);

        $remoteDir = $this->dockerService->execute(
            $container,
            'mktemp -d /tmp/mchef-export-files.XXXXXX',
            null,
            'Failed to create export directory in container'
        );
        $remoteScript = $remoteDir . '/export_files_mchef.php';
        $remoteOut = $remoteDir . '/files.zip';

        $localScript = null;
        try {
            $arguments = [$moodlePath, $remoteOut];
            if ($filesFrom !== null) {
                $remoteFilesFrom = $remoteDir . '/files-from.sq3';
                $this->dockerService->copyFileToContainer($filesFrom, $moodleContainer, $remoteFilesFrom);
                $arguments[] = $remoteFilesFrom;
            }
            $localScript = $this->getLocalScript('export_files_mchef.php');
            $this->dockerService->copyFileToContainer($localScript, $moodleContainer, $remoteScript);

            $this->cli->notice('Exporting files to a zip...');
            $this->dockerService->executePhpScriptPassthru($moodleContainer, $remoteScript, $arguments);
            $this->dockerService->copyFileFromContainer($moodleContainer, $remoteOut, $outFile);
        } finally {
            $this->cleanUp(fn() => $this->dockerService->execute($container, 'rm -rf ' . escapeshellarg($remoteDir)),
                "Remove $remoteDir in the container.");
            if ($localScript !== null) {
                unlink($localScript);
            }
        }

        if (!is_file($outFile)) {
            throw new CliRuntimeException("Export did not produce a zip file at: $outFile");
        }
        // The zip holds the files users uploaded to the site.
        if (!chmod($outFile, 0600)) {
            $this->cli->warning("Could not make $outFile readable by you only. It holds the files users uploaded to the site.");
        }
        $size = filesize($outFile);
        if ($size > self::PLAYGROUND_MAX_DOWNLOAD) {
            $this->cli->warning("$outFile is $size bytes. Moodle Playground does not download a file over " .
                self::PLAYGROUND_MAX_DOWNLOAD . ' bytes, so it cannot load this zip as it is.');
        }

        return $outFile;
    }

    /**
     * Stop when the Moodle container is not running.
     *
     * @param string $moodleContainer
     */
    private function ensureContainerRunning(string $moodleContainer): void {
        try {
            $running = $this->dockerService->checkContainerRunning($moodleContainer);
        } catch (\Exception $e) {
            $running = false;
        }
        if (!$running) {
            throw new CliRuntimeException("Cannot export: container $moodleContainer is not running. Start the instance first.");
        }
    }

    /**
     * Check the SQLite file given with --files-from and give its absolute path, so docker cp cannot read it as a
     * container path.
     *
     * @param string $filesFrom
     * @return string
     */
    private function getFilesFromPath(string $filesFrom): string {
        $path = realpath($filesFrom);
        if ($path === false || !is_file($path)) {
            throw new CliRuntimeException("SQLite file to take the file list from does not exist: $filesFrom");
        }
        return $path;
    }

    /**
     * Copy an export script to a temporary file, since docker cp cannot read a file inside mchef.phar.
     *
     * @param string $script File name in mchef's scripts folder
     * @return string
     */
    private function getLocalScript(string $script): string {
        $tempFile = tempnam(sys_get_temp_dir(), 'mchef_' . basename($script, '.php') . '_');
        if ($tempFile === false) {
            throw new CliRuntimeException('Failed to create temporary export script file');
        }
        $contents = file_get_contents(__DIR__ . '/../../scripts/' . $script);
        if ($contents === false || file_put_contents($tempFile, $contents) === false) {
            unlink($tempFile);
            throw new CliRuntimeException('Failed to write temporary export script file');
        }
        return $tempFile;
    }

    /**
     * Check the export file and give its absolute path, so docker cp cannot read it as a container path.
     *
     * @param string $outFile
     * @return string
     */
    private function getOutFilePath(string $outFile): string {
        $dir = realpath(dirname($outFile));
        if ($dir === false || !is_dir($dir)) {
            throw new CliRuntimeException('Folder for the export file does not exist: ' . dirname($outFile));
        }
        $path = $dir . '/' . basename($outFile);
        if (file_exists($path)) {
            throw new CliRuntimeException("Export file already exists: $path");
        }
        return $path;
    }

    /**
     * Find the SQLite driver files in a Moodle Playground checkout.
     *
     * @param string $playgroundPath
     * @return array Absolute host paths keyed by their path in Moodle's code folder
     */
    private function getDriverFiles(string $playgroundPath): array {
        $playgroundDir = realpath($playgroundPath);
        if ($playgroundDir === false || !is_dir($playgroundDir)) {
            throw new CliRuntimeException("Moodle Playground checkout not found: $playgroundPath");
        }
        $files = [];
        foreach (self::DRIVER_FILES as $file) {
            $source = $playgroundDir . '/' . self::PLAYGROUND_PATCH_DIR . '/' . $file;
            if (!is_file($source)) {
                throw new CliRuntimeException(
                    "SQLite driver file not found in the Moodle Playground checkout: $source"
                );
            }
            $files[$file] = $source;
        }
        return $files;
    }

    /**
     * Put core's copies of the driver files back.
     *
     * @param string $container Quoted container name
     * @param string $moodlePath
     * @param array $coreFiles Paths relative to the git checkout
     */
    private function restoreCoreFiles(string $container, string $moodlePath, array $coreFiles): void {
        $this->dockerService->execute(
            $container,
            'git -C ' . escapeshellarg($moodlePath) . ' checkout -- ' . $this->quotePaths($coreFiles),
            null,
            "Failed to restore Moodle's SQLite driver files in $moodlePath: " . implode(', ', $coreFiles)
        );
    }

    /**
     * Run a clean-up step after the export, warning instead of throwing, so an export error is not hidden.
     *
     * @param callable $step
     * @param string $advice What to do by hand if the step fails
     */
    private function cleanUp(callable $step, string $advice): void {
        try {
            $step();
        } catch (\Throwable $e) {
            $this->cli->warning($e->getMessage() . '. ' . $advice);
        }
    }

    private function quotePaths(array $paths): string {
        return implode(' ', array_map('escapeshellarg', $paths));
    }
}
