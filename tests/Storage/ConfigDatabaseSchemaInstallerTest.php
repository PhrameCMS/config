<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests\Storage;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Storage\ConfigDatabaseSchemaInstaller;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Config\Storage\DatabaseSnapshotStore;
use PhrameCms\Config\Storage\FileConfigStorage;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use Psr\Container\ContainerInterface;

final class ConfigDatabaseSchemaInstallerTest extends TestCase
{
    public function testInstallsBothDatabaseBackedStoresIdempotently(): void
    {
        $connection = new InMemoryConnection();
        $storage = new DatabaseConfigStorage($connection);
        $snapshotStore = new DatabaseSnapshotStore($connection);
        $installer = new ConfigDatabaseSchemaInstaller($storage, $snapshotStore);

        self::assertSame(ConfigModule::NAME, $installer->name());
        self::assertSame('phrame.config', $installer->name());
        self::assertSame(
            [DatabaseConfigStorage::DEFAULT_TABLE, DatabaseSnapshotStore::DEFAULT_TABLE],
            $installer->tables(),
        );
        self::assertFalse($installer->isInstalled());
        self::assertFalse($storage->isSchemaInstalled());
        self::assertFalse($snapshotStore->isSchemaInstalled());

        $installer->install();

        self::assertTrue($installer->isInstalled());
        self::assertTrue($storage->isSchemaInstalled());
        self::assertTrue($snapshotStore->isSchemaInstalled());
        self::assertTrue($connection->schema()->hasTable(DatabaseConfigStorage::DEFAULT_TABLE));
        self::assertTrue($connection->schema()->hasTable(DatabaseSnapshotStore::DEFAULT_TABLE));

        // Calling install() again on the same or fresh instances remains idempotent.
        $installer->install();
        $freshInstaller = new ConfigDatabaseSchemaInstaller(
            new DatabaseConfigStorage($connection),
            new DatabaseSnapshotStore($connection),
        );
        self::assertTrue($freshInstaller->isInstalled());
        $freshInstaller->install();
        self::assertTrue($freshInstaller->isInstalled());
    }

    public function testReportsPartialInstallationCorrectly(): void
    {
        $connection = new InMemoryConnection();
        $storage = new DatabaseConfigStorage($connection, 'custom_config');
        $snapshotStore = new DatabaseSnapshotStore($connection, 'custom_snapshots');
        $installer = new ConfigDatabaseSchemaInstaller($storage, $snapshotStore);

        self::assertSame('custom_config', $storage->tableName());
        self::assertSame('custom_snapshots', $snapshotStore->tableName());
        self::assertSame(['custom_config', 'custom_snapshots'], $installer->tables());
        self::assertFalse($installer->isInstalled());

        // Only config table installed -> still false.
        $storage->ensureSchema();
        self::assertTrue($storage->isSchemaInstalled());
        self::assertFalse($snapshotStore->isSchemaInstalled());
        self::assertFalse($installer->isInstalled());

        $installer->install();
        self::assertTrue($installer->isInstalled());

        // Reverse partial case: only snapshot table installed -> still false.
        $connection2 = new InMemoryConnection();
        $storage2 = new DatabaseConfigStorage($connection2, 'cfg_only');
        $snapshotStore2 = new DatabaseSnapshotStore($connection2, 'snap_only');
        $installer2 = new ConfigDatabaseSchemaInstaller($storage2, $snapshotStore2);

        $snapshotStore2->ensureSchema();
        self::assertFalse($storage2->isSchemaInstalled());
        self::assertTrue($snapshotStore2->isSchemaInstalled());
        self::assertFalse($installer2->isInstalled());

        $installer2->install();
        self::assertTrue($installer2->isInstalled());
        self::assertTrue($connection2->schema()->hasTable('cfg_only'));
        self::assertTrue($connection2->schema()->hasTable('snap_only'));
    }

    public function testOperatesOnlyOnActiveDatabaseBackedStore(): void
    {
        $connection = new InMemoryConnection();
        $dbStorage = new DatabaseConfigStorage($connection);
        $memorySnapshots = new InMemorySnapshotStore();
        $storageOnlyInstaller = new ConfigDatabaseSchemaInstaller($dbStorage, $memorySnapshots);

        self::assertSame([DatabaseConfigStorage::DEFAULT_TABLE], $storageOnlyInstaller->tables());
        self::assertFalse($storageOnlyInstaller->isInstalled());
        $storageOnlyInstaller->install();
        self::assertTrue($storageOnlyInstaller->isInstalled());
        self::assertTrue($connection->schema()->hasTable(DatabaseConfigStorage::DEFAULT_TABLE));
        self::assertFalse($connection->schema()->hasTable(DatabaseSnapshotStore::DEFAULT_TABLE));

        $connection2 = new InMemoryConnection();
        $memoryStorage = new InMemoryConfigStorage();
        $dbSnapshots = new DatabaseSnapshotStore($connection2);
        $snapshotOnlyInstaller = new ConfigDatabaseSchemaInstaller($memoryStorage, $dbSnapshots);

        self::assertSame([DatabaseSnapshotStore::DEFAULT_TABLE], $snapshotOnlyInstaller->tables());
        self::assertFalse($snapshotOnlyInstaller->isInstalled());
        $snapshotOnlyInstaller->install();
        self::assertTrue($snapshotOnlyInstaller->isInstalled());
        self::assertFalse($connection2->schema()->hasTable(DatabaseConfigStorage::DEFAULT_TABLE));
        self::assertTrue($connection2->schema()->hasTable(DatabaseSnapshotStore::DEFAULT_TABLE));
    }

    public function testNoOpsSafelyForNonDatabaseStores(): void
    {
        $inMemoryInstaller = new ConfigDatabaseSchemaInstaller(
            new InMemoryConfigStorage(),
            new InMemorySnapshotStore(),
        );

        self::assertSame(ConfigModule::NAME, $inMemoryInstaller->name());
        self::assertSame([], $inMemoryInstaller->tables());
        self::assertTrue($inMemoryInstaller->isInstalled());
        $inMemoryInstaller->install();
        self::assertTrue($inMemoryInstaller->isInstalled());

        $nonExistentDir = sys_get_temp_dir() . '/phrame-config-no-db-' . bin2hex(random_bytes(8));
        $fileInstaller = new ConfigDatabaseSchemaInstaller(
            new FileConfigStorage($nonExistentDir),
            new InMemorySnapshotStore(),
        );

        self::assertSame([], $fileInstaller->tables());
        self::assertTrue($fileInstaller->isInstalled());
        $fileInstaller->install();
        self::assertDirectoryDoesNotExist($nonExistentDir);
    }

    public function testConfigModuleIntegratesWithSchemaInstallRunnerForDatabaseStores(): void
    {
        $connection = new InMemoryConnection();

        $kernel = new Kernel([
            new DatabaseModule($connection),
            new ConfigModule(
                storage: new DatabaseConfigStorage($connection),
                snapshotStore: new DatabaseSnapshotStore($connection),
            ),
        ]);
        $kernel->boot();

        $runner = $kernel->container()->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $runner);

        self::assertSame([
            'phrame.config' => [
                'name' => 'phrame.config',
                'installed' => false,
                'tables' => ['phrame_config', 'phrame_config_snapshots'],
            ],
        ], $runner->status());

        $report = $runner->installAll();
        self::assertSame(['phrame.config'], $report->installers);
        self::assertSame(['phrame_config', 'phrame_config_snapshots'], $report->tables);
        self::assertSame(
            ['phrame.config' => ['phrame_config', 'phrame_config_snapshots']],
            $report->tablesByInstaller,
        );

        self::assertSame([
            'phrame.config' => [
                'name' => 'phrame.config',
                'installed' => true,
                'tables' => ['phrame_config', 'phrame_config_snapshots'],
            ],
        ], $runner->status());

        // Second run is idempotent.
        $secondReport = $runner->installAll();
        self::assertSame($report->toArray(), $secondReport->toArray());
    }

    public function testConfigModuleIntegratesWithSchemaInstallRunnerForInMemoryStores(): void
    {
        $connection = new InMemoryConnection();

        $kernel = new Kernel([
            new DatabaseModule($connection),
            new ConfigModule(),
        ]);
        $kernel->boot();

        $runner = $kernel->container()->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $runner);

        self::assertSame([
            'phrame.config' => [
                'name' => 'phrame.config',
                'installed' => true,
                'tables' => [],
            ],
        ], $runner->status());

        $report = $runner->installAll();
        self::assertSame(['phrame.config'], $report->installers);
        self::assertSame([], $report->tables);
        self::assertSame(['phrame.config' => []], $report->tablesByInstaller);
        self::assertFalse($connection->schema()->hasTable(DatabaseConfigStorage::DEFAULT_TABLE));
        self::assertFalse($connection->schema()->hasTable(DatabaseSnapshotStore::DEFAULT_TABLE));
    }

    public function testConfigModuleTagsSchemaInstallerWithPriority150(): void
    {
        self::assertSame(150, ConfigModule::SCHEMA_INSTALLER_PRIORITY);

        $connection = new InMemoryConnection();
        $lowerPriorityModule = $this->dummyInstallerModule('test.after', 149);
        $higherPriorityModule = $this->dummyInstallerModule('test.before', 151);

        $kernel = new Kernel([
            new DatabaseModule($connection),
            $lowerPriorityModule,
            new ConfigModule(
                storage: new DatabaseConfigStorage($connection),
                snapshotStore: new DatabaseSnapshotStore($connection),
            ),
            $higherPriorityModule,
        ]);
        $kernel->boot();

        $runner = $kernel->container()->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $runner);

        $report = $runner->installAll();
        self::assertSame(['test.before', 'phrame.config', 'test.after'], $report->installers);
    }

    private function dummyInstallerModule(string $installerName, int $priority): ModuleInterface
    {
        return new readonly class ($installerName, $priority) implements ModuleInterface {
            public function __construct(
                private string $installerName,
                private int $priority,
            ) {}

            public function name(): string
            {
                return $this->installerName . '.module';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $name = $this->installerName;
                $serviceId = 'test.schema_installer.' . $name;

                $builder->singleton(
                    $serviceId,
                    static fn(): SchemaInstallerInterface => new readonly class ($name) implements SchemaInstallerInterface {
                        public function __construct(private string $name) {}

                        public function name(): string
                        {
                            return $this->name;
                        }

                        public function tables(): array
                        {
                            return [];
                        }

                        public function isInstalled(): bool
                        {
                            return true;
                        }

                        public function install(): void {}
                    },
                );
                $builder->tag($serviceId, SchemaInstallerInterface::SERVICE_TAG, $this->priority);
            }

            public function boot(ContainerInterface $container): void {}
        };
    }
}
