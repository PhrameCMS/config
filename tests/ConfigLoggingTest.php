<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\ConfigSnapshot;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Contract\TransactionalConfigStorageInterface;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Config\Exception\SnapshotNotFoundException;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Config\Storage\DatabaseSnapshotStore;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Config\Tests\Storage\SpyDatabaseConnection;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

final class ConfigLoggingTest extends TestCase
{
    public function testSyncAndInlineImportSchemaValidationMismatchLogsWarningWithoutLeakingRawValues(): void
    {
        $storage = new InMemoryConfigStorage();
        $syncStorage = new InMemoryConfigStorage();
        $secretValue = 'sk_live_super_secret_token_987654321';
        $syncStorage->write('integration.payment', [
            'api_secret' => $secretValue,
            'label' => 'X',
            'unexpected_field' => $secretValue,
        ]);

        $provider = $this->schemaProvider('integration.payment', [
            'type' => 'object',
            'required' => ['label', 'api_secret'],
            'properties' => [
                'label' => ['type' => 'string', 'minLength' => 3],
                'api_secret' => ['type' => 'string', 'minLength' => 1],
            ],
            'additionalProperties' => false,
        ]);

        $loggerFactory = $this->createSpyLoggerFactory();
        $manager = new ConfigManager(
            storage: $storage,
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: [$provider],
            syncStorage: $syncStorage,
            loggerFactory: $loggerFactory,
        );

        // 1. Live importFromStorage emits a warning on the 'config' channel with config_name and error summary
        try {
            $manager->importFromStorage();
            self::fail('Expected ConfigValidationException.');
        } catch (ConfigValidationException $e) {
            self::assertSame('integration.payment', $e->configName());
        }

        $records = $loggerFactory->records();
        self::assertCount(1, $records);
        self::assertSame(ConfigManager::LOG_CHANNEL, $records[0]['channel']);
        self::assertSame('warning', $records[0]['level']);
        self::assertSame('Config schema validation mismatch during import for "{config_name}".', $records[0]['message']);
        self::assertSame([
            'config_name' => 'integration.payment',
            'error_count' => 2,
            'errors' => [
                [
                    'path' => '/label',
                    'message' => 'Must be at least 3 character(s) long.',
                    'keyword' => 'minLength',
                ],
                [
                    'path' => '/unexpected_field',
                    'message' => 'Additional property "unexpected_field" is not allowed.',
                    'keyword' => 'additionalProperties',
                ],
            ],
            'dry_run' => false,
        ], $records[0]['context']);

        // Security invariant: raw sensitive config values MUST NEVER appear in logged message or context
        $serializedRecord = json_encode($records[0], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($secretValue, $serializedRecord);

        // 2. Dry-run inline import also logs warning with dry_run: true
        $loggerFactory->clear();

        try {
            $manager->import(
                configs: ['integration.payment' => ['label' => 'X', 'api_secret' => $secretValue]],
                dryRun: true,
            );
            self::fail('Expected ConfigValidationException.');
        } catch (ConfigValidationException $e) {
            self::assertSame('integration.payment', $e->configName());
        }

        $dryRecords = $loggerFactory->records();
        self::assertCount(1, $dryRecords);
        self::assertSame('config', $dryRecords[0]['channel']);
        self::assertSame('warning', $dryRecords[0]['level']);
        self::assertSame('integration.payment', $dryRecords[0]['context']['config_name']);
        self::assertSame(1, $dryRecords[0]['context']['error_count']);
        self::assertTrue($dryRecords[0]['context']['dry_run']);
        self::assertStringNotContainsString($secretValue, json_encode($dryRecords[0], JSON_THROW_ON_ERROR));

        // 3. Direct set() / validate() mismatches do not emit sync/import warnings
        $loggerFactory->clear();
        try {
            $manager->set('integration.payment', ['label' => 'X', 'api_secret' => $secretValue]);
            self::fail('Expected ConfigValidationException.');
        } catch (ConfigValidationException) {
        }
        self::assertSame([], $loggerFactory->records());
    }

    public function testImportStorageFailuresLogErrorAndRethrowAcrossAllPhases(): void
    {
        // A. Sync storage readAll failure during importFromStorage()
        $failingSync = new class implements ConfigStorageInterface {
            public function exists(string $name): bool
            {
                return false;
            }

            public function read(string $name): ?array
            {
                return null;
            }

            public function write(string $name, array $data): void {}

            public function delete(string $name): void {}

            public function listAll(string $prefix = ''): array
            {
                return [];
            }

            public function readAll(string $prefix = ''): array
            {
                throw new RuntimeException('Sync directory unreadable.');
            }
        };

        $loggerFactory = $this->createSpyLoggerFactory();
        $syncFailManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            syncStorage: $failingSync,
            loggerFactory: $loggerFactory,
        );

        try {
            $syncFailManager->importFromStorage(dryRun: true, prefix: 'system.');
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Sync directory unreadable.', $e->getMessage());
            $records = $loggerFactory->records();
            self::assertCount(1, $records);
            self::assertSame('config', $records[0]['channel']);
            self::assertSame('error', $records[0]['level']);
            self::assertSame('Config import failed while reading sync storage.', $records[0]['message']);
            self::assertSame([
                'exception' => $e,
                'prefix' => 'system.',
                'dry_run' => true,
            ], $records[0]['context']);
        }

        // B. Active storage readAll failure during import() (before snapshot creation or config apply)
        $loggerFactory->clear();
        $readFailManager = new ConfigManager(
            storage: $failingSync,
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            loggerFactory: $loggerFactory,
        );

        try {
            $readFailManager->import(['system.site' => ['name' => 'Test']], dryRun: true, prefix: 'system.');
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Sync directory unreadable.', $e->getMessage());
            $records = $loggerFactory->records();
            self::assertCount(1, $records);
            self::assertSame('config', $records[0]['channel']);
            self::assertSame('error', $records[0]['level']);
            self::assertSame('Config import failed.', $records[0]['message']);
            self::assertSame([
                'exception' => $e,
                'prefix' => 'system.',
                'dry_run' => true,
            ], $records[0]['context']);
            self::assertArrayNotHasKey('snapshot_id', $records[0]['context']);
            self::assertArrayNotHasKey('config_name', $records[0]['context']);
        }

        // C. Non-transactional storage failure on created, updated, and deleted items logs exact config_name + snapshot_id
        foreach (
            [
                ['failOp' => 'write', 'failName' => 'a.created', 'error' => 'Create failed.'],
                ['failOp' => 'write', 'failName' => 'system.site', 'error' => 'Update failed.'],
                ['failOp' => 'delete', 'failName' => 'z.legacy', 'error' => 'Delete failed.'],
            ] as $case
        ) {
            $loggerFactory->clear();
            $inner = new InMemoryConfigStorage();
            $inner->write('system.site', ['name' => 'Before']);
            $inner->write('z.legacy', ['old' => true]);
            $snapshots = new InMemorySnapshotStore();

            $failingStorage = $this->createFailingStorage($inner, $case['failOp'], $case['failName'], $case['error']);
            $manager = new ConfigManager(
                storage: $failingStorage,
                snapshotStore: $snapshots,
                schemaValidator: new JsonSchemaValidator(),
                loggerFactory: $loggerFactory,
            );

            try {
                $manager->import(
                    configs: [
                        'a.created' => ['new' => true],
                        'system.site' => ['name' => 'After'],
                    ],
                    actorId: 'agent:1',
                    deleteMissing: true,
                );
                self::fail('Expected RuntimeException.');
            } catch (RuntimeException $e) {
                self::assertSame($case['error'], $e->getMessage());
                $createdSnapshots = $snapshots->list();
                self::assertCount(1, $createdSnapshots);

                $records = $loggerFactory->records();
                self::assertCount(1, $records);
                self::assertSame('config', $records[0]['channel']);
                self::assertSame('error', $records[0]['level']);
                self::assertSame('Config import failed.', $records[0]['message']);
                self::assertSame([
                    'exception' => $e,
                    'prefix' => '',
                    'dry_run' => false,
                    'snapshot_id' => $createdSnapshots[0]->id,
                    'config_name' => $case['failName'],
                ], $records[0]['context']);
            }
        }
    }

    public function testTransactionalImportFailuresLogConfigNameAndOmitConfigNameOnCommitFailure(): void
    {
        $loggerFactory = $this->createSpyLoggerFactory();
        $connection = new SpyDatabaseConnection();
        $storage = new DatabaseConfigStorage($connection);
        $snapshots = new DatabaseSnapshotStore($connection);
        $storage->ensureSchema();
        $snapshots->ensureSchema();

        $storage->write('system.site', ['name' => 'Original']);
        $storage->write('z.legacy', ['old' => true]);

        $manager = new ConfigManager(
            storage: $storage,
            snapshotStore: $snapshots,
            schemaValidator: new JsonSchemaValidator(),
            loggerFactory: $loggerFactory,
        );

        // 1. Transactional write failure (insert on a.created)
        $connection->beforeMutation = static function (string $operation, string $table): void {
            if ($table === DatabaseConfigStorage::DEFAULT_TABLE && $operation === 'insert') {
                throw new RuntimeException('Transactional insert failed.');
            }
        };

        try {
            $manager->import([
                'a.created' => ['v' => 1],
                'system.site' => ['name' => 'Updated'],
            ], deleteMissing: true);
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Transactional insert failed.', $e->getMessage());
            $records = $loggerFactory->records();
            self::assertCount(1, $records);
            self::assertSame('error', $records[0]['level']);
            self::assertSame('a.created', $records[0]['context']['config_name']);
            self::assertSame($e, $records[0]['context']['exception']);
            self::assertIsString($records[0]['context']['snapshot_id']);
        }

        // 2. Transactional delete failure (delete on z.legacy)
        $loggerFactory->clear();
        $connection->beforeMutation = static function (string $operation, string $table): void {
            if ($table === DatabaseConfigStorage::DEFAULT_TABLE && $operation === 'delete') {
                throw new RuntimeException('Transactional delete failed.');
            }
        };

        try {
            $manager->import([
                'a.created' => ['v' => 1],
                'system.site' => ['name' => 'Updated'],
            ], deleteMissing: true);
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Transactional delete failed.', $e->getMessage());
            $records = $loggerFactory->records();
            self::assertCount(1, $records);
            self::assertSame('error', $records[0]['level']);
            self::assertSame('z.legacy', $records[0]['context']['config_name']);
            self::assertSame($e, $records[0]['context']['exception']);
        }

        // 3. Transactional commit failure after all writes/deletes succeeded omits config_name
        $loggerFactory->clear();
        $commitFailStorage = new class (new InMemoryConfigStorage()) implements TransactionalConfigStorageInterface {
            public function __construct(private readonly InMemoryConfigStorage $inner) {}

            public function exists(string $name): bool
            {
                return $this->inner->exists($name);
            }

            public function read(string $name): ?array
            {
                return $this->inner->read($name);
            }

            public function write(string $name, array $data): void
            {
                $this->inner->write($name, $data);
            }

            public function delete(string $name): void
            {
                $this->inner->delete($name);
            }

            public function listAll(string $prefix = ''): array
            {
                return $this->inner->listAll($prefix);
            }

            public function readAll(string $prefix = ''): array
            {
                return $this->inner->readAll($prefix);
            }

            public function transactional(callable $callback): mixed
            {
                $callback();

                throw new RuntimeException('Commit failed.');
            }
        };

        $commitManager = new ConfigManager(
            storage: $commitFailStorage,
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            loggerFactory: $loggerFactory,
        );

        try {
            $commitManager->import(['system.site' => ['name' => 'Will Fail Commit']]);
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Commit failed.', $e->getMessage());
            $records = $loggerFactory->records();
            self::assertCount(1, $records);
            self::assertSame('error', $records[0]['level']);
            self::assertSame($e, $records[0]['context']['exception']);
            self::assertIsString($records[0]['context']['snapshot_id']);
            self::assertArrayNotHasKey('config_name', $records[0]['context']);
        }
    }

    public function testRollbackStorageFailuresLogErrorAndRethrowWhileMissingSnapshotStaysQuiet(): void
    {
        $loggerFactory = $this->createSpyLoggerFactory();
        $inner = new InMemoryConfigStorage();
        $inner->write('system.site', ['name' => 'V1']);
        $snapshots = new InMemorySnapshotStore();

        $baseManager = new ConfigManager(
            storage: $inner,
            snapshotStore: $snapshots,
            schemaValidator: new JsonSchemaValidator(),
            loggerFactory: $loggerFactory,
        );

        // 1. Missing snapshot throws SnapshotNotFoundException without logging an error
        try {
            $baseManager->rollback('snap_missing');
            self::fail('Expected SnapshotNotFoundException.');
        } catch (SnapshotNotFoundException $e) {
            self::assertSame('snap_missing', $e->snapshotId());
        }
        self::assertSame([], $loggerFactory->records());

        // Capture a valid snapshot of V1 and mutate active state to V2
        $v2Result = $baseManager->set('system.site', ['name' => 'V2']);
        $targetSnapshotId = $v2Result->snapshotId;
        self::assertIsString($targetSnapshotId);

        // 2. Snapshot store failure during rollback() logs error without pre_rollback_snapshot_id or config_name
        $loggerFactory->clear();
        $failingSnapshotStore = new class implements SnapshotStoreInterface {
            public function create(array $configState, string $actorId, string $reason): ConfigSnapshot
            {
                throw new RuntimeException('Snapshot write unavailable.');
            }

            public function get(string $id): ?ConfigSnapshot
            {
                throw new RuntimeException('Snapshot store connection lost.');
            }

            public function list(int $limit = 50): array
            {
                return [];
            }
        };

        $snapFailManager = new ConfigManager(
            storage: $inner,
            snapshotStore: $failingSnapshotStore,
            schemaValidator: new JsonSchemaValidator(),
            loggerFactory: $loggerFactory,
        );

        try {
            $snapFailManager->rollback($targetSnapshotId, dryRun: true);
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Snapshot store connection lost.', $e->getMessage());
            $records = $loggerFactory->records();
            self::assertCount(1, $records);
            self::assertSame('config', $records[0]['channel']);
            self::assertSame('error', $records[0]['level']);
            self::assertSame('Config rollback to snapshot "{snapshot_id}" failed.', $records[0]['message']);
            self::assertSame([
                'exception' => $e,
                'snapshot_id' => $targetSnapshotId,
                'dry_run' => true,
            ], $records[0]['context']);
            self::assertArrayNotHasKey('pre_rollback_snapshot_id', $records[0]['context']);
            self::assertArrayNotHasKey('config_name', $records[0]['context']);
        }

        // 3. Storage write failure during live rollback logs snapshot_id, pre_rollback_snapshot_id, and config_name
        $loggerFactory->clear();
        $failingStorage = $this->createFailingStorage($inner, 'write', 'system.site', 'Rollback write failed.');
        $rollbackFailManager = new ConfigManager(
            storage: $failingStorage,
            snapshotStore: $snapshots,
            schemaValidator: new JsonSchemaValidator(),
            loggerFactory: $loggerFactory,
        );

        try {
            $rollbackFailManager->rollback($targetSnapshotId, actorId: 'user:ops');
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Rollback write failed.', $e->getMessage());
            $latestSnapshot = $snapshots->list(1)[0] ?? null;
            self::assertNotNull($latestSnapshot);

            $records = $loggerFactory->records();
            self::assertCount(1, $records);
            self::assertSame('config', $records[0]['channel']);
            self::assertSame('error', $records[0]['level']);
            self::assertSame('Config rollback to snapshot "{snapshot_id}" failed.', $records[0]['message']);
            self::assertSame([
                'exception' => $e,
                'snapshot_id' => $targetSnapshotId,
                'dry_run' => false,
                'pre_rollback_snapshot_id' => $latestSnapshot->id,
                'config_name' => 'system.site',
            ], $records[0]['context']);
        }
    }

    public function testSuccessfulImportExportAndRollbackEmitNoWarningOrErrorLogs(): void
    {
        $loggerFactory = $this->createSpyLoggerFactory();
        $storage = new InMemoryConfigStorage();
        $syncStorage = new InMemoryConfigStorage();
        $snapshots = new InMemorySnapshotStore();

        $provider = $this->schemaProvider('system.site', [
            'type' => 'object',
            'required' => ['name'],
            'properties' => ['name' => ['type' => 'string', 'minLength' => 1]],
            'additionalProperties' => false,
        ]);

        $manager = new ConfigManager(
            storage: $storage,
            snapshotStore: $snapshots,
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: [$provider],
            syncStorage: $syncStorage,
            loggerFactory: $loggerFactory,
        );

        $manager->set('system.site', ['name' => 'Initial']);
        $manager->export(dryRun: true);
        $manager->export();

        $syncStorage->write('system.site', ['name' => 'Synced']);
        $manager->importFromStorage(dryRun: true);
        $importResult = $manager->importFromStorage();
        self::assertIsString($importResult->snapshotId);

        $manager->import(['system.site' => ['name' => 'Synced']]); // no-op import
        $manager->rollback($importResult->snapshotId, dryRun: true);
        $rollbackResult = $manager->rollback($importResult->snapshotId);
        self::assertIsString($rollbackResult->snapshotId);

        // No-op rollback to matching state
        $manager->rollback($importResult->snapshotId);

        $manager->delete('system.site');

        self::assertSame([], $loggerFactory->records());
    }

    public function testConfigModuleWiresLoggerChannelFactoryAndRemainsCompatibleWithoutIt(): void
    {
        $loggerFactory = $this->createSpyLoggerFactory();
        $siteSchema = $this->schemaProvider('system.site', [
            'type' => 'object',
            'required' => ['name'],
            'properties' => ['name' => ['type' => 'string', 'minLength' => 2]],
            'additionalProperties' => false,
        ]);

        $loggingModule = new class ($loggerFactory, $siteSchema) implements ModuleInterface {
            public function __construct(
                private readonly LoggerChannelFactoryInterface $loggerFactory,
                private readonly ConfigSchemaProviderInterface $siteSchema,
            ) {}

            public function name(): string
            {
                return 'test.logging';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    LoggerChannelFactoryInterface::class,
                    fn(): LoggerChannelFactoryInterface => $this->loggerFactory,
                );
                $builder->singleton(
                    'test.site_schema',
                    fn(): ConfigSchemaProviderInterface => $this->siteSchema,
                    [ConfigSchemaProviderInterface::SERVICE_TAG],
                );
                $builder->singleton(PolicyEnforcerInterface::class, static fn(): PolicyEnforcerInterface => new class implements PolicyEnforcerInterface {
                    public function assertAllowed(
                        ActorInterface $actor,
                        string $operation,
                        array $requiredPermissions,
                        array $context = [],
                    ): void {}
                });
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new ConfigModule(),
            $loggingModule,
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        $actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'user:1';
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return ['*'];
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): string
            {
                return 'sess-1';
            }
        };

        try {
            $bus->execute(new OperationRequest(
                operation: 'config.import',
                input: [
                    'configs' => [
                        'system.site' => ['name' => 'A'],
                    ],
                ],
                context: new ExecutionContext($actor, 'corr-module-log'),
            ));
            self::fail('Expected ConfigValidationException.');
        } catch (ConfigValidationException) {
        }

        $configRecords = array_values(array_filter(
            $loggerFactory->records(),
            static fn(array $record): bool => $record['channel'] === ConfigManager::LOG_CHANNEL,
        ));
        self::assertCount(1, $configRecords);
        self::assertSame('warning', $configRecords[0]['level']);
        self::assertSame('system.site', $configRecords[0]['context']['config_name']);

        // Standalone ContainerBuilder without LoggerChannelFactoryInterface resolves ConfigManager cleanly
        $builder = new ContainerBuilder();
        $builder->singleton(SchemaValidatorInterface::class, JsonSchemaValidator::class);
        (new ConfigModule())->register($builder);
        $minimalContainer = $builder->build();

        $minimalManager = $minimalContainer->get(ConfigManager::class);
        self::assertInstanceOf(ConfigManager::class, $minimalManager);
        $minimalManager->import(['system.site' => ['name' => 'Standalone']]);
        self::assertSame(['name' => 'Standalone'], $minimalManager->get('system.site'));

        // Direct ConfigManager without loggerFactory (default null) rethrows validation and storage failures cleanly
        $noLoggerManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: [$siteSchema],
        );

        try {
            $noLoggerManager->import(['system.site' => ['name' => 'A']]);
            self::fail('Expected ConfigValidationException.');
        } catch (ConfigValidationException $e) {
            self::assertSame('system.site', $e->configName());
        }
    }

    private function createSpyLoggerFactory(): SpyLoggerChannelFactory
    {
        return new SpyLoggerChannelFactory();
    }

    private function createFailingStorage(
        InMemoryConfigStorage $inner,
        string $failOperation,
        string $failConfigName,
        string $errorMessage,
    ): ConfigStorageInterface {
        return new class ($inner, $failOperation, $failConfigName, $errorMessage) implements ConfigStorageInterface {
            public function __construct(
                private readonly InMemoryConfigStorage $inner,
                private readonly string $failOperation,
                private readonly string $failConfigName,
                private readonly string $errorMessage,
            ) {}

            public function exists(string $name): bool
            {
                return $this->inner->exists($name);
            }

            public function read(string $name): ?array
            {
                return $this->inner->read($name);
            }

            public function write(string $name, array $data): void
            {
                if ($this->failOperation === 'write' && $name === $this->failConfigName) {
                    throw new RuntimeException($this->errorMessage);
                }

                $this->inner->write($name, $data);
            }

            public function delete(string $name): void
            {
                if ($this->failOperation === 'delete' && $name === $this->failConfigName) {
                    throw new RuntimeException($this->errorMessage);
                }

                $this->inner->delete($name);
            }

            public function listAll(string $prefix = ''): array
            {
                return $this->inner->listAll($prefix);
            }

            public function readAll(string $prefix = ''): array
            {
                return $this->inner->readAll($prefix);
            }
        };
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function schemaProvider(string $prefix, array $schema): ConfigSchemaProviderInterface
    {
        return new readonly class ($prefix, $schema) implements ConfigSchemaProviderInterface {
            /**
             * @param array<string, mixed> $schema
             */
            public function __construct(
                private string $prefix,
                private array $schema,
            ) {}

            public function prefix(): string
            {
                return $this->prefix;
            }

            public function schema(): array
            {
                return $this->schema;
            }
        };
    }
}
