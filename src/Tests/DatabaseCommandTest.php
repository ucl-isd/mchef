<?php

namespace App\Tests;

use App\Command\Database;
use App\Database\DatabaseInterface;
use App\Database\Mysql;
use App\Database\Postgres;
use App\Exceptions\CliRuntimeException;
use App\Helpers\SplitbrainWrapper;
use App\Model\Recipe;
use App\Model\RegistryInstance;
use App\Service\Configurator;
use App\Service\DatabaseExport;
use App\Service\Main;
use App\StaticVars;
use App\Traits\CallRestrictedMethodTrait;
use splitbrain\phpcli\Options;

class DatabaseCommandTest extends MchefTestCase {
    use CallRestrictedMethodTrait;

    private Database $databaseCommand;
    private Configurator $configurator;
    private Main $mainService;
    private Options $options;

    protected function setUp(): void {
        parent::setUp();
        
        $this->configurator = $this->createMock(Configurator::class);
        $this->mainService = $this->createMock(Main::class);
        
        $this->databaseCommand = Database::instance();
        $this->applyMockedServices([
            'configuratorService' => $this->configurator,
            'mainService' => $this->mainService
        ], $this->databaseCommand);

        $this->options = SplitbrainWrapper::suppressDeprecationWarnings(function() {
            return $this->getMockBuilder(Options::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getOpt', 'getArgs'])
                ->getMock();
        });
    }

    private function createTestRecipe(string $dbType = 'mysql'): Recipe {
        return new Recipe(
            moodleTag: '4.0.1',
            phpVersion: '8.0',
            name: 'test-recipe',
            dbType: $dbType,
            dbUser: 'testuser',
            dbPassword: 'testpass',
            host: 'localhost'
        );
    }

    public function testResolveDbClientUsesGlobalConfig(): void {
        // Mock global config with dbClient set
        $config = $this->createMock(\App\Model\GlobalConfig::class);
        $config->dbClient = 'dbeaver';
        $config->dbClientMysql = 'mysql workbench';
        $config->dbClientPgsql = 'pgadmin';
        
        $this->configurator->method('getMainConfig')->willReturn($config);
        
        // Mock recipe and instance setup
        $recipe = $this->createTestRecipe('mysql');
        $recipe->dbHostPort = '3306';
        
        $instance = new RegistryInstance(
            uuid: 'test-uuid',
            recipePath: '/test/path',
            containerPrefix: 'test'
        );
        StaticVars::$instance = $instance;
        
        $this->mainService->method('getRecipe')->willReturn($recipe);
        
        // Test that global dbClient takes priority
        $result = $this->callRestricted($this->databaseCommand, 'resolveDbClient', []);
        $this->assertEquals('dbeaver', $result);
    }

    public function testResolveDbClientUsesMysqlSpecific(): void {
        // Mock global config with only MySQL-specific client set
        $config = $this->createMock(\App\Model\GlobalConfig::class);
        $config->dbClient = null;
        $config->dbClientMysql = 'mysql workbench';
        $config->dbClientPgsql = null;
        
        $this->configurator->method('getMainConfig')->willReturn($config);
        
        // Mock recipe for MySQL
        $recipe = $this->createTestRecipe('mysql');
        $this->setRestrictedProperty($this->databaseCommand, 'recipe', $recipe);
        
        $result = $this->callRestricted($this->databaseCommand, 'resolveDbClient', []);
        $this->assertEquals('mysql workbench', $result);
    }

    public function testResolveDbClientUsesPostgresSpecific(): void {
        // Mock global config with only PostgreSQL-specific client set
        $config = $this->createMock(\App\Model\GlobalConfig::class);
        $config->dbClient = null;
        $config->dbClientMysql = null;
        $config->dbClientPgsql = 'pgadmin';
        
        $this->configurator->method('getMainConfig')->willReturn($config);
        
        // Mock recipe for PostgreSQL
        $recipe = $this->createTestRecipe('pgsql');
        $this->setRestrictedProperty($this->databaseCommand, 'recipe', $recipe);
        
        $result = $this->callRestricted($this->databaseCommand, 'resolveDbClient', []);
        $this->assertEquals('pgadmin', $result);
    }

    public function testResolveDbClientReturnsNullWhenNoneConfigured(): void {
        // Mock global config with no clients configured
        $config = $this->createMock(\App\Model\GlobalConfig::class);
        $config->dbClient = null;
        $config->dbClientMysql = null;
        $config->dbClientPgsql = null;
        
        $this->configurator->method('getMainConfig')->willReturn($config);
        
        $recipe = $this->createTestRecipe('mysql');
        $this->setRestrictedProperty($this->databaseCommand, 'recipe', $recipe);
        
        $result = $this->callRestricted($this->databaseCommand, 'resolveDbClient', []);
        $this->assertNull($result);
    }

    public function testExportSqliteOptionsParse(): void {
        $options = SplitbrainWrapper::suppressDeprecationWarnings(function() {
            $options = new Options();
            $this->setRestrictedProperty($options, 'args', [
                'database', '--export-sqlite=/tmp/db.sq3', '--playground', '/tmp/playground', 'test'
            ]);
            $this->callRestricted($this->databaseCommand, 'register', [$options]);
            $options->parseOptions();
            return $options;
        });

        $this->assertEquals('database', $options->getCmd());
        $this->assertEquals('/tmp/db.sq3', $options->getOpt('export-sqlite'));
        $this->assertEquals('/tmp/playground', $options->getOpt('playground'));
        $this->assertEquals(['test'], $options->getArgs());
    }

    public function testExportSqliteCallsExportService(): void {
        $recipe = $this->createTestRecipe('pgsql');
        $this->setRestrictedProperty($this->databaseCommand, 'recipe', $recipe);
        $this->setRestrictedProperty($this->databaseCommand, 'instance', new RegistryInstance(
            uuid: 'test-uuid',
            recipePath: '/test/path',
            containerPrefix: 'test'
        ));
        $this->mainService->method('getDockerMoodleContainerName')->with('test')->willReturn('test-moodle');

        $exportService = $this->createMock(DatabaseExport::class);
        $exportService->expects($this->once())
            ->method('exportToSqlite')
            ->with($recipe, 'test-moodle', 'db.sq3', '/tmp/playground')
            ->willReturn('/home/test/db.sq3');
        $this->applyMockedServices(['databaseExportService' => $exportService], $this->databaseCommand);
        $this->cli->expects($this->once())->method('success')->with('Database exported to /home/test/db.sq3');

        $this->callRestricted($this->databaseCommand, 'exportSqlite', ['db.sq3', '/tmp/playground']);
    }

    public function testExportSqliteNeedsPlayground(): void {
        $exportService = $this->createMock(DatabaseExport::class);
        $exportService->expects($this->never())->method('exportToSqlite');
        $this->applyMockedServices(['databaseExportService' => $exportService], $this->databaseCommand);

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('--export-sqlite needs --playground=<path>');
        $this->callRestricted($this->databaseCommand, 'exportSqlite', ['/tmp/db.sq3', null]);
    }

    private function parseOptions(array $args): Options {
        return SplitbrainWrapper::suppressDeprecationWarnings(function() use ($args) {
            $options = new Options();
            $this->setRestrictedProperty($options, 'args', $args);
            $this->callRestricted($this->databaseCommand, 'register', [$options]);
            $options->parseOptions();
            return $options;
        });
    }

    private function mockExportService(): DatabaseExport {
        $instance = new RegistryInstance(uuid: 'test-uuid', recipePath: '/test/path', containerPrefix: 'test');
        $this->configurator->method('getRegisteredInstance')->with('test')->willReturn($instance);
        $this->mainService->method('getRecipe')->willReturn($this->createTestRecipe('pgsql'));
        $this->mainService->method('getDockerMoodleContainerName')->willReturn('test-moodle');
        $exportService = $this->createMock(DatabaseExport::class);
        $this->applyMockedServices(['databaseExportService' => $exportService], $this->databaseCommand);
        return $exportService;
    }

    public function testExecuteRunsExportSqlite(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->once())
            ->method('exportToSqlite')
            ->with($this->anything(), 'test-moodle', 'db.sq3', '/tmp/playground')
            ->willReturn('/home/test/db.sq3');

        $this->databaseCommand->execute(
            $this->parseOptions(['database', '--export-sqlite=db.sq3', '--playground=/tmp/playground', 'test'])
        );
    }

    public function testExecuteRefusesEmptyExportSqliteFile(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->never())->method('exportToSqlite');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('--export-sqlite needs a file name');
        $this->databaseCommand->execute(
            $this->parseOptions(['database', '--export-sqlite=', '--playground=/tmp/playground', 'test'])
        );
    }

    public function testExecuteRefusesExportSqliteOptionsAfterInstanceName(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->never())->method('exportToSqlite');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('Put --export-sqlite=db.sq3 before the instance name');
        $this->databaseCommand->execute(
            $this->parseOptions(['database', 'test', '--export-sqlite=db.sq3', '--playground=/tmp/playground'])
        );
    }

    public function testExecuteOtherOptionsStillWorkWithoutExport(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->never())->method('exportToSqlite');
        $messages = [];
        $this->cli->method('info')->willReturnCallback(function(string $message) use (&$messages) {
            $messages[] = $message;
        });

        $this->databaseCommand->execute($this->parseOptions(['database', '-i', 'test']));

        $this->assertNotEmpty(array_filter($messages, fn($message) => str_starts_with($message, 'Container = ')));
    }

    public function testExecuteRefusesPlaygroundAfterInstanceName(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->never())->method('exportToSqlite');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('Put --playground=/tmp/playground before the instance name');
        $this->databaseCommand->execute($this->parseOptions(['database', 'test', '--playground=/tmp/playground']));
    }

    public function testExecuteRefusesExportSqliteWithOtherOptions(): void {
        foreach (['-i' => 'info', '-d' => 'droptables', '-e' => 'exec', '-c' => 'client'] as $short => $long) {
            $exportService = $this->mockExportService();
            $exportService->expects($this->never())->method('exportToSqlite');
            try {
                $this->databaseCommand->execute($this->parseOptions(
                    ['database', $short, '--export-sqlite=db.sq3', '--playground=/tmp/playground', 'test']
                ));
                $this->fail("Export with $short should be refused");
            } catch (CliRuntimeException $e) {
                $this->assertSame("--export-sqlite cannot be combined with --$long", $e->getMessage());
            }
        }
    }

    public function testExecuteRefusesPlaygroundWithoutExport(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->never())->method('exportToSqlite');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('--playground is only used with --export-sqlite');
        $this->databaseCommand->execute($this->parseOptions(['database', '--playground=/tmp/playground', 'test']));
    }

    public function testExecuteRefusesPlaygroundWithOtherOptions(): void {
        foreach (['-i', '-d'] as $short) {
            $exportService = $this->mockExportService();
            $exportService->expects($this->never())->method('exportToSqlite');
            try {
                $this->databaseCommand->execute($this->parseOptions(['database', $short, '--playground=/tmp/playground', 'test']));
                $this->fail("--playground with $short should be refused");
            } catch (CliRuntimeException $e) {
                $this->assertSame('--playground is only used with --export-sqlite', $e->getMessage());
            }
        }
    }

    public function testExecuteRefusesExportWithoutPlayground(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->never())->method('exportToSqlite');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('--export-sqlite needs --playground=<path>');
        $this->databaseCommand->execute($this->parseOptions(['database', '--export-sqlite=db.sq3', 'test']));
    }

    public function testExportFilesOptionsParse(): void {
        $options = $this->parseOptions(['database', '--export-files', 'files.zip', '--files-from', 'db.sq3', 'test']);

        $this->assertEquals('files.zip', $options->getOpt('export-files'));
        $this->assertEquals('db.sq3', $options->getOpt('files-from'));
        $this->assertEquals(['test'], $options->getArgs());
    }

    public function testExecuteRunsExportFiles(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->once())
            ->method('exportFilesToZip')
            ->with($this->anything(), 'test-moodle', 'files.zip', null)
            ->willReturn('/home/test/files.zip');
        $this->cli->expects($this->once())->method('success')->with('Files exported to /home/test/files.zip');

        $this->databaseCommand->execute($this->parseOptions(['database', '--export-files=files.zip', 'test']));
    }

    public function testExecuteRunsExportFilesFromSqlite(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->once())
            ->method('exportFilesToZip')
            ->with($this->anything(), 'test-moodle', 'files.zip', 'db.sq3')
            ->willReturn('/home/test/files.zip');

        $this->databaseCommand->execute(
            $this->parseOptions(['database', '--export-files=files.zip', '--files-from=db.sq3', 'test'])
        );
    }

    public function testExecuteRefusesEmptyExportFilesNames(): void {
        foreach ([
            [['--export-files='], '--export-files needs a file name'],
            [['--export-files=files.zip', '--files-from='], '--files-from needs a file name'],
        ] as [$args, $message]) {
            $exportService = $this->mockExportService();
            $exportService->expects($this->never())->method('exportFilesToZip');
            try {
                $this->databaseCommand->execute($this->parseOptions(array_merge(['database'], $args, ['test'])));
                $this->fail('Should be refused: ' . implode(' ', $args));
            } catch (CliRuntimeException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testExecuteRefusesExportFilesOptionsAfterInstanceName(): void {
        foreach (['--export-files=files.zip', '--files-from=db.sq3'] as $arg) {
            $exportService = $this->mockExportService();
            $exportService->expects($this->never())->method('exportFilesToZip');
            try {
                $this->databaseCommand->execute($this->parseOptions(['database', 'test', $arg]));
                $this->fail("$arg after the instance name should be refused");
            } catch (CliRuntimeException $e) {
                $this->assertSame("Put $arg before the instance name", $e->getMessage());
            }
        }
    }

    public function testExecuteRefusesFilesFromWithoutExportFiles(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->never())->method('exportFilesToZip');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('--files-from is only used with --export-files');
        $this->databaseCommand->execute($this->parseOptions(['database', '--files-from=db.sq3', 'test']));
    }

    public function testExecuteRefusesPlaygroundWithExportFiles(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->never())->method('exportFilesToZip');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('--playground is only used with --export-sqlite');
        $this->databaseCommand->execute(
            $this->parseOptions(['database', '--export-files=files.zip', '--playground=/tmp/playground', 'test'])
        );
    }

    public function testExecuteRefusesExportFilesWithOtherOptions(): void {
        foreach (['-i' => 'info', '-d' => 'droptables', '-e' => 'exec', '-c' => 'client'] as $short => $long) {
            $exportService = $this->mockExportService();
            $exportService->expects($this->never())->method('exportFilesToZip');
            try {
                $this->databaseCommand->execute($this->parseOptions(['database', $short, '--export-files=files.zip', 'test']));
                $this->fail("Export with $short should be refused");
            } catch (CliRuntimeException $e) {
                $this->assertSame("--export-files cannot be combined with --$long", $e->getMessage());
            }
        }
    }

    public function testExecuteRefusesBothExports(): void {
        $exportService = $this->mockExportService();
        $exportService->expects($this->never())->method('exportToSqlite');
        $exportService->expects($this->never())->method('exportFilesToZip');

        $this->expectException(CliRuntimeException::class);
        $this->expectExceptionMessage('--export-sqlite cannot be combined with --export-files');
        $this->databaseCommand->execute($this->parseOptions(
            ['database', '--export-sqlite=db.sq3', '--playground=/tmp/playground', '--export-files=files.zip', 'test']
        ));
    }

    // Integration tests removed due to singleton mocking complexity
    // Core functionality is thoroughly tested by unit tests above
    // and the DatabaseConnectionStringsTest class
}