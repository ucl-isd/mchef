<?php

namespace App\Tests;

use App\Exceptions\CliRuntimeException;
use App\Exceptions\ExecFailed;
use App\Helpers\TestingHelpers;
use App\Model\Recipe;
use App\Service\DatabaseExport;
use App\Service\Docker;
use App\Service\Moodle;
use PHPUnit\Framework\MockObject\MockObject;

final class DatabaseExportTest extends MchefTestCase {

    private DatabaseExport $exportService;
    private MockObject $moodleService;
    private MockObject $dockerService;
    private string $testDir;
    private string $playgroundPath;
    private string $outFile;

    // Every Docker call, in order, as text.
    private array $calls = [];
    // A Docker call containing this text throws ExecFailed.
    private ?string $failOn = null;
    // The real exports copy their SQLite file or zip out of the container with docker cp.
    // These tests mock Docker, so the mocked copyFileFromContainer() writes a small placeholder file instead.
    // Set to false to test the check for a missing export file.
    private bool $copyWritesFile = true;
    // File size for the 50 MB warning tests.
    private ?int $copiedBytes = null;
    private bool $containerRunning = true;
    // checkContainerRunning() needs the unquoted Docker container name.
    private array $checkedContainerNames = [];
    // The git check needs silent mode to put git's reason in its error message.
    private array $silentFlags = [];
    // Contents of the export script as copied into the container, keyed by the host file it was copied from.
    private array $scriptCopies = [];

    protected function setUp(): void {
        parent::setUp();

        $this->exportService = DatabaseExport::instance(true);

        $this->moodleService = $this->createMock(Moodle::class);
        $this->moodleService->method('getDockerMoodlePath')->willReturn('/var/www/html/moodle');
        $this->moodleService->method('getDockerMoodlePublicPath')->willReturn('/var/www/html/moodle');

        $this->dockerService = $this->createMock(Docker::class);
        $this->dockerService->method('checkContainerRunning')->willReturnCallback(
            function(string $container) {
                $this->checkedContainerNames[] = $container;
                return $this->containerRunning;
            }
        );
        $this->dockerService->method('execute')->willReturnCallback(
            function(string $container, string $cmd, ?string $options = null, ?string $errorMsg = null, ?bool $silent = false) {
                $this->silentFlags[$cmd] = $silent;
                $this->record("exec $container $cmd", $errorMsg);
                return str_starts_with($cmd, 'mktemp -d ') ? str_replace('XXXXXX', 'abc', substr($cmd, 10)) : '';
            }
        );
        $this->dockerService->method('copyFileToContainer')->willReturnCallback(
            function(string $source, string $container, string $destination) {
                if (str_ends_with($destination, '_mchef.php')) {
                    $this->scriptCopies[$source] = file_get_contents($source);
                }
                $this->record("copy-in $source $container:$destination");
            }
        );
        $this->dockerService->method('copyFileFromContainer')->willReturnCallback(
            function(string $container, string $source, string $destination) {
                $this->record("copy-out $container:$source $destination");
                if ($this->copyWritesFile) {
                    file_put_contents($destination, 'SQLite format 3');
                    if ($this->copiedBytes !== null) {
                        $handle = fopen($destination, 'r+');
                        ftruncate($handle, $this->copiedBytes);
                        fclose($handle);
                    }
                }
            }
        );
        $this->dockerService->method('executePhpScriptPassthru')->willReturnCallback(
            function(string $container, string $script, array $arguments) {
                $this->record("run-php $container $script " . implode(' ', $arguments), 'Failed to execute PHP script');
            }
        );

        $this->applyMockedServices([
            'moodleService' => $this->moodleService,
            'dockerService' => $this->dockerService,
        ], $this->exportService);

        $this->testDir = TestingHelpers::getTestDir();
        $this->playgroundPath = $this->testDir . '/playground';
        foreach (DatabaseExport::DRIVER_FILES as $file) {
            $path = $this->playgroundPath . '/patches/shared/' . $file;
            mkdir(dirname($path), 0755, true);
            file_put_contents($path, '<?php');
        }
        $this->outFile = $this->testDir . '/db.sq3';
    }

    protected function tearDown(): void {
        DatabaseExport::instance(true);
        parent::tearDown();
    }

    private function record(string $call, ?string $errorMsg = null): void {
        $this->calls[] = $call;
        if ($this->failOn !== null && str_contains($call, $this->failOn)) {
            throw new ExecFailed($errorMsg ?? 'Exec failed', 0, $call);
        }
    }

    private function createTestRecipe(string $dbType = 'pgsql'): Recipe {
        return new Recipe(
            moodleTag: 'v4.5.0',
            phpVersion: '8.2',
            name: 'test-recipe',
            dbType: $dbType
        );
    }

    private function export(string $dbType = 'pgsql'): string {
        return $this->exportService->exportToSqlite(
            $this->createTestRecipe($dbType),
            'test-moodle',
            $this->outFile,
            $this->playgroundPath
        );
    }

    private function indexOf(string $start): int {
        foreach ($this->calls as $i => $call) {
            if (str_starts_with($call, $start)) {
                return $i;
            }
        }
        $this->fail("No call starting with: $start");
    }

    private function restoreCalls(): array {
        return array_values(array_filter($this->calls, fn($call) => str_contains($call, ' checkout -- ')));
    }

    public function testExportSqliteRunsStepsInOrder(): void {
        $result = $this->export();

        $restore = "exec 'test-moodle' git -C '/var/www/html/moodle' checkout -- " .
            "'lib/dml/sqlite3_pdo_moodle_database.php' 'lib/ddl/sqlite_sql_generator.php'";
        $this->assertSame([
            "exec 'test-moodle' git -C '/var/www/html/moodle' ls-files --error-unmatch -- " .
                "'lib/dml/sqlite3_pdo_moodle_database.php' 'lib/ddl/sqlite_sql_generator.php'",
            $restore,
            "exec 'test-moodle' mktemp -d /tmp/mchef-export-sqlite.XXXXXX",
            "copy-in {$this->playgroundPath}/patches/shared/lib/dml/sqlite3_pdo_moodle_database.php " .
                'test-moodle:/var/www/html/moodle/lib/dml/sqlite3_pdo_moodle_database.php',
            "copy-in {$this->playgroundPath}/patches/shared/lib/ddl/sqlite_sql_generator.php " .
                'test-moodle:/var/www/html/moodle/lib/ddl/sqlite_sql_generator.php',
            'copy-in SCRIPT test-moodle:/tmp/mchef-export-sqlite.abc/export_sqlite_mchef.php',
            'run-php test-moodle /tmp/mchef-export-sqlite.abc/export_sqlite_mchef.php /var/www/html/moodle ' .
                '/tmp/mchef-export-sqlite.abc/export.sq3',
            "copy-out test-moodle:/tmp/mchef-export-sqlite.abc/export.sq3 {$this->outFile}",
            $restore,
            "exec 'test-moodle' rm -rf '/tmp/mchef-export-sqlite.abc'",
        ], preg_replace('~^copy-in \S+/mchef_export_sqlite_\S+ ~', 'copy-in SCRIPT ', $this->calls));
        $this->assertSame($this->outFile, $result);
        $this->assertFileExists($this->outFile);
    }

    public function testExportSqliteScriptIsCopiedFromTemporaryFile(): void {
        $this->export();

        $this->assertCount(1, $this->scriptCopies);
        $source = array_key_first($this->scriptCopies);
        $this->assertStringStartsWith(sys_get_temp_dir() . '/mchef_export_sqlite_', $source);
        $this->assertSame(file_get_contents(__DIR__ . '/../../scripts/export_sqlite_mchef.php'), $this->scriptCopies[$source]);
        $this->assertFileDoesNotExist($source);
    }

    public function testExportSqliteTemporaryScriptRemovedWhenExportFails(): void {
        $this->failOn = 'run-php ';

        try {
            $this->export();
            $this->fail('Export should have failed');
        } catch (ExecFailed $e) {
            $this->assertSame('Failed to execute PHP script', $e->getMessage());
        }
        $this->assertCount(1, $this->scriptCopies);
        $this->assertFileDoesNotExist(array_key_first($this->scriptCopies));
    }

    public function testExportSqliteContainerCheckAndGitCheckArguments(): void {
        $this->export();

        $this->assertSame(['test-moodle'], $this->checkedContainerNames);
        $gitCheck = "git -C '/var/www/html/moodle' ls-files --error-unmatch -- " .
            "'lib/dml/sqlite3_pdo_moodle_database.php' 'lib/ddl/sqlite_sql_generator.php'";
        $this->assertTrue($this->silentFlags[$gitCheck]);
    }

    public function testExportSqliteContainerCheckFailureMeansNotRunning(): void {
        $this->dockerService = $this->createMock(Docker::class);
        $this->dockerService->method('checkContainerRunning')->willThrowException(
            new ExecFailed('Failed to get container running status for test-moodle', 0, 'docker inspect')
        );
        $this->applyMockedServices(['dockerService' => $this->dockerService], $this->exportService);

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('container test-moodle is not running');
        $this->export();
    }

    public function testExportSqliteFailedTempFolderRemovalOnlyWarns(): void {
        $this->failOn = ' rm -rf ';
        $this->cli->expects($this->once())->method('warning')
            ->with($this->stringStartsWith('Exec failed. Remove /tmp/mchef-export-sqlite.abc in the container.'));

        $this->assertSame($this->outFile, $this->export());
    }

    public function testExportSqliteFailedTempFolderRemovalKeepsExportError(): void {
        // Fail the script, then the removal of the temp folder as well.
        $this->cli->expects($this->once())->method('warning')
            ->with($this->stringContains('Remove /tmp/mchef-export-sqlite.abc in the container.'));
        $this->dockerService = $this->createMock(Docker::class);
        $this->dockerService->method('checkContainerRunning')->willReturn(true);
        $this->dockerService->method('execute')->willReturnCallback(
            function(string $container, string $cmd) {
                if (str_starts_with($cmd, 'rm -rf ')) {
                    throw new ExecFailed('Exec failed', 0, $cmd);
                }
                return str_starts_with($cmd, 'mktemp -d') ? '/tmp/mchef-export-sqlite.abc' : '';
            }
        );
        $this->dockerService->method('executePhpScriptPassthru')->willThrowException(
            new ExecFailed('Failed to execute PHP script', 0, 'php')
        );
        $this->applyMockedServices(['dockerService' => $this->dockerService], $this->exportService);

        $this->expectException(ExecFailed::class);
        $this->expectExceptionMessage('Failed to execute PHP script');
        $this->export();
    }

    public function testExportSqliteFileIsPrivate(): void {
        $this->export();

        clearstatcache();
        $this->assertSame(0600, fileperms($this->outFile) & 0777);
    }

    public function testExportSqliteRelativePathBecomesAbsolute(): void {
        $cwd = getcwd();
        chdir($this->testDir);
        try {
            $result = $this->exportService->exportToSqlite(
                $this->createTestRecipe(),
                'test-moodle',
                'site:2026.sq3',
                'playground'
            );
        } finally {
            chdir($cwd);
        }

        $this->assertSame($this->testDir . '/site:2026.sq3', $result);
        $this->assertSame(
            "copy-out test-moodle:/tmp/mchef-export-sqlite.abc/export.sq3 {$this->testDir}/site:2026.sq3",
            $this->calls[$this->indexOf('copy-out')]
        );
        $this->assertStringStartsWith("copy-in {$this->playgroundPath}/patches/shared/", $this->calls[$this->indexOf('copy-in')]);
    }

    public function testExportSqliteCleansUpWhenExportFails(): void {
        $this->failOn = 'run-php ';

        try {
            $this->export();
            $this->fail('Export should have failed');
        } catch (ExecFailed $e) {
            $this->assertSame('Failed to execute PHP script', $e->getMessage());
        }
        $this->assertCount(2, $this->restoreCalls());
        $this->assertContains("exec 'test-moodle' rm -rf '/tmp/mchef-export-sqlite.abc'", $this->calls);
        $this->assertFileDoesNotExist($this->outFile);
    }

    public function testExportSqliteFailedRestoreWarnsAndKeepsExportError(): void {
        // The export fails, then so does the restore after it.
        $this->failOn = 'run-php ';
        $restores = 0;
        $this->dockerService = $this->createMock(Docker::class);
        $this->dockerService->method('checkContainerRunning')->willReturn(true);
        $this->dockerService->method('execute')->willReturnCallback(
            function(string $container, string $cmd) use (&$restores) {
                $this->calls[] = "exec $container $cmd";
                if (str_contains($cmd, ' checkout -- ') && ++$restores === 2) {
                    throw new ExecFailed('Failed to restore', 0, $cmd);
                }
                return str_starts_with($cmd, 'mktemp -d') ? '/tmp/mchef-export-sqlite.abc' : '';
            }
        );
        $this->dockerService->method('executePhpScriptPassthru')->willThrowException(
            new ExecFailed('Failed to execute PHP script', 0, 'php')
        );
        $this->applyMockedServices(['dockerService' => $this->dockerService], $this->exportService);

        $this->cli->expects($this->once())->method('warning')
            ->with($this->stringStartsWith('Failed to restore. Run "git checkout -- '));
        try {
            $this->export();
            $this->fail('Export should have failed');
        } catch (ExecFailed $e) {
            $this->assertSame('Failed to execute PHP script', $e->getMessage());
        }
        $this->assertSame(2, $restores);
        $this->assertContains("exec 'test-moodle' rm -rf '/tmp/mchef-export-sqlite.abc'", $this->calls);
    }

    public function testExportSqliteRefusesWhenCopyGivesNoFile(): void {
        $this->copyWritesFile = false;

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('Export did not produce a SQLite file');
        $this->export();
    }

    public function testExportSqliteRefusesWhenCoreFilesAreNotTrackedByGit(): void {
        $this->failOn = 'ls-files --error-unmatch';

        $this->expectException(ExecFailed::class);
        $this->expectExceptionMessage("git cannot restore Moodle's SQLite driver files");
        try {
            $this->export();
        } finally {
            $this->assertCount(1, $this->calls);
        }
    }

    public function testExportSqliteRefusesWhenContainerIsNotRunning(): void {
        $this->containerRunning = false;

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('container test-moodle is not running');
        try {
            $this->export();
        } finally {
            $this->assertEmpty($this->calls);
        }
    }

    public function testExportSqlitePublicFolderPaths(): void {
        $this->moodleService = $this->createMock(Moodle::class);
        $this->moodleService->method('getDockerMoodlePath')->willReturn('/var/www/html/moodle');
        $this->moodleService->method('getDockerMoodlePublicPath')->willReturn('/var/www/html/moodle/public');
        $this->applyMockedServices(['moodleService' => $this->moodleService], $this->exportService);

        $this->export();

        $this->assertStringEndsWith(
            'test-moodle:/var/www/html/moodle/public/lib/dml/sqlite3_pdo_moodle_database.php',
            $this->calls[$this->indexOf('copy-in')]
        );
        $this->assertStringEndsWith(
            "checkout -- 'public/lib/dml/sqlite3_pdo_moodle_database.php' 'public/lib/ddl/sqlite_sql_generator.php'",
            $this->restoreCalls()[0]
        );
    }

    public function testExportSqliteSupportedDatabaseTypes(): void {
        foreach (['pgsql', 'mysql', 'mariadb'] as $dbType) {
            $this->export($dbType);
            $this->assertFileExists($this->outFile);
            unlink($this->outFile);
        }
    }

    public function testExportSqliteRefusesOtherDatabaseType(): void {
        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('Cannot export a sqlsrv database to SQLite');
        try {
            $this->export('sqlsrv');
        } finally {
            $this->assertEmpty($this->calls);
        }
    }

    public function testExportSqliteRefusesMissingPlaygroundCheckout(): void {
        $this->playgroundPath .= '-missing';

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('Moodle Playground checkout not found');
        try {
            $this->export();
        } finally {
            $this->assertEmpty($this->calls);
        }
    }

    public function testExportSqliteRefusesMissingDriverFile(): void {
        unlink($this->playgroundPath . '/patches/shared/lib/ddl/sqlite_sql_generator.php');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessageMatches(
            '~^SQLite driver file not found in the Moodle Playground checkout: .*/patches/shared/lib/ddl/sqlite_sql_generator\.php$~'
        );
        try {
            $this->export();
        } finally {
            $this->assertEmpty($this->calls);
        }
    }

    public function testExportSqliteRefusesExistingExportFile(): void {
        file_put_contents($this->outFile, 'existing');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('Export file already exists');
        try {
            $this->export();
        } finally {
            $this->assertSame('existing', file_get_contents($this->outFile));
            $this->assertEmpty($this->calls);
        }
    }

    public function testExportSqliteRefusesMissingExportFolder(): void {
        $this->outFile = $this->testDir . '/missing/db.sq3';

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('Folder for the export file does not exist');
        try {
            $this->export();
        } finally {
            $this->assertEmpty($this->calls);
        }
    }

    private function exportFiles(?string $filesFrom = null): string {
        return $this->exportService->exportFilesToZip($this->createTestRecipe(), 'test-moodle', $this->testDir . '/files.zip', $filesFrom);
    }

    private function writeFilesFrom(): string {
        $path = $this->testDir . '/db.sq3';
        file_put_contents($path, 'SQLite format 3');
        return $path;
    }

    public function testExportFilesRunsStepsInOrder(): void {
        $result = $this->exportFiles();

        $this->assertSame([
            "exec 'test-moodle' mktemp -d /tmp/mchef-export-files.XXXXXX",
            'copy-in SCRIPT test-moodle:/tmp/mchef-export-files.abc/export_files_mchef.php',
            'run-php test-moodle /tmp/mchef-export-files.abc/export_files_mchef.php /var/www/html/moodle ' .
                '/tmp/mchef-export-files.abc/files.zip',
            "copy-out test-moodle:/tmp/mchef-export-files.abc/files.zip {$this->testDir}/files.zip",
            "exec 'test-moodle' rm -rf '/tmp/mchef-export-files.abc'",
        ], preg_replace('~^copy-in \S+/mchef_export_files_\S+ ~', 'copy-in SCRIPT ', $this->calls));
        $this->assertSame($this->testDir . '/files.zip', $result);
        $this->assertSame(['test-moodle'], $this->checkedContainerNames);
    }

    public function testExportFilesCopiesFilesFromSqlite(): void {
        $filesFrom = $this->writeFilesFrom();

        $this->exportFiles($filesFrom);

        $this->assertSame("copy-in $filesFrom test-moodle:/tmp/mchef-export-files.abc/files-from.sq3", $this->calls[1]);
        $this->assertContains('run-php test-moodle /tmp/mchef-export-files.abc/export_files_mchef.php /var/www/html/moodle ' .
            '/tmp/mchef-export-files.abc/files.zip /tmp/mchef-export-files.abc/files-from.sq3', $this->calls);
    }

    public function testExportFilesRelativeFilesFromBecomesAbsolute(): void {
        $this->writeFilesFrom();
        $cwd = getcwd();
        chdir($this->testDir);
        try {
            $this->exportFiles('db.sq3');
        } finally {
            chdir($cwd);
        }
        $this->assertSame("copy-in {$this->testDir}/db.sq3 test-moodle:/tmp/mchef-export-files.abc/files-from.sq3", $this->calls[1]);
    }

    public function testExportFilesScriptIsCopiedFromTemporaryFile(): void {
        $this->exportFiles();

        $this->assertCount(1, $this->scriptCopies);
        $source = array_key_first($this->scriptCopies);
        $this->assertStringStartsWith(sys_get_temp_dir() . '/mchef_export_files_', $source);
        $this->assertSame(file_get_contents(__DIR__ . '/../../scripts/export_files_mchef.php'), $this->scriptCopies[$source]);
        $this->assertFileDoesNotExist($source);
    }

    public function testExportFilesCleansUpWhenExportFails(): void {
        $this->failOn = 'run-php ';

        try {
            $this->exportFiles($this->writeFilesFrom());
            $this->fail('Export should have failed');
        } catch (ExecFailed $e) {
            $this->assertSame('Failed to execute PHP script', $e->getMessage());
        }
        $this->assertSame("exec 'test-moodle' rm -rf '/tmp/mchef-export-files.abc'", end($this->calls));
        $this->assertFileDoesNotExist(array_key_first($this->scriptCopies));
        $this->assertFileDoesNotExist($this->testDir . '/files.zip');
    }

    public function testExportFilesCleansUpWhenFilesFromCopyFails(): void {
        $this->failOn = 'files-from.sq3';

        try {
            $this->exportFiles($this->writeFilesFrom());
            $this->fail('Export should have failed');
        } catch (ExecFailed $e) {
            $this->assertSame('Exec failed', $e->getMessage());
        }
        $this->assertSame("exec 'test-moodle' rm -rf '/tmp/mchef-export-files.abc'", end($this->calls));
    }

    public function testExportFilesFailedTempFolderRemovalKeepsExportError(): void {
        // Fail the script, then the removal of the temp folder as well.
        $this->cli->expects($this->once())->method('warning')
            ->with($this->stringContains('Remove /tmp/mchef-export-files.abc in the container.'));
        $this->dockerService = $this->createMock(Docker::class);
        $this->dockerService->method('checkContainerRunning')->willReturn(true);
        $this->dockerService->method('execute')->willReturnCallback(
            function(string $container, string $cmd) {
                if (str_starts_with($cmd, 'rm -rf ')) {
                    throw new ExecFailed('Exec failed', 0, $cmd);
                }
                return str_starts_with($cmd, 'mktemp -d') ? '/tmp/mchef-export-files.abc' : '';
            }
        );
        $this->dockerService->method('executePhpScriptPassthru')->willThrowException(
            new ExecFailed('Failed to execute PHP script', 0, 'php')
        );
        $this->applyMockedServices(['dockerService' => $this->dockerService], $this->exportService);

        $this->expectException(ExecFailed::class);
        $this->expectExceptionMessage('Failed to execute PHP script');
        $this->exportFiles();
    }

    public function testExportFilesFailedTempFolderRemovalOnlyWarns(): void {
        $this->failOn = ' rm -rf ';
        $this->cli->expects($this->once())->method('warning')
            ->with($this->stringStartsWith('Exec failed. Remove /tmp/mchef-export-files.abc in the container.'));

        $this->assertSame($this->testDir . '/files.zip', $this->exportFiles());
    }

    public function testExportFilesZipIsPrivate(): void {
        $this->exportFiles();

        clearstatcache();
        $this->assertSame(0600, fileperms($this->testDir . '/files.zip') & 0777);
    }

    public function testExportFilesWarnsOverPlaygroundDownloadLimit(): void {
        $this->copiedBytes = DatabaseExport::PLAYGROUND_MAX_DOWNLOAD + 1;
        $this->cli->expects($this->once())->method('warning')->with($this->stringContains(
            'is 52428801 bytes. Moodle Playground does not download a file over 52428800 bytes'
        ));

        $this->exportFiles();
    }

    public function testExportFilesNoWarningAtPlaygroundDownloadLimit(): void {
        $this->copiedBytes = DatabaseExport::PLAYGROUND_MAX_DOWNLOAD;
        $this->cli->expects($this->never())->method('warning');

        $this->exportFiles();
    }

    public function testExportFilesRefusesWhenCopyGivesNoFile(): void {
        $this->copyWritesFile = false;

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('Export did not produce a zip file');
        $this->exportFiles();
    }

    public function testExportFilesRefusesMissingFilesFrom(): void {
        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('SQLite file to take the file list from does not exist: ' . $this->testDir . '/none.sq3');
        try {
            $this->exportFiles($this->testDir . '/none.sq3');
        } finally {
            $this->assertEmpty($this->calls);
        }
    }

    public function testExportFilesRefusesFolderAsFilesFrom(): void {
        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('SQLite file to take the file list from does not exist: ' . $this->testDir);
        try {
            $this->exportFiles($this->testDir);
        } finally {
            $this->assertEmpty($this->calls);
        }
    }

    public function testExportFilesRefusesExistingZip(): void {
        file_put_contents($this->testDir . '/files.zip', 'old');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('Export file already exists: ' . $this->testDir . '/files.zip');
        try {
            $this->exportFiles();
        } finally {
            $this->assertEmpty($this->calls);
            $this->assertSame('old', file_get_contents($this->testDir . '/files.zip'));
        }
    }

    public function testExportFilesRefusesWhenContainerIsNotRunning(): void {
        $this->containerRunning = false;

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('container test-moodle is not running');
        try {
            $this->exportFiles();
        } finally {
            $this->assertEmpty($this->calls);
        }
    }
}
