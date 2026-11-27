<?php

namespace App\Command;

use App\Database\DatabaseInterface;
use App\Database\Mysql;
use App\Database\Postgres;
use App\Database\Mariadb;
use App\Exceptions\CliRuntimeException;
use App\Helpers\OS;
use App\Model\Recipe;
use App\Model\RegistryInstance;
use App\Service\DatabaseExport;
use App\StaticVars;
use App\Traits\ExecTrait;
use App\Traits\SingletonTrait;
use splitbrain\phpcli\Options;

class Database extends AbstractCommand {

    use SingletonTrait;
    use ExecTrait;

    // Service dependencies.
    private DatabaseExport $databaseExportService;

    // Other properties.
    private RegistryInstance $instance;
    private Recipe $recipe;
    private Mysql | Postgres | Mariadb $database;

    // Constants.
    const COMMAND_NAME = 'database';

    final public static function instance(): Database {
        return self::setup_singleton();
    }

    private function execDatabase() {
        $this->cli->notice('TODO: Exec onto database...');
    }

    private function dropTables() {
        $this->cli->promptYesNo("ADVICE: TAKE A BACKUP FIRST!\n".
            "Are you sure you want to drop all tables from your db?",
            function() {
                try {
                    $this->database->dropAllTables();
                } catch (\Throwable $e) {
                    throw new \RuntimeException('Failed to drop all tables from database', previous: $e);
                }
                $this->cli->success('All tables should be dropped from database');
            }
        );
    }

    private function openDatabaseClient(?string $client): void {
        $cmd = match ($client) {
            'dbeaver' => $this->database->dbeaverConnectCommand(),
            'pgadmin' => $this->getPgAdminCommand(),
            'mysql workbench' => $this->getMysqlWorkbenchCommand(),
            'psql (cli)', 'psql' => $this->getPsqlCommand(),
            'mysql (cli)', 'mysql' => $this->getMysqlCommand(),
            default => throw new \InvalidArgumentException("Unsupported client: $client")
        };

        if (is_string($cmd)) {
            // GUI applications need detached execution for proper focus
            if (in_array($client, ['dbeaver', 'pgadmin', 'mysql workbench'])) {
                $this->execDetached($cmd);

                if (OS::isMac() && $client === 'dbeaver') {
                    $applescript = 'tell application "DBeaver" to activate';
                    $this->execDetached('sleep 1 && osascript -e ' . escapeshellarg($applescript));
                }
            } else {
                $this->exec($cmd);
            }
        } else if (is_array($cmd)) {
            $this->execInteractive($cmd[0], $cmd[1]);
        }
    }

    private function getPgAdminCommand(): string {
        if ($this->recipe->dbType !== 'pgsql') {
            throw new \InvalidArgumentException('pgAdmin can only be used with PostgreSQL databases');
        }
        return $this->database->pgAdminConnectionString();
    }

    private function getMysqlWorkbenchCommand(): string {
        if ($this->recipe->dbType !== 'mysql') {
            throw new \InvalidArgumentException('MySQL Workbench can only be used with MySQL databases');
        }
        return $this->database->mysqlWorkbenchConnectionString();
    }

    private function getPsqlCommand(): array {
        if ($this->recipe->dbType !== 'pgsql') {
            throw new \InvalidArgumentException('psql can only be used with PostgreSQL databases');
        }
        return $this->database->psqlConnectionCommand();
    }

    private function getMysqlCommand(): string {
        if ($this->recipe->dbType !== 'mysql') {
            throw new \InvalidArgumentException('mysql CLI can only be used with MySQL databases');
        }
        return $this->database->mysqlConnectionString();
    }

    private function info() {
        $dbName = ($this->recipe->containerPrefix ?? 'mc').'-moodle';
        $dbContainer = ($this->recipe->containerPrefix ?? 'mc').'-db';
        $localPortInfo = $this->recipe->dbHostPort ? " Local port = {$this->recipe->dbHostPort} " : '';
        $this->cli->info("Container = $dbContainer{$localPortInfo}Database = $dbName User {$this->recipe->dbUser} Password {$this->recipe->dbPassword}");
    }

    private function exportSqlite(string $outFile, ?string $playgroundPath): void {
        if ($outFile === '') {
            throw new CliRuntimeException('--export-sqlite needs a file name');
        }
        if ($playgroundPath === null || $playgroundPath === '') {
            throw new CliRuntimeException(
                '--export-sqlite needs --playground=<path>, a Moodle Playground checkout to take the SQLite driver files from'
            );
        }
        $moodleContainer = $this->mainService->getDockerMoodleContainerName($this->instance->containerPrefix);
        $outFile = $this->databaseExportService->exportToSqlite($this->recipe, $moodleContainer, $outFile, $playgroundPath);
        $this->cli->success("Database exported to $outFile");
    }

    private function exportFiles(string $outFile, ?string $filesFrom): void {
        if ($outFile === '') {
            throw new CliRuntimeException('--export-files needs a file name');
        }
        if ($filesFrom === '') {
            throw new CliRuntimeException('--files-from needs a file name');
        }
        $moodleContainer = $this->mainService->getDockerMoodleContainerName($this->instance->containerPrefix);
        $outFile = $this->databaseExportService->exportFilesToZip($this->recipe, $moodleContainer, $outFile, $filesFrom);
        $this->cli->success("Files exported to $outFile");
    }

    /**
     * Options after the instance name are not parsed, so an export there would silently do nothing.
     * Other options are handled before the exports, so combining them would skip the export.
     * --playground and --files-from belong to one export each.
     */
    private function checkExportOptions(Options $options): void {
        foreach ($options->getArgs() as $arg) {
            foreach (['--export-sqlite', '--playground', '--export-files', '--files-from'] as $option) {
                if (str_starts_with($arg, $option)) {
                    throw new CliRuntimeException("Put $arg before the instance name");
                }
            }
        }
        if ($options->getOpt('export-sqlite') === false && $options->getOpt('playground') !== false) {
            throw new CliRuntimeException('--playground is only used with --export-sqlite');
        }
        if ($options->getOpt('export-files') === false && $options->getOpt('files-from') !== false) {
            throw new CliRuntimeException('--files-from is only used with --export-files');
        }
        foreach (['export-sqlite', 'export-files'] as $export) {
            if ($options->getOpt($export) === false) {
                continue;
            }
            foreach (['droptables', 'exec', 'info', 'client'] as $other) {
                if ($options->getOpt($other)) {
                    throw new CliRuntimeException("--$export cannot be combined with --$other");
                }
            }
        }
        if ($options->getOpt('export-sqlite') !== false && $options->getOpt('export-files') !== false) {
            throw new CliRuntimeException('--export-sqlite cannot be combined with --export-files');
        }
    }

    private function resolveDatabase(): DatabaseInterface {
        return match ($this->recipe->dbType) {
            'pgsql' => new Postgres($this->recipe, $this->cli),
            'mysql' => new Mysql($this->recipe, $this->cli),
            'mariadb' => new Mariadb($this->recipe, $this->cli),
            default => throw new \InvalidArgumentException(
                "Unsupported database type {$this->recipe->dbType}"
            ),
        };
    }

    public function execute(Options $options): void {
        $this->checkExportOptions($options);
        $this->setStaticVarsFromOptions($options);

        $this->instance = StaticVars::$instance;
        $this->recipe = $this->mainService->getRecipe($this->instance->recipePath);
        $this->database = $this->resolveDatabase();

        if (!empty($options->getOpt('droptables'))) {
            $this->dropTables();
            return;
        }
        if (!empty($options->getOpt('exec'))) {
            $this->execDatabase();
            return;
        }
        if (!empty($options->getOpt('info'))) {
            $this->info();
            return;
        }
        if ($options->getOpt('export-sqlite') !== false) {
            $this->exportSqlite($options->getOpt('export-sqlite'), $options->getOpt('playground', null));
            return;
        }
        if ($options->getOpt('export-files') !== false) {
            $this->exportFiles($options->getOpt('export-files'), $options->getOpt('files-from', null));
            return;
        }
        if (!empty($options->getOpt('client'))) {
            $clientValue = $this->getOptionalOptValueFromArgv('client', 'c');
            if (!$clientValue) {
                // Check for configured default client
                $defaultClient = $this->resolveDbClient();
                if ($defaultClient !== null) {
                    $this->openDatabaseClient($defaultClient);
                    return;
                }

                $this->cli->error('No database client configured. Use "mchef config --dbclient" to configure one.');
                $clientValue = $defaultClient;
            }
            $this->openDatabaseClient($clientValue);
            return;
        }
    }

    private function resolveDbClient(): ?string {
        $config = $this->configuratorService->getMainConfig();

        // First priority: dbClient global config
        if (!empty($config->dbClient)) {
            return $config->dbClient;
        }

        // Second priority: database-specific clients
        if ($this->recipe->dbType === 'mysql' && !empty($config->dbClientMysql)) {
            return $config->dbClientMysql;
        }

        if ($this->recipe->dbType === 'pgsql' && !empty($config->dbClientPgsql)) {
            return $config->dbClientPgsql;
        }

        // No client configured
        return null;
    }

   protected function register(Options $options): void {
        $options->registerCommand(self::COMMAND_NAME, 'Database utilities');
        $options->registerOption('exec', 'Exec onto database', 'e', false, self::COMMAND_NAME);
        $options->registerOption('droptables', 'Drop all tables from database', 'd', false, self::COMMAND_NAME);
        $options->registerOption('info', 'Get db connection info', 'i', false, self::COMMAND_NAME);
        $options->registerOption('export-sqlite', 'Export the database to a SQLite file for Moodle Playground', null, 'FILE', self::COMMAND_NAME);
        $options->registerOption('playground', 'Moodle Playground checkout to take the SQLite driver files from (with --export-sqlite)', null, 'PATH', self::COMMAND_NAME);
        $options->registerOption('export-files', 'Export the files the database uses to a zip for Moodle Playground', null, 'FILE', self::COMMAND_NAME);
        $options->registerOption('files-from', 'SQLite export to take the list of files from, instead of the site (with --export-files)', null, 'FILE', self::COMMAND_NAME);
        $options->registerOption('client', 'Specify database client (dbeaver, pgadmin, mysql workbench, psql (cli), mysql (cli))', 'c', false, self::COMMAND_NAME);
    }
}
