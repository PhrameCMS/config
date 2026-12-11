<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use ArrayObject;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Event\ConfigChangedEvent;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Config\Storage\DatabaseSnapshotStore;
use PhrameCms\Config\Storage\FileConfigStorage;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Driver\InMemoryConnection;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use stdClass;

final class ConfigModuleOperationBusTest extends TestCase
{
    private string $syncDir;

    protected function setUp(): void
    {
        $this->syncDir = sys_get_temp_dir() . '/phrame-config-sync-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->syncDir);
    }

    public function testEndToEndOperationBusWorkflowCoversAllNineOperations(): void
    {
        $connection = new InMemoryConnection();
        $auditLogger = new InMemoryAuditLogger();
        /** @var ArrayObject<int, ConfigChangedEvent> $events */
        $events = new ArrayObject();

        $siteSchema = $this->schemaProvider('system.site', [
            'type' => 'object',
            'required' => ['name', 'slogan'],
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1],
                'slogan' => ['type' => 'string'],
            ],
            'additionalProperties' => false,
        ]);

        $bundleSchema = $this->schemaProvider('entity.bundle.', [
            'type' => 'object',
            'required' => ['label'],
            'properties' => [
                'label' => ['type' => 'string', 'minLength' => 2],
            ],
            'additionalProperties' => false,
        ]);

        $appModule = $this->appModule(
            auditLogger: $auditLogger,
            events: $events,
            schemaProviders: [$siteSchema, $bundleSchema],
        );

        $configModule = new ConfigModule(
            storage: new DatabaseConfigStorage($connection),
            snapshotStore: new DatabaseSnapshotStore($connection),
            syncStorage: new FileConfigStorage($this->syncDir),
        );

        self::assertSame('phrame.config', $configModule->name());
        self::assertSame([], $configModule->dependencies());

        $kernel = new Kernel([$configModule, $appModule]);
        $kernel->boot();

        $container = $kernel->container();
        $registry = $container->get(OperationRegistry::class);
        $bus = $container->get(OperationBus::class);
        $validator = $container->get(SchemaValidatorInterface::class);
        $manager = $container->get(ConfigManager::class);

        self::assertInstanceOf(OperationRegistry::class, $registry);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(SchemaValidatorInterface::class, $validator);
        self::assertInstanceOf(ConfigManager::class, $manager);

        $expectedOperations = [
            'config.list' => ['perm' => ['config.read'], 'discovery' => [], 'dryRun' => false, 'mutates' => false],
            'config.get' => ['perm' => [], 'discovery' => ['config.read', 'config.*.read'], 'dryRun' => false, 'mutates' => false],
            'config.set' => ['perm' => [], 'discovery' => ['config.write', 'config.*.write'], 'dryRun' => true, 'mutates' => true],
            'config.delete' => ['perm' => [], 'discovery' => ['config.write', 'config.*.write'], 'dryRun' => true, 'mutates' => true],
            'config.diff' => ['perm' => ['config.read'], 'discovery' => [], 'dryRun' => false, 'mutates' => false],
            'config.export' => ['perm' => ['config.export'], 'discovery' => [], 'dryRun' => true, 'mutates' => true],
            'config.import' => ['perm' => ['config.import'], 'discovery' => [], 'dryRun' => true, 'mutates' => true],
            'config.snapshots' => ['perm' => ['config.read'], 'discovery' => [], 'dryRun' => false, 'mutates' => false],
            'config.rollback' => ['perm' => ['config.import'], 'discovery' => [], 'dryRun' => true, 'mutates' => true],
        ];

        foreach ($expectedOperations as $name => $spec) {
            self::assertTrue($registry->has($name), sprintf('Missing operation "%s".', $name));
            $meta = $registry->get($name)->metadata();
            self::assertSame($spec['perm'], $meta->requiredPermissions);
            self::assertSame($spec['discovery'], $meta->discoveryPermissionPatterns);
            self::assertSame($spec['dryRun'], $meta->supportsDryRun);
            self::assertSame($spec['mutates'], $meta->mutatesState);
        }

        $actor = $this->actor('agent:builder', [
            'config.read',
            'config.write',
            'config.export',
            'config.import',
        ]);

        // 1. config.set dry_run: true leaves storage and snapshots untouched
        $drySet = $bus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'system.site',
                'data' => ['slogan' => 'AI-first', 'name' => 'PhrameCMS'],
            ],
            context: new ExecutionContext($actor, 'corr-1', dryRun: true),
        ));
        self::assertTrue($drySet->dryRun);
        self::assertNull($drySet->data['snapshot_id']);
        self::assertSame(1, $this->diffBucketCount($drySet->diff, 'created'));
        self::assertSame([], $manager->list());
        self::assertSame([], $manager->snapshots());
        self::assertTrue($validator->validate($drySet->data, $registry->get('config.set')->metadata()->outputSchema)->isValid());

        // 2. config.set live creates snapshot, writes, and emits ConfigChangedEvent
        $liveSet = $bus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'system.site',
                'data' => ['slogan' => 'AI-first', 'name' => 'PhrameCMS'],
                'reason' => 'Initial site config',
            ],
            context: new ExecutionContext($actor, 'corr-2', idempotencyKey: 'set-site-1'),
        ));
        self::assertFalse($liveSet->dryRun);
        self::assertIsString($liveSet->data['snapshot_id']);
        self::assertNotNull($liveSet->afterHash);
        self::assertTrue($validator->validate($liveSet->data, $registry->get('config.set')->metadata()->outputSchema)->isValid());

        // Idempotent retry does not execute twice
        $retrySet = $bus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'system.site',
                'data' => ['slogan' => 'AI-first', 'name' => 'PhrameCMS'],
                'reason' => 'Initial site config',
            ],
            context: new ExecutionContext($actor, 'corr-2b', idempotencyKey: 'set-site-1'),
        ));
        self::assertSame($liveSet->data, $retrySet->data);

        // Add second config for prefix/list/export tests
        $bus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'entity.bundle.article',
                'data' => ['label' => 'Article'],
            ],
            context: new ExecutionContext($actor, 'corr-3'),
        ));

        // 3. config.list
        $listAll = $bus->execute(new OperationRequest(
            operation: 'config.list',
            input: [],
            context: new ExecutionContext($actor, 'corr-4'),
        ));
        self::assertFalse($listAll->dryRun);
        self::assertSame(['entity.bundle.article', 'system.site'], $listAll->data['names']);
        self::assertSame(2, $listAll->data['count']);
        self::assertTrue($validator->validate($listAll->data, $registry->get('config.list')->metadata()->outputSchema)->isValid());

        $listPrefix = $bus->execute(new OperationRequest(
            operation: 'config.list',
            input: ['prefix' => 'entity.bundle.'],
            context: new ExecutionContext($actor, 'corr-5'),
        ));
        self::assertSame(['entity.bundle.article'], $listPrefix->data['names']);

        // 4. config.get (existing and non-existing)
        $getFound = $bus->execute(new OperationRequest(
            operation: 'config.get',
            input: ['name' => 'system.site'],
            context: new ExecutionContext($actor, 'corr-6'),
        ));
        self::assertFalse($getFound->dryRun);
        self::assertTrue($getFound->data['exists']);
        self::assertSame(['name' => 'PhrameCMS', 'slogan' => 'AI-first'], $getFound->data['data']);
        self::assertTrue($validator->validate($getFound->data, $registry->get('config.get')->metadata()->outputSchema)->isValid());

        $getMissing = $bus->execute(new OperationRequest(
            operation: 'config.get',
            input: ['name' => 'system.missing'],
            context: new ExecutionContext($actor, 'corr-7'),
        ));
        self::assertFalse($getMissing->dryRun);
        self::assertFalse($getMissing->data['exists']);
        self::assertNull($getMissing->data['data']);
        self::assertTrue($validator->validate($getMissing->data, $registry->get('config.get')->metadata()->outputSchema)->isValid());

        // 5. config.export (dry-run then live)
        $dryExport = $bus->execute(new OperationRequest(
            operation: 'config.export',
            input: [],
            context: new ExecutionContext($actor, 'corr-8', dryRun: true),
        ));
        self::assertTrue($dryExport->dryRun);
        self::assertSame(2, $this->diffBucketCount($dryExport->diff, 'created'));
        self::assertFileDoesNotExist($this->syncDir . '/system.site.json');
        self::assertTrue($validator->validate($dryExport->data, $registry->get('config.export')->metadata()->outputSchema)->isValid());

        $liveExport = $bus->execute(new OperationRequest(
            operation: 'config.export',
            input: [],
            context: new ExecutionContext($actor, 'corr-9'),
        ));
        self::assertFalse($liveExport->dryRun);
        self::assertSame('sync', $liveExport->target);
        self::assertSame(2, $liveExport->data['count']);
        self::assertFileExists($this->syncDir . '/system.site.json');
        self::assertFileExists($this->syncDir . '/entity.bundle.article.json');

        // 6. config.diff (inline configs, sync, snapshot_id)
        $diffInline = $bus->execute(new OperationRequest(
            operation: 'config.diff',
            input: [
                'configs' => [
                    'system.site' => ['name' => 'PhrameCMS v2', 'slogan' => 'AI-first'],
                ],
            ],
            context: new ExecutionContext($actor, 'corr-10'),
        ));
        self::assertFalse($diffInline->data['empty']);
        self::assertSame(1, $this->diffBucketCount($diffInline->diff, 'updated'));
        self::assertSame(1, $this->diffBucketCount($diffInline->diff, 'deleted'));
        self::assertTrue($validator->validate($diffInline->data, $registry->get('config.diff')->metadata()->outputSchema)->isValid());

        $diffSync = $bus->execute(new OperationRequest(
            operation: 'config.diff',
            input: [],
            context: new ExecutionContext($actor, 'corr-11'),
        ));
        self::assertSame('sync', $diffSync->target);
        self::assertTrue($diffSync->data['empty']);

        // 7. config.import (dry-run, atomic failure, and live import)
        $dryImport = $bus->execute(new OperationRequest(
            operation: 'config.import',
            input: [
                'configs' => [
                    'system.site' => ['name' => 'Preview Name', 'slogan' => 'AI-first'],
                ],
            ],
            context: new ExecutionContext($actor, 'corr-12', dryRun: true),
        ));
        self::assertTrue($dryImport->dryRun);
        self::assertSame(1, $this->diffBucketCount($dryImport->diff, 'updated'));
        self::assertSame('PhrameCMS', $manager->get('system.site')['name'] ?? null);
        self::assertTrue($validator->validate($dryImport->data, $registry->get('config.import')->metadata()->outputSchema)->isValid());

        // Atomic failure on second item leaves first item untouched
        $snapshotsBeforeInvalidImport = count($manager->snapshots());
        try {
            $bus->execute(new OperationRequest(
                operation: 'config.import',
                input: [
                    'configs' => [
                        'system.site' => ['name' => 'Should Not Persist', 'slogan' => 'AI-first'],
                        'entity.bundle.broken' => ['label' => 'A'], // minLength 2
                    ],
                ],
                context: new ExecutionContext($actor, 'corr-13'),
            ));
            self::fail('Expected ConfigValidationException.');
        } catch (ConfigValidationException $e) {
            self::assertSame('entity.bundle.broken', $e->configName());
        }
        self::assertSame('PhrameCMS', $manager->get('system.site')['name'] ?? null);
        self::assertCount($snapshotsBeforeInvalidImport, $manager->snapshots());

        // Live import succeeds and creates snapshot
        $liveImport = $bus->execute(new OperationRequest(
            operation: 'config.import',
            input: [
                'configs' => [
                    'system.site' => ['name' => 'Imported Site', 'slogan' => 'AI-first'],
                    'entity.bundle.page' => ['label' => 'Page'],
                ],
                'reason' => 'Import batch',
            ],
            context: new ExecutionContext($actor, 'corr-14'),
        ));
        self::assertTrue($liveImport->data['changed']);
        $preImportSnapshotId = $liveImport->data['snapshot_id'];
        self::assertIsString($preImportSnapshotId);
        self::assertSame('Imported Site', $manager->get('system.site')['name'] ?? null);
        self::assertSame(['label' => 'Page'], $manager->get('entity.bundle.page'));

        // 8. config.snapshots
        $snapshotsResult = $bus->execute(new OperationRequest(
            operation: 'config.snapshots',
            input: ['limit' => 10],
            context: new ExecutionContext($actor, 'corr-15'),
        ));
        self::assertFalse($snapshotsResult->dryRun);
        self::assertSame(3, $snapshotsResult->data['count']);
        self::assertIsArray($snapshotsResult->data['snapshots']);
        self::assertIsArray($snapshotsResult->data['snapshots'][0] ?? null);
        self::assertSame($preImportSnapshotId, $snapshotsResult->data['snapshots'][0]['id'] ?? null);
        self::assertTrue($validator->validate($snapshotsResult->data, $registry->get('config.snapshots')->metadata()->outputSchema)->isValid());

        // config.diff against snapshot_id
        $diffSnapshot = $bus->execute(new OperationRequest(
            operation: 'config.diff',
            input: ['snapshot_id' => $preImportSnapshotId],
            context: new ExecutionContext($actor, 'corr-15b'),
        ));
        self::assertFalse($diffSnapshot->dryRun);
        self::assertFalse($diffSnapshot->data['empty']);
        self::assertSame(1, $this->diffBucketCount($diffSnapshot->diff, 'updated'));
        self::assertSame(1, $this->diffBucketCount($diffSnapshot->diff, 'deleted'));

        // 9. config.rollback (dry-run + live)
        $dryRollback = $bus->execute(new OperationRequest(
            operation: 'config.rollback',
            input: ['snapshot_id' => $preImportSnapshotId],
            context: new ExecutionContext($actor, 'corr-16', dryRun: true),
        ));
        self::assertTrue($dryRollback->dryRun);
        self::assertNull($dryRollback->data['pre_rollback_snapshot_id']);
        self::assertSame(1, $this->diffBucketCount($dryRollback->diff, 'updated'));
        self::assertSame(1, $this->diffBucketCount($dryRollback->diff, 'deleted'));
        self::assertSame('Imported Site', $manager->get('system.site')['name'] ?? null);
        self::assertTrue($validator->validate($dryRollback->data, $registry->get('config.rollback')->metadata()->outputSchema)->isValid());

        $eventCountBeforeRollback = $events->count();
        $liveRollback = $bus->execute(new OperationRequest(
            operation: 'config.rollback',
            input: ['snapshot_id' => $preImportSnapshotId],
            context: new ExecutionContext($actor, 'corr-17'),
        ));
        self::assertFalse($liveRollback->dryRun);
        self::assertIsString($liveRollback->data['pre_rollback_snapshot_id']);
        self::assertSame('PhrameCMS', $manager->get('system.site')['name'] ?? null);
        self::assertNull($manager->get('entity.bundle.page'));
        self::assertCount($eventCountBeforeRollback + 1, $events);
        self::assertSame('rollback', $events[$eventCountBeforeRollback]?->operation);
        self::assertTrue($validator->validate($liveRollback->data, $registry->get('config.rollback')->metadata()->outputSchema)->isValid());

        // 10. config.delete (dry-run + live)
        $dryDelete = $bus->execute(new OperationRequest(
            operation: 'config.delete',
            input: ['name' => 'entity.bundle.article'],
            context: new ExecutionContext($actor, 'corr-18', dryRun: true),
        ));
        self::assertTrue($dryDelete->dryRun);
        self::assertNull($dryDelete->data['snapshot_id']);
        self::assertNotNull($manager->get('entity.bundle.article'));
        self::assertTrue($validator->validate($dryDelete->data, $registry->get('config.delete')->metadata()->outputSchema)->isValid());

        $liveDelete = $bus->execute(new OperationRequest(
            operation: 'config.delete',
            input: ['name' => 'entity.bundle.article'],
            context: new ExecutionContext($actor, 'corr-19'),
        ));
        self::assertFalse($liveDelete->dryRun);
        self::assertTrue($liveDelete->data['deleted']);
        self::assertIsString($liveDelete->data['snapshot_id']);
        self::assertNull($manager->get('entity.bundle.article'));
        self::assertTrue($validator->validate($liveDelete->data, $registry->get('config.delete')->metadata()->outputSchema)->isValid());

        // Audit records were captured for all bus executions
        self::assertNotEmpty($auditLogger->all());
    }

    public function testAllOperationSchemasEnforceConstraintsAndModuleUsesContainerClock(): void
    {
        $fixedTime = new DateTimeImmutable('2026-11-23T14:30:00+00:00', new DateTimeZone('UTC'));
        /** @var ArrayObject<int, ConfigChangedEvent> $events */
        $events = new ArrayObject();
        $clockModule = new class ($fixedTime) implements ModuleInterface {
            public function __construct(private readonly DateTimeImmutable $fixedTime) {}

            public function name(): string
            {
                return 'test.clock';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $fixed = $this->fixedTime;
                $builder->singleton(ClockInterface::class, static fn(): ClockInterface => new readonly class ($fixed) implements ClockInterface {
                    public function __construct(private DateTimeImmutable $fixed) {}

                    public function now(): DateTimeImmutable
                    {
                        return $this->fixed;
                    }
                });
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            $clockModule,
            new ConfigModule(),
            $this->appModule(new InMemoryAuditLogger(), $events, []),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        $registry = $kernel->container()->get(OperationRegistry::class);
        $validator = $kernel->container()->get(SchemaValidatorInterface::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(OperationRegistry::class, $registry);
        self::assertInstanceOf(SchemaValidatorInterface::class, $validator);

        $actor = $this->actor('user:1', ['config.read', 'config.write', 'config.export', 'config.import']);

        $set = $bus->execute(new OperationRequest(
            operation: 'config.set',
            input: ['name' => 'system.site', 'data' => ['name' => 'Clocked']],
            context: new ExecutionContext($actor, 'c-clock'),
        ));
        self::assertFalse($set->dryRun);
        self::assertTrue($set->data['changed']);
        self::assertCount(1, $events);
        self::assertSame($fixedTime, $events[0]?->occurredAt);

        $snaps = $bus->execute(new OperationRequest(
            operation: 'config.snapshots',
            input: [],
            context: new ExecutionContext($actor, 'c-snaps'),
        ));
        self::assertIsArray($snaps->data['snapshots']);
        self::assertIsArray($snaps->data['snapshots'][0] ?? null);
        self::assertSame($fixedTime->format(DateTimeImmutable::ATOM), $snaps->data['snapshots'][0]['created_at'] ?? null);

        // Verify all 9 operation input/output schemas reject unknown fields, list-instead-of-object, missing required fields, and invalid bounds
        $invalidInputs = [
            'config.list' => [[1], ['unknown' => 1], ['prefix' => 123]],
            'config.get' => [[1], [], ['name' => 'a'], ['name' => 123], ['name' => 'a.b', 'extra' => 1]],
            'config.set' => [[1], [], ['name' => 'a.b'], ['name' => 'a', 'data' => []], ['name' => 123, 'data' => []], ['name' => 'a.b', 'data' => 'bad'], ['name' => 'a.b', 'data' => [], 'reason' => 123], ['name' => 'a.b', 'data' => [], 'extra' => 1]],
            'config.delete' => [[1], [], ['name' => 'a'], ['name' => 123], ['name' => 'a.b', 'reason' => 123], ['name' => 'a.b', 'extra' => 1]],
            'config.diff' => [[1], ['unknown' => 1], ['prefix' => 123], ['directory' => ''], ['directory' => 123], ['directory' => '/tmp/evil'], ['snapshot_id' => ''], ['snapshot_id' => 123], ['configs' => 'bad'], ['configs' => ['a.b' => 'bad']]],
            'config.export' => [[1], ['unknown' => 1], ['prefix' => 123], ['directory' => ''], ['directory' => 123], ['directory' => '/tmp/evil'], ['delete_extra' => 'yes']],
            'config.import' => [[1], ['unknown' => 1], ['prefix' => 123], ['directory' => ''], ['directory' => 123], ['directory' => '/tmp/evil'], ['delete_missing' => 'no'], ['reason' => 123], ['configs' => 'bad'], ['configs' => ['a.b' => 'bad']]],
            'config.snapshots' => [[1], ['limit' => 0], ['limit' => 501], ['limit' => '10'], ['extra' => 1]],
            'config.rollback' => [[1], [], ['snapshot_id' => ''], ['snapshot_id' => 123], ['snapshot_id' => 's1', 'reason' => 123], ['snapshot_id' => 's1', 'extra' => 1]],
        ];

        foreach ($invalidInputs as $opName => $cases) {
            $inputSchema = $registry->get($opName)->metadata()->inputSchema;
            foreach ($cases as $badInput) {
                self::assertFalse(
                    $validator->validate($badInput, $inputSchema)->isValid(),
                    sprintf('Expected %s inputSchema to reject %s', $opName, json_encode($badInput)),
                );
            }

            $outputSchema = $registry->get($opName)->metadata()->outputSchema;
            self::assertFalse(
                $validator->validate([1], $outputSchema)->isValid(),
                sprintf('Expected %s outputSchema to reject list payload.', $opName),
            );
            self::assertFalse(
                $validator->validate([], $outputSchema)->isValid(),
                sprintf('Expected %s outputSchema to reject empty object.', $opName),
            );
            self::assertFalse(
                $validator->validate(['unexpected_extra' => true], $outputSchema)->isValid(),
                sprintf('Expected %s outputSchema to reject invalid output.', $opName),
            );
        }

        // Valid boundary limit values for config.snapshots
        $snapSchema = $registry->get('config.snapshots')->metadata()->inputSchema;
        self::assertTrue($validator->validate(['limit' => 1], $snapSchema)->isValid());
        self::assertTrue($validator->validate(['limit' => 500], $snapSchema)->isValid());

        // Verify outputSchema property/required/additionalProperties checks on representative invalid outputs
        $validDiff = ['created' => [], 'updated' => [], 'deleted' => []];
        $invalidOutputs = [
            'config.list' => [
                ['names' => ['a.b'], 'count' => 1, 'extra' => 1],
                ['names' => [123], 'count' => 1],
                ['names' => ['a.b'], 'count' => -1],
                ['names' => ['a.b']],
                ['count' => 1],
            ],
            'config.get' => [
                ['name' => 'a.b', 'exists' => true, 'data' => [], 'hash' => null, 'extra' => 1],
                ['name' => 123, 'exists' => true, 'data' => [], 'hash' => null],
                ['name' => 'a.b', 'exists' => 'yes', 'data' => [], 'hash' => null],
                ['name' => 'a.b', 'exists' => true, 'data' => 'bad', 'hash' => null],
                ['name' => 'a.b', 'exists' => true, 'data' => [], 'hash' => 123],
                ['exists' => true, 'data' => [], 'hash' => null],
                ['name' => 'a.b', 'data' => [], 'hash' => null],
                ['name' => 'a.b', 'exists' => true, 'hash' => null],
                ['name' => 'a.b', 'exists' => true, 'data' => []],
            ],
            'config.set' => [
                ['name' => 'a.b', 'changed' => true, 'snapshot_id' => null, 'diff' => $validDiff, 'extra' => 1],
                ['name' => 123, 'changed' => true, 'snapshot_id' => null, 'diff' => $validDiff],
                ['name' => 'a.b', 'changed' => 'yes', 'snapshot_id' => null, 'diff' => $validDiff],
                ['name' => 'a.b', 'changed' => true, 'snapshot_id' => 123, 'diff' => $validDiff],
                ['name' => 'a.b', 'changed' => true, 'snapshot_id' => null, 'diff' => 'bad'],
            ],
            'config.delete' => [
                ['name' => 'a.b', 'deleted' => true, 'snapshot_id' => null, 'diff' => $validDiff, 'extra' => 1],
                ['name' => 123, 'deleted' => true, 'snapshot_id' => null, 'diff' => $validDiff],
                ['name' => 'a.b', 'deleted' => 'yes', 'snapshot_id' => null, 'diff' => $validDiff],
                ['name' => 'a.b', 'deleted' => true, 'snapshot_id' => 123, 'diff' => $validDiff],
            ],
            'config.diff' => [
                ['empty' => true, 'diff' => $validDiff, 'extra' => 1],
                ['empty' => 'yes', 'diff' => $validDiff],
                ['diff' => $validDiff],
                ['empty' => true],
            ],
            'config.export' => [
                ['count' => 0, 'configs' => [], 'diff' => $validDiff, 'extra' => 1],
                ['count' => -1, 'configs' => [], 'diff' => $validDiff],
                ['count' => 0, 'configs' => ['a.b' => 'bad'], 'diff' => $validDiff],
                ['configs' => [], 'diff' => $validDiff],
                ['count' => 0, 'diff' => $validDiff],
                ['count' => 0, 'configs' => []],
            ],
            'config.import' => [
                ['changed' => true, 'snapshot_id' => null, 'diff' => $validDiff, 'extra' => 1],
                ['changed' => 'yes', 'snapshot_id' => null, 'diff' => $validDiff],
                ['changed' => true, 'snapshot_id' => 123, 'diff' => $validDiff],
            ],
            'config.snapshots' => [
                ['count' => 0, 'snapshots' => [], 'extra' => 1],
                ['count' => -1, 'snapshots' => []],
                ['count' => 1, 'snapshots' => [['id' => 123, 'created_at' => 't', 'actor_id' => 'a', 'reason' => 'r', 'hash' => 'h', 'config_count' => 0]]],
                ['count' => 1, 'snapshots' => [['id' => 's', 'created_at' => 't', 'actor_id' => 'a', 'reason' => 'r', 'hash' => 'h', 'config_count' => -1]]],
                ['snapshots' => []],
                ['count' => 0],
            ],
            'config.rollback' => [
                ['snapshot_id' => 's', 'pre_rollback_snapshot_id' => null, 'changed' => true, 'diff' => $validDiff, 'extra' => 1],
                ['snapshot_id' => 123, 'pre_rollback_snapshot_id' => null, 'changed' => true, 'diff' => $validDiff],
                ['snapshot_id' => 's', 'pre_rollback_snapshot_id' => 123, 'changed' => true, 'diff' => $validDiff],
                ['snapshot_id' => 's', 'pre_rollback_snapshot_id' => null, 'changed' => 'yes', 'diff' => $validDiff],
            ],
        ];

        foreach ($invalidOutputs as $opName => $cases) {
            $outputSchema = $registry->get($opName)->metadata()->outputSchema;
            foreach ($cases as $badOutput) {
                self::assertFalse(
                    $validator->validate($badOutput, $outputSchema)->isValid(),
                    sprintf('Expected %s outputSchema to reject %s', $opName, json_encode($badOutput)),
                );
            }
        }
    }

    public function testOperationBusRejectsUnauthorizedOrInvalidRequests(): void
    {
        /** @var ArrayObject<int, ConfigChangedEvent> $events */
        $events = new ArrayObject();
        $kernel = new Kernel([
            new ConfigModule(),
            $this->appModule(new InMemoryAuditLogger(), $events, []),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        $readOnlyActor = $this->actor('agent:reader', ['config.read']);

        // Missing config.write or config.system.site.write scope throws AuthorizationException
        try {
            $bus->execute(new OperationRequest(
                operation: 'config.set',
                input: ['name' => 'system.site', 'data' => ['name' => 'Blocked']],
                context: new ExecutionContext($readOnlyActor, 'corr-auth'),
            ));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.write', 'config.system.site.write'], $e->requiredPermissions());
        }

        // dry_run on non-supporting operation throws ValidationException
        try {
            $bus->execute(new OperationRequest(
                operation: 'config.list',
                input: [],
                context: new ExecutionContext($readOnlyActor, 'corr-dry', dryRun: true),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('does not support dry-run', $e->getMessage());
        }

        // Path traversal name fails inputSchema pattern validation at OperationBus
        try {
            $bus->execute(new OperationRequest(
                operation: 'config.get',
                input: ['name' => '../etc/passwd'],
                context: new ExecutionContext($readOnlyActor, 'corr-bad-name'),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('/name', $e->validationResult()->errorsByPath());
        }

        // Mutually exclusive diff sources rejected
        try {
            $bus->execute(new OperationRequest(
                operation: 'config.diff',
                input: [
                    'configs' => [],
                    'snapshot_id' => 'snap_1',
                ],
                context: new ExecutionContext($readOnlyActor, 'corr-diff-conflict'),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Specify at most one', $e->getMessage());
        }
    }

    public function testConfigModuleSupportsSyncStorageImportExportAndValidatesFactoryTypes(): void
    {
        /** @var ArrayObject<int, ConfigChangedEvent> $events */
        $events = new ArrayObject();
        $kernel = new Kernel([
            new ConfigModule(),
            $this->appModule(new InMemoryAuditLogger(), $events, []),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        $manager = $kernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(ConfigManager::class, $manager);

        $actor = $this->actor('user:admin', ['config.read', 'config.write', 'config.export', 'config.import']);

        // Export without configured syncStorage returns in-memory config map cleanly
        $bus->execute(new OperationRequest(
            operation: 'config.set',
            input: ['name' => 'system.site', 'data' => ['name' => 'Local']],
            context: new ExecutionContext($actor, 'c1'),
        ));

        $exportNoSync = $bus->execute(new OperationRequest(
            operation: 'config.export',
            input: [],
            context: new ExecutionContext($actor, 'c2'),
        ));
        self::assertNull($exportNoSync->target);
        self::assertSame(['system.site' => ['name' => 'Local']], $exportNoSync->data['configs']);

        // Export to configured syncStorage and import back after deleting active config
        /** @var ArrayObject<int, ConfigChangedEvent> $syncEvents */
        $syncEvents = new ArrayObject();
        $syncKernel = new Kernel([
            new ConfigModule(syncStorage: new FileConfigStorage($this->syncDir)),
            $this->appModule(new InMemoryAuditLogger(), $syncEvents, []),
        ]);
        $syncKernel->boot();

        $syncBus = $syncKernel->container()->get(OperationBus::class);
        $syncManager = $syncKernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(OperationBus::class, $syncBus);
        self::assertInstanceOf(ConfigManager::class, $syncManager);

        $syncBus->execute(new OperationRequest(
            operation: 'config.set',
            input: ['name' => 'system.site', 'data' => ['name' => 'Local']],
            context: new ExecutionContext($actor, 'c3a'),
        ));

        $exportSync = $syncBus->execute(new OperationRequest(
            operation: 'config.export',
            input: [],
            context: new ExecutionContext($actor, 'c3'),
        ));
        self::assertSame('sync', $exportSync->target);
        self::assertFileExists($this->syncDir . '/system.site.json');

        $syncBus->execute(new OperationRequest(
            operation: 'config.delete',
            input: ['name' => 'system.site'],
            context: new ExecutionContext($actor, 'c4'),
        ));
        self::assertNull($syncManager->get('system.site'));

        $diffSync = $syncBus->execute(new OperationRequest(
            operation: 'config.diff',
            input: [],
            context: new ExecutionContext($actor, 'c5'),
        ));
        self::assertSame('sync', $diffSync->target);
        self::assertSame(1, $this->diffBucketCount($diffSync->diff, 'created'));

        $importSync = $syncBus->execute(new OperationRequest(
            operation: 'config.import',
            input: [],
            context: new ExecutionContext($actor, 'c6'),
        ));
        self::assertSame('sync', $importSync->target);
        self::assertSame(['name' => 'Local'], $syncManager->get('system.site'));

        // Invalid tagged schema provider service throws ConfigException when ConfigManager resolves
        $badSchemaKernel = new Kernel([
            new ConfigModule(),
            new class implements ModuleInterface {
                public function name(): string
                {
                    return 'bad.schema';
                }

                public function dependencies(): array
                {
                    return [];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(
                        'bad.provider',
                        static fn(): stdClass => new stdClass(),
                        [ConfigSchemaProviderInterface::SERVICE_TAG],
                    );
                }

                public function boot(ContainerInterface $container): void {}
            },
        ]);
        $badSchemaKernel->boot();

        try {
            $badSchemaKernel->container()->get(ConfigManager::class);
            self::fail('Expected ContainerException wrapping ConfigException.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(ConfigException::class, $e->getPrevious());
            self::assertStringContainsString('must implement', $e->getMessage());
        }
    }

    public function testConfigModuleValidatesCustomFactoriesAndWorksWithoutEventDispatcher(): void
    {
        $storage = new InMemoryConfigStorage();
        $snapshots = new InMemorySnapshotStore();
        $sync = new InMemoryConfigStorage();

        $kernel = new Kernel([
            new ConfigModule(
                storage: static fn(): ConfigStorageInterface => $storage,
                snapshotStore: static fn(): SnapshotStoreInterface => $snapshots,
                syncStorage: static fn(): ConfigStorageInterface => $sync,
            ),
        ]);
        $kernel->boot();

        $manager = $kernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(ConfigManager::class, $manager);
        self::assertTrue($manager->hasSyncStorage());
        $manager->set('system.site', ['name' => 'No Dispatcher']);
        self::assertSame(['name' => 'No Dispatcher'], $storage->read('system.site'));
    }

    public function testPrefixScopedPermissionsEnforcedAndAuditedThroughOperationBus(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        /** @var ArrayObject<int, ConfigChangedEvent> $events */
        $events = new ArrayObject();

        $kernel = new Kernel([
            new ConfigModule(),
            $this->appModule($auditLogger, $events, []),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        $manager = $kernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(ConfigManager::class, $manager);

        $manager->set('system.site', ['name' => 'PhrameCMS']);
        $manager->set('entity.bundle.content.article', ['label' => 'Article']);

        // 1. Actor with exact config.admin.settings.write can set/delete admin.settings
        $exactWriter = $this->actor('agent:admin-settings-writer', ['config.admin.settings.write']);
        $setAdmin = $bus->execute(new OperationRequest(
            operation: 'config.set',
            input: ['name' => 'admin.settings', 'data' => ['theme' => 'dark']],
            context: new ExecutionContext($exactWriter, 'corr-scoped-1'),
        ));
        self::assertTrue($setAdmin->data['changed']);
        self::assertSame(['theme' => 'dark'], $manager->get('admin.settings'));

        // Denied on system.site -> throws AuthorizationException without touching ConfigManager and records failed AuditRecord
        $auditCountBefore = count($auditLogger->all());
        try {
            $bus->execute(new OperationRequest(
                operation: 'config.set',
                input: ['name' => 'system.site', 'data' => ['name' => 'Tampered']],
                context: new ExecutionContext($exactWriter, 'corr-scoped-deny-site'),
            ));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.write', 'config.system.site.write'], $e->requiredPermissions());
        }
        self::assertSame(['name' => 'PhrameCMS'], $manager->get('system.site'));

        $records = $auditLogger->all();
        self::assertCount($auditCountBefore + 1, $records);
        $deniedSetRecord = $records[$auditCountBefore];
        self::assertFalse($deniedSetRecord->success);
        self::assertSame('config.set', $deniedSetRecord->operation);
        self::assertSame('agent:admin-settings-writer', $deniedSetRecord->actorId);
        self::assertSame('corr-scoped-deny-site', $deniedSetRecord->correlationId);
        self::assertSame(AuthorizationException::class, $deniedSetRecord->metadata['exception'] ?? null);

        // Denied on entity.bundle.content.article delete -> leaves config intact and records failed AuditRecord
        $auditCountBeforeDelete = count($auditLogger->all());
        try {
            $bus->execute(new OperationRequest(
                operation: 'config.delete',
                input: ['name' => 'entity.bundle.content.article'],
                context: new ExecutionContext($exactWriter, 'corr-scoped-deny-del'),
            ));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.write', 'config.entity.bundle.content.article.write'], $e->requiredPermissions());
        }
        self::assertSame(['label' => 'Article'], $manager->get('entity.bundle.content.article'));
        $deniedDeleteRecord = $auditLogger->all()[$auditCountBeforeDelete];
        self::assertFalse($deniedDeleteRecord->success);
        self::assertSame('config.delete', $deniedDeleteRecord->operation);
        self::assertSame(AuthorizationException::class, $deniedDeleteRecord->metadata['exception'] ?? null);

        // Allowed to delete admin.settings
        $delAdmin = $bus->execute(new OperationRequest(
            operation: 'config.delete',
            input: ['name' => 'admin.settings'],
            context: new ExecutionContext($exactWriter, 'corr-scoped-del-ok'),
        ));
        self::assertTrue($delAdmin->data['deleted']);
        self::assertNull($manager->get('admin.settings'));

        // 2. Actor with config.admin.* wildcard can read & write admin.settings, denied on system.site
        $wildcardAdmin = $this->actor('agent:admin-namespace', ['config.admin.*']);
        $bus->execute(new OperationRequest(
            operation: 'config.set',
            input: ['name' => 'admin.settings', 'data' => ['theme' => 'light']],
            context: new ExecutionContext($wildcardAdmin, 'corr-wc-set'),
        ));
        $getAdmin = $bus->execute(new OperationRequest(
            operation: 'config.get',
            input: ['name' => 'admin.settings'],
            context: new ExecutionContext($wildcardAdmin, 'corr-wc-get'),
        ));
        self::assertSame(['theme' => 'light'], $getAdmin->data['data']);

        $auditCountBeforeGetDeny = count($auditLogger->all());
        try {
            $bus->execute(new OperationRequest(
                operation: 'config.get',
                input: ['name' => 'system.site'],
                context: new ExecutionContext($wildcardAdmin, 'corr-wc-deny-get'),
            ));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.read', 'config.system.site.read'], $e->requiredPermissions());
        }
        $deniedGetRecord = $auditLogger->all()[$auditCountBeforeGetDeny];
        self::assertFalse($deniedGetRecord->success);
        self::assertSame('config.get', $deniedGetRecord->operation);
        self::assertSame(AuthorizationException::class, $deniedGetRecord->metadata['exception'] ?? null);

        // 3. Legacy coarse actors (config.read / config.write) continue working across all config names
        $legacyActor = $this->actor('agent:legacy', ['config.read', 'config.write']);
        $legacyGet = $bus->execute(new OperationRequest(
            operation: 'config.get',
            input: ['name' => 'system.site'],
            context: new ExecutionContext($legacyActor, 'corr-legacy-get'),
        ));
        self::assertSame(['name' => 'PhrameCMS'], $legacyGet->data['data']);
    }

    public function testConfigNameWithNewlinesFailsJsonSchemaValidationAtOperationBus(): void
    {
        /** @var ArrayObject<int, ConfigChangedEvent> $events */
        $events = new ArrayObject();
        $kernel = new Kernel([
            new ConfigModule(),
            $this->appModule(new InMemoryAuditLogger(), $events, []),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        $actor = $this->actor('agent:writer', ['config.read', 'config.write']);

        foreach (["system.site\n", "\nsystem.site", "system.site\r\n"] as $invalidName) {
            $requests = [
                new OperationRequest(
                    operation: 'config.get',
                    input: ['name' => $invalidName],
                    context: new ExecutionContext($actor, 'corr-nl-get'),
                ),
                new OperationRequest(
                    operation: 'config.set',
                    input: ['name' => $invalidName, 'data' => ['name' => 'Test']],
                    context: new ExecutionContext($actor, 'corr-nl-set'),
                ),
                new OperationRequest(
                    operation: 'config.delete',
                    input: ['name' => $invalidName],
                    context: new ExecutionContext($actor, 'corr-nl-delete'),
                ),
            ];

            foreach ($requests as $request) {
                try {
                    $bus->execute($request);
                    self::fail(sprintf('Expected ValidationException for %s with %s.', $request->operation, json_encode($invalidName)));
                } catch (ValidationException $e) {
                    $result = $e->validationResult();
                    self::assertArrayHasKey('/name', $result->errorsByPath());
                    self::assertNotEmpty($result->errors);
                    self::assertSame('/name', $result->errors[0]->path);
                    self::assertSame('pattern', $result->errors[0]->keyword);
                }
            }
        }
    }

    public function testConfigRollbackToMatchingStateReturnsNullSnapshotIdAndZeroEvents(): void
    {
        /** @var ArrayObject<int, ConfigChangedEvent> $events */
        $events = new ArrayObject();
        $kernel = new Kernel([
            new ConfigModule(),
            $this->appModule(new InMemoryAuditLogger(), $events, []),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        $registry = $kernel->container()->get(OperationRegistry::class);
        $validator = $kernel->container()->get(SchemaValidatorInterface::class);
        $manager = $kernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(OperationRegistry::class, $registry);
        self::assertInstanceOf(SchemaValidatorInterface::class, $validator);
        self::assertInstanceOf(ConfigManager::class, $manager);

        $actor = $this->actor('agent:admin', ['config.read', 'config.write', 'config.import']);

        // Create initial state, capture pre-change snapshot, then change and restore so a snapshot matches active config.
        $manager->set('system.site', ['name' => 'Matching'], 'user:1');
        $v2 = $manager->set('system.site', ['name' => 'Changed'], 'user:1');
        $matchingSnapshotId = $v2->snapshotId;
        self::assertIsString($matchingSnapshotId);
        $manager->set('system.site', ['name' => 'Matching'], 'user:1');

        $snapshotsBefore = count($manager->snapshots());
        $eventsBefore = $events->count();

        $rollback = $bus->execute(new OperationRequest(
            operation: 'config.rollback',
            input: ['snapshot_id' => $matchingSnapshotId],
            context: new ExecutionContext($actor, 'corr-rollback-noop'),
        ));

        self::assertFalse($rollback->dryRun);
        self::assertFalse($rollback->data['changed']);
        self::assertNull($rollback->data['pre_rollback_snapshot_id']);
        self::assertSame($matchingSnapshotId, $rollback->data['snapshot_id']);
        self::assertCount($snapshotsBefore, $manager->snapshots());
        self::assertCount($eventsBefore, $events);
        self::assertTrue($validator->validate($rollback->data, $registry->get('config.rollback')->metadata()->outputSchema)->isValid());
    }

    public function testSchemaGuidedEmptyObjectRoundTripHasZeroDiffAndIdenticalHashes(): void
    {
        $connection = new InMemoryConnection();
        $auditLogger = new InMemoryAuditLogger();
        /** @var ArrayObject<int, ConfigChangedEvent> $events */
        $events = new ArrayObject();

        $fieldSchema = $this->schemaProvider('field.instance.', [
            '$defs' => [
                'ConstraintMap' => ['type' => 'object'],
            ],
            'type' => 'object',
            'required' => ['settings', 'constraints', 'permissions', 'items'],
            'properties' => [
                'settings' => ['type' => 'object'],
                'constraints' => ['$ref' => '#/$defs/ConstraintMap'],
                'permissions' => ['type' => 'array'],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'config' => ['type' => 'object'],
                        ],
                    ],
                ],
                'meta' => [
                    'type' => 'object',
                    'additionalProperties' => ['type' => 'object'],
                ],
            ],
            'additionalProperties' => false,
        ]);

        $kernel = new Kernel([
            new ConfigModule(
                storage: new DatabaseConfigStorage($connection),
                snapshotStore: new DatabaseSnapshotStore($connection),
                syncStorage: new FileConfigStorage($this->syncDir),
            ),
            $this->appModule($auditLogger, $events, [$fieldSchema]),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        $manager = $kernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(ConfigManager::class, $manager);

        $actor = $this->actor('agent:schema-tester', [
            'config.read',
            'config.write',
            'config.export',
            'config.import',
        ]);

        $setResult = $bus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'field.instance.node.article.body',
                'data' => [
                    'settings' => [],
                    'constraints' => [],
                    'permissions' => [],
                    'items' => [
                        ['z' => 1, 'a' => 2, 'config' => []],
                    ],
                    'meta' => [
                        'z_prop' => [],
                        'a_prop' => ['nested_z' => 1, 'nested_a' => 2],
                    ],
                ],
            ],
            context: new ExecutionContext($actor, 'corr-rt-set'),
        ));
        self::assertNotNull($setResult->afterHash);

        $getResult = $bus->execute(new OperationRequest(
            operation: 'config.get',
            input: ['name' => 'field.instance.node.article.body'],
            context: new ExecutionContext($actor, 'corr-rt-get'),
        ));
        self::assertSame($setResult->afterHash, $getResult->data['hash']);
        self::assertSame($setResult->afterHash, $getResult->afterHash);

        // 1. Export to configured sync directory
        $exportSync = $bus->execute(new OperationRequest(
            operation: 'config.export',
            input: [],
            context: new ExecutionContext($actor, 'corr-rt-export-sync'),
        ));

        $syncFile = $this->syncDir . '/field.instance.node.article.body.json';
        self::assertFileExists($syncFile);
        $syncRaw = file_get_contents($syncFile);
        self::assertIsString($syncRaw);
        self::assertStringContainsString('"settings": {}', $syncRaw);
        self::assertStringContainsString('"constraints": {}', $syncRaw);
        self::assertStringContainsString('"permissions": []', $syncRaw);
        self::assertStringContainsString('"config": {}', $syncRaw);
        self::assertStringContainsString('"z_prop": {}', $syncRaw);
        self::assertSame(hash_file('sha256', $syncFile), $setResult->afterHash);

        // Verify nested key sorting
        $decodedSync = json_decode($syncRaw, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decodedSync);
        self::assertIsArray($decodedSync->items);
        self::assertInstanceOf(stdClass::class, $decodedSync->items[0]);
        self::assertSame(['a', 'config', 'z'], array_keys(get_object_vars($decodedSync->items[0])));
        self::assertInstanceOf(stdClass::class, $decodedSync->meta);
        self::assertSame(['a_prop', 'z_prop'], array_keys(get_object_vars($decodedSync->meta)));
        self::assertInstanceOf(stdClass::class, $decodedSync->meta->a_prop);
        self::assertSame(['nested_a', 'nested_z'], array_keys(get_object_vars($decodedSync->meta->a_prop)));

        // 2. Immediate config.diff (configured sync storage) reports zero changes
        $diffSync = $bus->execute(new OperationRequest(
            operation: 'config.diff',
            input: [],
            context: new ExecutionContext($actor, 'corr-rt-diff-sync'),
        ));
        self::assertTrue($diffSync->data['empty']);
        self::assertSame(['created' => [], 'updated' => [], 'deleted' => []], $diffSync->diff);

        // 3. Immediate config.import --dry-run (configured sync storage) reports zero changes and identical hashes
        $importDrySync = $bus->execute(new OperationRequest(
            operation: 'config.import',
            input: [],
            context: new ExecutionContext($actor, 'corr-rt-import-dry-sync', dryRun: true),
        ));
        self::assertFalse($importDrySync->data['changed']);
        self::assertSame(['created' => [], 'updated' => [], 'deleted' => []], $importDrySync->diff);
        self::assertSame($exportSync->afterHash, $importDrySync->beforeHash);
        self::assertSame($exportSync->afterHash, $importDrySync->afterHash);

        // 4. Trusted direct PHP/CLI invocation via ConfigManager + explicit FileConfigStorage preserves identical round-trip
        $explicitDir = $this->syncDir . '-explicit';
        try {
            $explicitStorage = new FileConfigStorage($explicitDir);
            $exportDir = $manager->export(target: $explicitStorage);
            $explicitFile = $explicitDir . '/field.instance.node.article.body.json';
            self::assertFileExists($explicitFile);
            self::assertSame($syncRaw, file_get_contents($explicitFile));
            self::assertSame($exportSync->afterHash, $exportDir->afterHash);

            $diffDir = $manager->diffWithSync($explicitStorage);
            self::assertTrue($diffDir->isEmpty());

            $importDryDir = $manager->importFromStorage(
                source: $explicitStorage,
                actorId: $actor->id(),
                dryRun: true,
            );
            self::assertTrue($importDryDir->diff->isEmpty());
            self::assertSame($exportDir->afterHash, $importDryDir->beforeHash);
            self::assertSame($exportDir->afterHash, $importDryDir->afterHash);
        } finally {
            $this->removeDirectory($explicitDir);
        }
    }

    public function testOperationBusRejectsArbitraryDirectoryInputsWithoutFilesystemSideEffects(): void
    {
        /** @var ArrayObject<int, ConfigChangedEvent> $events */
        $events = new ArrayObject();
        $kernel = new Kernel([
            new ConfigModule(syncStorage: new FileConfigStorage($this->syncDir)),
            $this->appModule(new InMemoryAuditLogger(), $events, []),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        $manager = $kernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(ConfigManager::class, $manager);

        $actor = $this->actor('agent:untrusted', [
            'config.read',
            'config.write',
            'config.export',
            'config.import',
        ]);

        $manager->set('system.site', ['name' => 'Active']);

        $nonExistentRoot = sys_get_temp_dir() . '/phrame-config-blocked-new-' . bin2hex(random_bytes(8));
        $nonExistentDir = $nonExistentRoot . '/nested';
        $outsideDir = sys_get_temp_dir() . '/phrame-config-blocked-outside-' . bin2hex(random_bytes(8));
        $symlinkPath = $this->syncDir . '/escape-link';
        $sentinelFile = $outsideDir . '/external.secret.json';
        $sentinelContent = "{\"secret\":\"untouched\"}\n";

        self::assertTrue(mkdir($this->syncDir, 0o775, true));
        self::assertTrue(mkdir($outsideDir, 0o775, true));
        self::assertNotFalse(file_put_contents($sentinelFile, $sentinelContent));
        self::assertTrue(symlink($outsideDir, $symlinkPath));

        try {
            $blockedPaths = [
                '/etc',
                $nonExistentDir,
                $outsideDir,
                '../escape',
                $symlinkPath,
            ];

            $operations = [
                'config.diff' => static fn(string $dir): array => ['directory' => $dir],
                'config.export' => static fn(string $dir): array => ['directory' => $dir, 'delete_extra' => true],
                'config.import' => static fn(string $dir): array => ['directory' => $dir, 'delete_missing' => true],
            ];

            foreach ($blockedPaths as $index => $blockedPath) {
                foreach ($operations as $operation => $buildInput) {
                    try {
                        $bus->execute(new OperationRequest(
                            operation: $operation,
                            input: $buildInput($blockedPath),
                            context: new ExecutionContext($actor, sprintf('corr-dir-block-%s-%d', $operation, $index)),
                        ));
                        self::fail(sprintf('Expected ValidationException for %s with directory "%s".', $operation, $blockedPath));
                    } catch (ValidationException $e) {
                        $errors = $e->validationResult()->errors;
                        self::assertNotEmpty($errors);
                        $keywords = array_map(static fn($error): ?string => $error->keyword, $errors);
                        self::assertContains('additionalProperties', $keywords);
                    }
                }
            }

            // Verify zero filesystem side effects (no dirs created, no files read/written/deleted)
            self::assertDirectoryDoesNotExist($nonExistentRoot);
            self::assertDirectoryDoesNotExist($nonExistentDir);
            self::assertFileExists($sentinelFile);
            self::assertSame($sentinelContent, file_get_contents($sentinelFile));
            self::assertFileDoesNotExist($outsideDir . '/system.site.json');
            self::assertNull($manager->get('external.secret'));
            self::assertSame(['name' => 'Active'], $manager->get('system.site'));
        } finally {
            $this->removeDirectory($outsideDir);
            $this->removeDirectory($nonExistentRoot);
        }
    }

    /**
     * @param array<array-key, mixed>|null $diff
     */
    private function diffBucketCount(?array $diff, string $bucket): int
    {
        self::assertIsArray($diff);
        $items = $diff[$bucket] ?? null;
        self::assertIsArray($items);

        return count($items);
    }

    /**
     * @param ArrayObject<int, ConfigChangedEvent> $events
     * @param list<ConfigSchemaProviderInterface> $schemaProviders
     */
    private function appModule(
        InMemoryAuditLogger $auditLogger,
        ArrayObject $events,
        array $schemaProviders,
    ): ModuleInterface {
        return new class ($auditLogger, $events, $schemaProviders) implements ModuleInterface {
            /**
             * @param ArrayObject<int, ConfigChangedEvent> $events
             * @param list<ConfigSchemaProviderInterface> $schemaProviders
             */
            public function __construct(
                private readonly InMemoryAuditLogger $auditLogger,
                private readonly ArrayObject $events,
                private readonly array $schemaProviders,
            ) {}

            public function name(): string
            {
                return 'test.app';
            }

            public function dependencies(): array
            {
                return ['phrame.config'];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(AuditLoggerInterface::class, fn(): AuditLoggerInterface => $this->auditLogger);
                $builder->singleton(PolicyEnforcerInterface::class, static fn(): PolicyEnforcerInterface => new class implements PolicyEnforcerInterface {
                    public function assertAllowed(
                        ActorInterface $actor,
                        string $operation,
                        array $requiredPermissions,
                        array $context = [],
                    ): void {
                        foreach ($requiredPermissions as $permission) {
                            $matched = false;
                            foreach ($actor->scopes() as $scope) {
                                if ($scope === '*' || $scope === $permission) {
                                    $matched = true;
                                    break;
                                }

                                if (str_ends_with($scope, '.*')) {
                                    $prefix = substr($scope, 0, -2);
                                    if ($prefix !== '' && str_starts_with($permission, $prefix . '.')) {
                                        $matched = true;
                                        break;
                                    }
                                }
                            }

                            if (!$matched) {
                                throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
                            }
                        }
                    }
                });

                $listenerProvider = new ListenerProvider();
                $events = $this->events;
                $listenerProvider->addListener(
                    ConfigChangedEvent::class,
                    static function (ConfigChangedEvent $event) use ($events): void {
                        $events->append($event);
                    },
                );

                $builder->singleton(
                    EventDispatcherInterface::class,
                    static fn(): EventDispatcherInterface => new EventDispatcher($listenerProvider),
                );

                foreach ($this->schemaProviders as $index => $provider) {
                    $builder->singleton(
                        'test.schema.' . $index,
                        static fn(): ConfigSchemaProviderInterface => $provider,
                        [ConfigSchemaProviderInterface::SERVICE_TAG],
                    );
                }
            }

            public function boot(ContainerInterface $container): void {}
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

    /**
     * @param list<string> $scopes
     */
    private function actor(string $id, array $scopes): ActorInterface
    {
        return new readonly class ($id, $scopes) implements ActorInterface {
            /**
             * @param list<string> $scopes
             */
            public function __construct(
                private string $id,
                private array $scopes,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return ActorType::Agent;
            }

            public function scopes(): array
            {
                return $this->scopes;
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): string
            {
                return 'sess-test';
            }
        };
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = scandir($directory);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $item;
            if (!is_link($path) && is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}
