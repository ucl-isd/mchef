<?php

namespace App\Tests;

use App\Helpers\TestingHelpers;

/**
 * Runs scripts/export_files_mchef.php with this PHP against a stand-in Moodle: a config.php that sets $CFG and a
 * $DB that returns a list of content hashes, and a filedir with files stored under their hashes.
 */
final class ExportFilesScriptTest extends MchefTestCase {

    const SCRIPT = __DIR__ . '/../../scripts/export_files_mchef.php';

    const EMPTY_HASH = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';

    private string $testDir;
    private string $fileDir;
    private string $script;
    // Output and exit code of the last run.
    private string $output = '';
    private int $exitCode = 0;

    /**
     * Whether the PHP that runs the script has an extension.
     *
     * The tests run the script in a separate PHP process, as mchef does in the container.
     * That process can have different extensions from the PHP running the tests.
     * A test that needs zip or pdo_sqlite is skipped when the script's PHP lacks it.
     */
    private static function scriptPhpHas(string $extension): bool {
        static $loaded = [];
        if (!isset($loaded[$extension])) {
            $loaded[$extension] = trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' .
                escapeshellarg('echo extension_loaded(' . var_export($extension, true) . ') ? 1 : 0;'))) === '1';
        }
        return $loaded[$extension];
    }

    protected function setUp(): void {
        parent::setUp();
        if (!class_exists(\ZipArchive::class) || !self::scriptPhpHas('zip')) {
            $this->markTestSkipped('The zip extension is needed to run the export script.');
        }
        $this->testDir = TestingHelpers::getTestDir() . '/export-files';
        $this->fileDir = $this->testDir . '/data/filedir';
        mkdir($this->testDir . '/moodle/lib', 0755, true);
        mkdir($this->fileDir, 0755, true);
        file_put_contents($this->testDir . '/moodle/config.php', <<<'PHP'
<?php
unset($CFG);
$CFG = new stdClass();
$CFG->libdir = __DIR__ . '/lib';
$CFG->dataroot = getenv('STUB_DATAROOT');
if (getenv('STUB_FILEDIR')) {
    $CFG->filedir = getenv('STUB_FILEDIR');
}
if (getenv('STUB_ALTFS')) {
    $CFG->alternative_file_system_class = getenv('STUB_ALTFS');
}
class stub_db {
    public function get_recordset_sql($sql, $params, $from, $limit) {
        $hashes = json_decode(file_get_contents(getenv('STUB_HASHES')), true);
        if (stripos($sql, 'DISTINCT') !== false) {
            $hashes = array_values(array_unique($hashes));
        }
        $rows = [];
        foreach (array_slice($hashes, $from, $limit) as $hash) {
            $rows[] = (object)['contenthash' => $hash];
        }
        return new class($rows) extends ArrayIterator {
            public function close() {
            }
        };
    }
}
$DB = new stub_db();
function mtrace($s) {
    echo $s, "\n";
}
PHP);
        file_put_contents($this->testDir . '/moodle/lib/clilib.php', <<<'PHP'
<?php
function cli_error($text, $errorcode = 1) {
    fwrite(STDERR, $text . "\n");
    exit($errorcode);
}
PHP);
        $this->script = self::SCRIPT;
    }

    /**
     * Store a file in filedir under its content hash.
     */
    private function store(string $content): string {
        $hash = sha1($content);
        $path = $this->path($this->fileDir, $hash);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $content);
        return $hash;
    }

    private function path(string $fileDir, string $hash): string {
        return $fileDir . '/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash;
    }

    private function runScript(array $hashes, ?string $filesFrom = null, array $env = []): string {
        file_put_contents($this->testDir . '/hashes.json', json_encode($hashes));
        $out = $this->testDir . '/out.zip';
        $command = [PHP_BINARY, $this->script, $this->testDir . '/moodle', $out];
        if ($filesFrom !== null) {
            $command[] = $filesFrom;
        }
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env + [
            'STUB_DATAROOT' => $this->testDir . '/data',
            'STUB_HASHES' => $this->testDir . '/hashes.json',
        ] + getenv());
        $this->assertIsResource($process, 'Could not run ' . PHP_BINARY);
        $this->output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $this->exitCode = proc_close($process);
        return $out;
    }

    private function entries(string $zipFile): array {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipFile), $this->output);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = $zip->getNameIndex($i);
        }
        $zip->close();
        sort($entries);
        return $entries;
    }

    private function entry(string $hash): string {
        return substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash;
    }

    private function assertRefused(string $message, string $out): void {
        $this->assertSame(1, $this->exitCode, $this->output);
        $this->assertStringContainsString($message, $this->output);
        $this->assertFileDoesNotExist($out);
    }

    private function requireSqlite(): void {
        if (!extension_loaded('pdo_sqlite') || !self::scriptPhpHas('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is needed for --files-from.');
        }
    }

    private function writeFilesFrom(array $hashes): string {
        $path = $this->testDir . '/files-from.sq3';
        $pdo = new \PDO('sqlite:' . $path);
        $pdo->exec('CREATE TABLE mdl_files (id INTEGER PRIMARY KEY, contenthash TEXT)');
        $insert = $pdo->prepare('INSERT INTO mdl_files (contenthash) VALUES (?)');
        foreach ($hashes as $hash) {
            $insert->execute([$hash]);
        }
        return $path;
    }

    public function testZipHoldsEachFileUnderItsHash(): void {
        $hashes = [$this->store('first file'), $this->store('second file')];

        $out = $this->runScript(array_merge($hashes, [self::EMPTY_HASH]));

        $this->assertSame(0, $this->exitCode, $this->output);
        $expected = array_map([$this, 'entry'], $hashes);
        sort($expected);
        $this->assertSame($expected, $this->entries($out));
        $zip = new \ZipArchive();
        $zip->open($out);
        $this->assertSame('first file', $zip->getFromName($this->entry($hashes[0])));
        $zip->close();
    }

    public function testStoredEmptyFileIsKept(): void {
        $hash = $this->store('first file');
        $this->assertSame(self::EMPTY_HASH, $this->store(''));

        $out = $this->runScript([self::EMPTY_HASH, $hash]);

        $this->assertSame(0, $this->exitCode, $this->output);
        $this->assertContains($this->entry(self::EMPTY_HASH), $this->entries($out));
    }

    public function testFiledirSettingIsFollowed(): void {
        $hash = $this->store('first file');
        $fileDir = $this->testDir . '/elsewhere/filedir';
        mkdir(dirname($fileDir), 0755, true);
        rename($this->fileDir, $fileDir);
        mkdir(dirname($this->path($fileDir, self::EMPTY_HASH)), 0755, true);
        touch($this->path($fileDir, self::EMPTY_HASH));

        $out = $this->runScript([$hash, self::EMPTY_HASH], null, ['STUB_FILEDIR' => $fileDir]);

        $this->assertSame(0, $this->exitCode, $this->output);
        $expected = [$this->entry($hash), $this->entry(self::EMPTY_HASH)];
        sort($expected);
        $this->assertSame($expected, $this->entries($out));
    }

    public function testRefusesMissingFile(): void {
        $missing = sha1('not stored');

        $out = $this->runScript([$this->store('first file'), $missing]);

        $this->assertRefused("1 files listed in the database are not in {$this->fileDir}: $missing", $out);
    }

    public function testRefusesFileThatDoesNotMatchItsHash(): void {
        $hash = $this->store('first file');
        file_put_contents($this->path($this->fileDir, $hash), 'changed');

        $out = $this->runScript([$hash]);

        $this->assertRefused("do not match their content hash: $hash", $out);
    }

    public function testRefusesFileReplacedByLink(): void {
        $hash = $this->store('first file');
        $other = $this->testDir . '/other.txt';
        file_put_contents($other, 'another file');
        unlink($this->path($this->fileDir, $hash));
        symlink($other, $this->path($this->fileDir, $hash));

        $out = $this->runScript([$hash]);

        $this->assertRefused('do not match their content hash', $out);
    }

    public function testRefusesFileReplacedWhileZipIsWritten(): void {
        $hash = $this->store('first file');
        // A copy of the script that rewrites the file, same size, just before the zip is written.
        $script = file_get_contents(self::SCRIPT);
        $hook = 'if (!$zip->close()) {';
        $this->assertSame(1, substr_count($script, $hook));
        $this->script = $this->testDir . '/swap.php';
        file_put_contents($this->script, str_replace($hook,
            'foreach ($entries as $path) { file_put_contents($path, str_repeat("x", filesize($path))); } ' . $hook, $script));

        $out = $this->runScript([$hash]);

        $this->assertRefused('changed while the zip was written', $out);
    }

    public function testRefusesBadHashes(): void {
        $hash = $this->store('first file');
        foreach (['../../../../etc/passwd', $hash . "\n", "\033]0;title\007", null] as $bad) {
            $out = $this->runScript([$hash, $bad]);
            $this->assertRefused('not 40 hex characters', $out);
            $this->assertStringNotContainsString("\033", $this->output);
        }
    }

    public function testRefusesFolderRowsOnly(): void {
        $out = $this->runScript([self::EMPTY_HASH]);

        $this->assertRefused('lists no files to export', $out);
    }

    public function testRefusesMoreThanPlaygroundReads(): void {
        $hashes = array_map(fn($i) => sha1((string)$i), range(1, 65535));

        $out = $this->runScript($hashes);

        $this->assertRefused('more than 65534 files', $out);
    }

    public function testFolderRowsDoNotHideOneFileTooMany(): void {
        // A zip for Moodle Playground holds at most 65,534 files.
        // Folder rows add the empty-file hash to the list, and the script leaves it out of the count.
        // Here the list is that hash plus 65,535 files.
        // The export must fail with "more than 65534 files".
        $hashes = array_merge([self::EMPTY_HASH], array_map(fn($i) => sha1((string)$i), range(1, 65535)));

        $out = $this->runScript($hashes);

        $this->assertRefused('more than 65534 files', $out);
    }

    public function testExactlyAsManyFilesAsPlaygroundReadsPassTheCount(): void {
        // A list of exactly 65,534 files must pass the count check.
        // The files are not created on disk, to keep the test quick.
        // The export then fails with "not in" filedir, which can only happen after the count check passes.
        $out = $this->runScript(array_map(fn($i) => sha1((string)$i), range(1, 65534)));

        $this->assertRefused('65534 files listed in the database are not in', $out);
    }

    public function testRepeatedHashesAreReadOnce(): void {
        // A hash used by more rows than the limit: read once, not as a list over the limit.
        $hash = $this->store('first file');

        $out = $this->runScript(array_fill(0, 65536, $hash));

        $this->assertSame(0, $this->exitCode, $this->output);
        $this->assertSame([$this->entry($hash)], $this->entries($out));
    }

    public function testRefusesAlternativeFileSystem(): void {
        $out = $this->runScript([$this->store('first file')], null, ['STUB_ALTFS' => 'fake_file_system']);

        $this->assertRefused('stores its files with fake_file_system, not in filedir', $out);
    }

    public function testRefusesExistingZipAndKeepsIt(): void {
        file_put_contents($this->testDir . '/out.zip', 'keep me');

        $this->runScript([$this->store('first file')]);

        $this->assertSame(1, $this->exitCode, $this->output);
        $this->assertStringContainsString('Output file already exists', $this->output);
        $this->assertSame('keep me', file_get_contents($this->testDir . '/out.zip'));
    }

    public function testRefusesFileOfFourGigabytes(): void {
        $hash = sha1('a file of 4 GB');
        $path = $this->path($this->fileDir, $hash);
        mkdir(dirname($path), 0755, true);
        // Writing 4 GB would be slow and fill the disk.
        // ftruncate() gives an empty file a 4 GB size instead.
        // The script refuses it on that size, before reading it.
        $handle = fopen($path, 'w');
        $this->assertTrue(ftruncate($handle, 0xffffffff), 'Could not make a sparse 4 GB file');
        fclose($handle);

        $out = $this->runScript([$this->store('first file'), $hash]);

        $this->assertRefused("File $hash is 4 GB or more", $out);
    }

    public function testFilesFromListsTheFiles(): void {
        $this->requireSqlite();
        $kept = $this->store('first file');
        $this->store('second file');
        $filesFrom = $this->writeFilesFrom([$kept, $kept, self::EMPTY_HASH]);

        $out = $this->runScript([], $filesFrom);

        $this->assertSame(0, $this->exitCode, $this->output);
        $this->assertSame([$this->entry($kept)], $this->entries($out));
    }

    public function testFilesFromRepeatedHashesAreReadOnce(): void {
        $this->requireSqlite();
        $hash = $this->store('first file');
        $filesFrom = $this->testDir . '/files-from.sq3';
        $pdo = new \PDO('sqlite:' . $filesFrom);
        $pdo->exec('CREATE TABLE mdl_files (id INTEGER PRIMARY KEY, contenthash TEXT)');
        $pdo->beginTransaction();
        $insert = $pdo->prepare('INSERT INTO mdl_files (contenthash) VALUES (?)');
        for ($i = 0; $i < 65536; $i++) {
            $insert->execute([$hash]);
        }
        $pdo->commit();

        $out = $this->runScript([], $filesFrom);

        $this->assertSame(0, $this->exitCode, $this->output);
        $this->assertSame([$this->entry($hash)], $this->entries($out));
    }

    public function testRefusesFilesFromThatCannotBeRead(): void {
        $this->requireSqlite();
        $notSqlite = $this->testDir . '/not-sqlite.sq3';
        file_put_contents($notSqlite, 'not sqlite');
        $noTable = $this->testDir . '/no-table.sq3';
        (new \PDO('sqlite:' . $noTable))->exec('CREATE TABLE other (id INTEGER)');

        foreach ([$notSqlite, $noTable] as $filesFrom) {
            $out = $this->runScript([], $filesFrom);
            $this->assertRefused('Could not read the files table', $out);
        }
        $out = $this->runScript([], $this->testDir . '/none.sq3');
        $this->assertRefused('SQLite file not found', $out);
    }

    public function testFilesFromErrorPrintsNoControlCharacters(): void {
        $this->requireSqlite();
        $path = $this->testDir . '/escape.sq3';
        $pdo = new \PDO('sqlite:' . $path);
        $table = "\"x\033]0;title\007\"";
        $pdo->exec("CREATE TABLE $table (contenthash TEXT)");
        $pdo->exec("CREATE VIEW mdl_files AS SELECT contenthash FROM $table");
        $pdo->exec("DROP TABLE $table");

        $out = $this->runScript([], $path);

        $this->assertRefused('Could not read the files table', $out);
        $this->assertStringNotContainsString("\033", $this->output);
    }
}
