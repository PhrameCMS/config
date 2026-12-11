<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\ConfigDiffer;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Event\ConfigChangedEvent;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Config\Exception\InvalidConfigNameException;
use PhrameCms\Config\Exception\SnapshotNotFoundException;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Config\Storage\DatabaseSnapshotStore;
use PhrameCms\Config\Storage\FileConfigStorage;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Config\Tests\Storage\SpyDatabaseConnection;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use Psr\Clock\ClockInterface;
use RuntimeException;

final class ConfigManagerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-config-manager-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testSetDryRunDoesNotMutateStorageCreateSnapshotOrEmitEvent(): void
    {
        $storage = new InMemoryConfigStorage();
        $storage->write('system.site', ['name' => 'Initial']);
        $snapshots = new InMemorySnapshotStore();
        $events = [];
        $manager = $this->createManager($storage, $snapshots, [], $events);

        $result = $manager->set('system.site', ['name' => 'Updated'], 'agent:1', dryRun: true);

        self::assertTrue($result->dryRun);
        self::assertNull($result->snapshotId);
        self::assertCount(1, $result->diff->updated);
        self::assertSame(['name' => 'Updated'], $result->diff->updated[0]->after);
        self::assertSame(['name' => 'Initial'], $storage->read('system.site'));
        self::assertSame([], $snapshots->list());
        self::assertSame([], $events);
    }

    public function testSetCreatesSnapshotWritesCanonicalConfigAndDispatchesEvent(): void
    {
        $fixedNow = new DateTimeImmutable('2026-11-23T12:00:00+00:00');
        $storage = new InMemoryConfigStorage();
        $storage->write('system.site', ['name' => 'Initial']);
        $snapshots = new InMemorySnapshotStore($this->fixedClock($fixedNow));
        $events = [];
        $manager = $this->createManager($storage, $snapshots, [], $events, clock: $this->fixedClock($fixedNow));

        $result = $manager->set('system.site', ['b' => 2, 'a' => 1], 'user:7', reason: 'Update site');

        self::assertFalse($result->dryRun);
        self::assertNotNull($result->snapshotId);
        self::assertSame(['a' => 1, 'b' => 2], $storage->read('system.site'));

        $snapshot = $snapshots->get($result->snapshotId);
        self::assertNotNull($snapshot);
        self::assertSame(['system.site' => ['name' => 'Initial']], $snapshot->data);
        self::assertSame('user:7', $snapshot->actorId);
        self::assertSame('Update site', $snapshot->reason);

        self::assertCount(1, $events);
        self::assertSame('set', $events[0]->operation);
        self::assertSame('user:7', $events[0]->actorId);
        self::assertSame($result->snapshotId, $events[0]->snapshotId);
        self::assertSame($fixedNow, $events[0]->occurredAt);
    }

    public function testSetIdenticalConfigIsNoOpWithoutSnapshotOrEvent(): void
    {
        $storage = new InMemoryConfigStorage();
        $storage->write('system.site', ['a' => 1, 'b' => 2]);
        $snapshots = new InMemorySnapshotStore();
        $events = [];
        $manager = $this->createManager($storage, $snapshots, [], $events);

        $result = $manager->set('system.site', ['b' => 2, 'a' => 1], 'user:1');

        self::assertTrue($result->diff->isEmpty());
        self::assertNull($result->snapshotId);
        self::assertSame([], $snapshots->list());
        self::assertSame([], $events);
    }

    public function testSchemaValidationUsesMostSpecificPrefixAndRespectsSegmentBoundaries(): void
    {
        $storage = new InMemoryConfigStorage();
        $snapshots = new InMemorySnapshotStore();
        $events = [];

        $providers = [
            $this->schemaProvider('entity.', [
                'type' => 'object',
                'required' => ['base_only'],
                'properties' => ['base_only' => ['type' => 'string']],
                'additionalProperties' => false,
            ]),
            $this->schemaProvider('entity.bundle.', [
                'type' => 'object',
                'required' => ['label'],
                'properties' => ['label' => ['type' => 'string', 'minLength' => 1]],
                'additionalProperties' => false,
            ]),
            $this->schemaProvider('system.site', [
                'type' => 'object',
                'required' => ['name'],
                'properties' => ['name' => ['type' => 'string']],
                'additionalProperties' => false,
            ]),
        ];

        $manager = $this->createManager($storage, $snapshots, $providers, $events);

        // Most specific provider (entity.bundle.) wins over entity.
        $manager->set('entity.bundle.article', ['label' => 'Article']);
        self::assertSame(['label' => 'Article'], $storage->read('entity.bundle.article'));

        // system.sitemap must NOT match system.site schema provider
        $manager->set('system.sitemap', ['enabled' => true]);
        self::assertSame(['enabled' => true], $storage->read('system.sitemap'));

        // Invalid entity.bundle.page rejected BEFORE any snapshot or storage write
        $snapshotCountBefore = count($snapshots->list());
        try {
            $manager->set('entity.bundle.page', ['label' => '']);
            self::fail('Expected ConfigValidationException.');
        } catch (ConfigValidationException $e) {
            self::assertSame('entity.bundle.page', $e->configName());
            self::assertFalse($e->validationResult()->isValid());
        }

        self::assertNull($storage->read('entity.bundle.page'));
        self::assertCount($snapshotCountBefore, $snapshots->list());
    }

    public function testAtomicImportValidationFailureLeavesActiveConfigSnapshotsAndEventsUntouched(): void
    {
        $storage = new InMemoryConfigStorage();
        $storage->write('system.site', ['name' => 'Original Site']);
        $snapshots = new InMemorySnapshotStore();
        $events = [];

        $providers = [
            $this->schemaProvider('system.site', [
                'type' => 'object',
                'required' => ['name'],
                'properties' => ['name' => ['type' => 'string', 'minLength' => 1]],
                'additionalProperties' => false,
            ]),
            $this->schemaProvider('entity.type.', [
                'type' => 'object',
                'required' => ['label'],
                'properties' => ['label' => ['type' => 'string', 'minLength' => 2]],
                'additionalProperties' => false,
            ]),
        ];

        $manager = $this->createManager($storage, $snapshots, $providers, $events);

        try {
            $manager->import([
                'system.site' => ['name' => 'New Site'],
                'entity.type.node' => ['label' => 'X'], // invalid: minLength 2
            ], 'agent:1');
            self::fail('Expected ConfigValidationException.');
        } catch (ConfigValidationException $e) {
            self::assertSame('entity.type.node', $e->configName());
        }

        self::assertSame(['system.site' => ['name' => 'Original Site']], $storage->readAll());
        self::assertSame([], $snapshots->list());
        self::assertSame([], $events);
    }

    public function testAtomicImportRollsBackStorageChangesIfWriteThrowsMidway(): void
    {
        $inner = new InMemoryConfigStorage();
        $inner->write('system.site', ['name' => 'Original']);
        $inner->write('legacy.item', ['keep' => true]);

        $failingStorage = new class ($inner) implements ConfigStorageInterface {
            private int $writes = 0;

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
                ++$this->writes;
                if ($this->writes === 2) {
                    throw new RuntimeException('Disk full.');
                }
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
        };

        $snapshots = new InMemorySnapshotStore();
        $events = [];
        $manager = $this->createManager($failingStorage, $snapshots, [], $events);

        try {
            $manager->import([
                'a.new' => ['created' => true],
                'system.site' => ['name' => 'Updated'],
            ], 'agent:1', deleteMissing: true);
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Disk full.', $e->getMessage());
        }

        self::assertSame([
            'legacy.item' => ['keep' => true],
            'system.site' => ['name' => 'Original'],
        ], $inner->readAll());
        self::assertSame([], $events);
    }

    public function testRollbackRestoresExactStateIsReversibleAndEmitsEvent(): void
    {
        $storage = new InMemoryConfigStorage();
        $storage->write('system.site', ['name' => 'V1']);
        $storage->write('legacy.flag', ['enabled' => true]);
        $snapshots = new InMemorySnapshotStore();
        $events = [];
        $manager = $this->createManager($storage, $snapshots, [], $events);

        $setResult = $manager->set('system.site', ['name' => 'V2'], 'user:1');
        $v1SnapshotId = $setResult->snapshotId;
        self::assertNotNull($v1SnapshotId);

        $manager->delete('legacy.flag', 'user:1');
        $manager->set('extra.added', ['k' => 'v'], 'user:1');

        // Dry-run rollback returns exact diff and does not alter state or snapshots
        $snapshotCountBefore = count($snapshots->list());
        $dryRollback = $manager->rollback($v1SnapshotId, 'user:2', dryRun: true);
        self::assertTrue($dryRollback->dryRun);
        self::assertNull($dryRollback->snapshotId);
        self::assertCount(1, $dryRollback->diff->created); // legacy.flag
        self::assertCount(1, $dryRollback->diff->updated); // system.site
        self::assertCount(1, $dryRollback->diff->deleted); // extra.added
        self::assertCount($snapshotCountBefore, $snapshots->list());
        self::assertSame(['name' => 'V2'], $storage->read('system.site'));

        // Live rollback restores V1 and records a pre-rollback snapshot
        $liveRollback = $manager->rollback($v1SnapshotId, 'user:2');
        self::assertFalse($liveRollback->dryRun);
        self::assertNotNull($liveRollback->snapshotId);
        self::assertSame([
            'legacy.flag' => ['enabled' => true],
            'system.site' => ['name' => 'V1'],
        ], $storage->readAll());

        $lastEvent = end($events);
        self::assertInstanceOf(ConfigChangedEvent::class, $lastEvent);
        self::assertSame('rollback', $lastEvent->operation);
        self::assertSame($liveRollback->snapshotId, $lastEvent->snapshotId);

        // Rolling back to the pre-rollback snapshot reverses the rollback cleanly
        $reverseRollback = $manager->rollback($liveRollback->snapshotId, 'user:2');
        self::assertFalse($reverseRollback->dryRun);
        self::assertSame([
            'extra.added' => ['k' => 'v'],
            'system.site' => ['name' => 'V2'],
        ], $storage->readAll());
    }

    public function testLiveRollbackToMatchingStateIsNoOpWithoutSnapshotOrEvent(): void
    {
        $storage = new InMemoryConfigStorage();
        $storage->write('system.site', ['name' => 'Matching']);
        $snapshots = new InMemorySnapshotStore();
        $events = [];
        $manager = $this->createManager($storage, $snapshots, [], $events);

        $matchingSnapshot = $snapshots->create($storage->readAll(), 'user:1', 'Matching state');
        $snapshotsBefore = count($snapshots->list());
        $eventsBefore = count($events);

        $result = $manager->rollback($matchingSnapshot->id, 'user:2');

        self::assertFalse($result->dryRun);
        self::assertTrue($result->diff->isEmpty());
        self::assertNull($result->snapshotId);
        self::assertNotNull($result->beforeHash);
        self::assertSame($result->beforeHash, $result->afterHash);
        self::assertCount($snapshotsBefore, $snapshots->list());
        self::assertCount($eventsBefore, $events);

        $dryResult = $manager->rollback($matchingSnapshot->id, 'user:2', dryRun: true);
        self::assertTrue($dryResult->dryRun);
        self::assertTrue($dryResult->diff->isEmpty());
        self::assertNull($dryResult->snapshotId);
        self::assertCount($snapshotsBefore, $snapshots->list());
        self::assertCount($eventsBefore, $events);
    }

    public function testExportAndImportWithSyncDirectory(): void
    {
        $storage = new InMemoryConfigStorage();
        $storage->write('system.site', ['name' => 'Site']);
        $storage->write('entity.type.node', ['label' => 'Node']);
        $syncStorage = new FileConfigStorage($this->tempDir);
        $syncStorage->write('stale.config', ['old' => true]);

        $snapshots = new InMemorySnapshotStore();
        $events = [];
        $manager = $this->createManager($storage, $snapshots, [], $events, syncStorage: $syncStorage);

        $dryExport = $manager->export(dryRun: true);
        self::assertTrue($dryExport->dryRun);
        self::assertCount(2, $dryExport->diff->created);
        self::assertCount(1, $dryExport->diff->deleted);
        self::assertTrue($syncStorage->exists('stale.config'));

        $liveExport = $manager->export();
        self::assertFalse($liveExport->dryRun);
        self::assertFalse($syncStorage->exists('stale.config'));
        self::assertSame(['entity.type.node', 'system.site'], $syncStorage->listAll());

        // Mutate sync directory and diff + import from sync
        $syncStorage->write('system.site', ['name' => 'From Git']);
        $syncStorage->delete('entity.type.node');

        $diff = $manager->diffWithSync();
        self::assertCount(1, $diff->updated);
        self::assertCount(1, $diff->deleted);

        $importResult = $manager->importFromStorage(actorId: 'ci:bot');
        self::assertNotNull($importResult->snapshotId);
        self::assertSame(['system.site' => ['name' => 'From Git']], $storage->readAll());
    }

    public function testInvalidInputsAndMissingEntitiesThrowTypedExceptions(): void
    {
        $storage = new InMemoryConfigStorage();
        $snapshots = new InMemorySnapshotStore();
        $events = [];
        $manager = $this->createManager($storage, $snapshots, [], $events);

        try {
            $manager->get('../escape');
            self::fail('Expected InvalidConfigNameException.');
        } catch (InvalidConfigNameException $e) {
            self::assertSame('../escape', $e->configName());
        }

        try {
            $manager->rollback('snap_missing');
            self::fail('Expected SnapshotNotFoundException.');
        } catch (SnapshotNotFoundException $e) {
            self::assertSame('snap_missing', $e->snapshotId());
        }

        try {
            $manager->diffWithSync();
            self::fail('Expected ConfigException.');
        } catch (ConfigException $e) {
            self::assertStringContainsString('No sync storage', $e->getMessage());
        }

        try {
            $manager->import(['other.key' => ['a' => 1]], prefix: 'system.');
            self::fail('Expected ConfigException.');
        } catch (ConfigException $e) {
            self::assertStringContainsString('does not match import prefix', $e->getMessage());
        }

        try {
            $manager->diffWithSnapshot('snap_missing');
            self::fail('Expected SnapshotNotFoundException.');
        } catch (SnapshotNotFoundException $e) {
            self::assertSame('snap_missing', $e->snapshotId());
        }

        try {
            $manager->importFromStorage();
            self::fail('Expected ConfigException.');
        } catch (ConfigException $e) {
            self::assertStringContainsString('No sync storage', $e->getMessage());
        }
    }

    public function testPrefixScopedDiffImportExportDeleteAndSnapshotLookup(): void
    {
        $storage = new InMemoryConfigStorage();
        $storage->write('system.site', ['name' => 'Site']);
        $storage->write('entity.type.node', ['label' => 'Node']);
        $snapshots = new InMemorySnapshotStore();
        $events = [];

        // Two tied providers for entity.type. both validate
        $providers = [
            $this->schemaProvider('entity.type.', [
                'type' => 'object',
                'required' => ['label'],
                'properties' => ['label' => ['type' => 'string']],
            ]),
            $this->schemaProvider('entity.type.', [
                'type' => 'object',
                'properties' => ['label' => ['type' => 'string', 'minLength' => 2]],
            ]),
        ];

        $sync = new InMemoryConfigStorage();
        $sync->write('extra.sync', ['keep' => true]);

        $manager = $this->createManager($storage, $snapshots, $providers, $events, syncStorage: $sync);
        self::assertTrue($manager->hasSyncStorage());

        // Scoped diff ignores keys outside prefix
        $diff = $manager->diff([
            'system.site' => ['name' => 'Ignored'],
            'entity.type.node' => ['label' => 'Content'],
            'entity.type.media' => ['label' => 'Media'],
        ], prefix: 'entity.type.');
        self::assertCount(1, $diff->created);
        self::assertCount(1, $diff->updated);
        self::assertSame([], $diff->deleted);

        // Scoped import with deleteMissing preserves system.site
        $importResult = $manager->import(
            configs: ['entity.type.media' => ['label' => 'Media']],
            actorId: 'user:1',
            deleteMissing: true,
            prefix: 'entity.type.',
        );
        self::assertNotNull($importResult->snapshotId);
        self::assertSame(['name' => 'Site'], $storage->read('system.site'));
        self::assertNull($storage->read('entity.type.node'));
        self::assertSame(['label' => 'Media'], $storage->read('entity.type.media'));

        // getSnapshot and diffWithSnapshot (both default prefix '' and scoped prefix)
        $snapshot = $manager->getSnapshot($importResult->snapshotId);
        self::assertNotNull($snapshot);
        $fullSnapDiff = $manager->diffWithSnapshot($importResult->snapshotId);
        self::assertCount(1, $fullSnapDiff->created);
        self::assertCount(1, $fullSnapDiff->deleted);
        $snapDiff = $manager->diffWithSnapshot($importResult->snapshotId, prefix: 'entity.type.');
        self::assertCount(1, $snapDiff->created);
        self::assertCount(1, $snapDiff->deleted);

        // Non-destructive import (default deleteMissing: false) preserves existing keys and fires event
        $eventsBeforeMergeImport = count($events);
        $mergeImport = $manager->import(['extra.added' => ['ok' => true]], actorId: 'user:merge');
        self::assertFalse($mergeImport->dryRun);
        self::assertNotNull($mergeImport->snapshotId);
        self::assertSame(['name' => 'Site'], $storage->read('system.site'));
        self::assertSame(['ok' => true], $storage->read('extra.added'));
        self::assertCount($eventsBeforeMergeImport + 1, $events);
        self::assertSame('import', $events[$eventsBeforeMergeImport]->operation);
        self::assertSame('Before config.import', $snapshots->get($mergeImport->snapshotId)?->reason);

        // Delete dry-run and delete non-existent
        $dryDelete = $manager->delete('system.site', 'user:1', dryRun: true);
        self::assertTrue($dryDelete->dryRun);
        self::assertCount(1, $dryDelete->diff->deleted);
        self::assertNotNull($storage->read('system.site'));

        $noopDelete = $manager->delete('does.not.exist', 'user:1');
        self::assertTrue($noopDelete->diff->isEmpty());
        self::assertNull($noopDelete->snapshotId);

        // Export with deleteExtra: false keeps extra.sync
        $exportResult = $manager->export(deleteExtra: false);
        self::assertTrue($sync->exists('extra.sync'));
        self::assertTrue($sync->exists('system.site'));
        self::assertSame([], $exportResult->diff->deleted);

        // Explicit target/source overrides configured syncStorage
        $overrideSync = new InMemoryConfigStorage();
        $overrideSync->write('override.only', ['ok' => true]);
        $overrideDiff = $manager->diffWithSync($overrideSync);
        self::assertCount(1, $overrideDiff->created);
        self::assertSame('override.only', $overrideDiff->created[0]->name);

        $overrideExport = $manager->export($overrideSync);
        self::assertFalse($overrideExport->dryRun);
        self::assertFalse($overrideSync->exists('override.only'));
        self::assertTrue($overrideSync->exists('system.site'));

        $overrideSync->write('system.site', ['name' => 'From Override']);
        $overrideImport = $manager->importFromStorage($overrideSync, actorId: 'user:override');
        self::assertFalse($overrideImport->dryRun);
        self::assertNotNull($overrideImport->snapshotId);
        self::assertSame(['name' => 'From Override'], $storage->read('system.site'));
        self::assertSame('Before config.import', $snapshots->get($overrideImport->snapshotId)?->reason);

        // Live delete emits ConfigChangedEvent and sets default reason
        $eventsBeforeDelete = count($events);
        $liveDelete = $manager->delete('system.site', 'user:del');
        self::assertFalse($liveDelete->dryRun);
        self::assertNotNull($liveDelete->snapshotId);
        self::assertNull($storage->read('system.site'));
        self::assertCount($eventsBeforeDelete + 1, $events);
        self::assertSame('delete', $events[$eventsBeforeDelete]->operation);
        self::assertSame('Before config.delete "system.site"', $snapshots->get($liveDelete->snapshotId)?->reason);

        // Invalid names throw InvalidConfigNameException across validate, diff, delete, hash
        foreach ([
            fn() => $manager->validate('../bad', []),
            fn() => $manager->diff(['../bad' => []]),
            fn() => $manager->delete('../bad'),
            fn() => $manager->hash('../bad', []),
        ] as $call) {
            try {
                $call();
                self::fail('Expected InvalidConfigNameException.');
            } catch (InvalidConfigNameException $e) {
                self::assertSame('../bad', $e->configName());
            }
        }
    }

    public function testSchemaMatchingHandlesCatchAllDotBoundaryAndAtomicCompensationOnDeleteFailure(): void
    {
        $storage = new InMemoryConfigStorage();
        $storage->write('a.update', ['v' => 1]);
        $storage->write('z.delete', ['v' => 1]);

        $snapshots = new InMemorySnapshotStore();
        $events = [];

        $providers = [
            $this->schemaProvider('', [
                'type' => 'object',
                'required' => ['v'],
            ]),
            $this->schemaProvider('system.site', [
                'type' => 'object',
                'required' => ['name'],
            ]),
        ];

        $manager = $this->createManager($storage, $snapshots, $providers, $events);

        // system.site.extra matches system.site via dot boundary
        try {
            $manager->validate('system.site.extra', ['v' => 1]);
            self::fail('Expected ConfigValidationException.');
        } catch (ConfigValidationException $e) {
            self::assertSame('system.site.extra', $e->configName());
        }

        // Catch-all provider '' validates unrelated names
        $manager->validate('other.item', ['v' => 2]);

        // Compensating rollback restores created, updated, AND deleted items when delete throws
        $failingOnDelete = new class ($storage) implements ConfigStorageInterface {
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
                if ($name === 'z.delete') {
                    throw new RuntimeException('Delete failed.');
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

        $failingManager = $this->createManager($failingOnDelete, $snapshots, [], $events);
        try {
            $failingManager->import([
                'a.create' => ['v' => 1],
                'a.update' => ['v' => 2],
            ], deleteMissing: true);
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Delete failed.', $e->getMessage());
        }

        self::assertSame([
            'a.update' => ['v' => 1],
            'z.delete' => ['v' => 1],
        ], $storage->readAll());
    }

    public function testExportAndHashPreserveSchemaEmptyObjectsEvenWhenSyncStorageHasNoProviders(): void
    {
        $storage = new InMemoryConfigStorage();
        $syncStorage = new FileConfigStorage($this->tempDir);
        $snapshots = new InMemorySnapshotStore();
        $events = [];

        $providers = [
            $this->schemaProvider('field.instance.', [
                'type' => 'object',
                'properties' => [
                    'constraints' => ['type' => 'object'],
                    'permissions' => ['type' => 'array'],
                ],
            ]),
            $this->schemaProvider('field.instance.', [
                'type' => 'object',
                'properties' => [
                    'settings' => ['type' => 'object'],
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'meta' => ['type' => 'object'],
                            ],
                        ],
                    ],
                ],
            ]),
        ];

        $manager = $this->createManager($storage, $snapshots, $providers, $events, syncStorage: $syncStorage);

        $setResult = $manager->set('field.instance.node.article.body', [
            'z' => ['b' => 2, 'a' => 1],
            'constraints' => [],
            'settings' => [],
            'permissions' => [],
            'items' => [['meta' => []]],
        ]);
        $manager->set('unmatched.config', ['nested' => []]);

        $exportResult = $manager->export();
        self::assertCount(2, $exportResult->diff->created);

        $fieldFile = $this->tempDir . DIRECTORY_SEPARATOR . 'field.instance.node.article.body.json';
        $unmatchedFile = $this->tempDir . DIRECTORY_SEPARATOR . 'unmatched.config.json';

        $fieldJson = file_get_contents($fieldFile);
        self::assertIsString($fieldJson);
        self::assertStringContainsString('"constraints": {}', $fieldJson);
        self::assertStringContainsString('"settings": {}', $fieldJson);
        self::assertStringContainsString('"permissions": []', $fieldJson);
        self::assertStringContainsString('"meta": {}', $fieldJson);

        // Hash parity between ConfigManager::set(), ConfigManager::hash(), and exported file
        self::assertSame(hash_file('sha256', $fieldFile), $setResult->afterHash);
        self::assertSame(
            $setResult->afterHash,
            $manager->hash('field.instance.node.article.body', $manager->get('field.instance.node.article.body') ?? []),
        );

        $unmatchedJson = file_get_contents($unmatchedFile);
        self::assertIsString($unmatchedJson);
        self::assertStringContainsString('"nested": []', $unmatchedJson);

        // Diff against sync is immediately empty
        self::assertTrue($manager->diffWithSync()->isEmpty());
        self::assertSame(
            Canonicalizer::hash($storage->readAll()),
            $exportResult->afterHash,
        );
    }

    public function testSetAndExportPreserveNumericKeyedObjectMaps(): void
    {
        $storage = new InMemoryConfigStorage();
        $syncStorage = new FileConfigStorage($this->tempDir);
        $snapshots = new InMemorySnapshotStore();
        $events = [];

        $providers = [
            $this->schemaProvider('numeric.', [
                'type' => 'object',
                'properties' => [
                    'numericMap' => ['type' => 'object'],
                    'nestedNumericObjMap' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'object'],
                    ],
                ],
            ]),
        ];

        $manager = $this->createManager($storage, $snapshots, $providers, $events, syncStorage: $syncStorage);

        $setResult = $manager->set('numeric.item', [
            'numericMap' => [1 => 'b', 0 => 'a'],
            'nestedNumericObjMap' => [1 => [], 0 => []],
        ]);
        $manager->export();

        $exportedFile = $this->tempDir . DIRECTORY_SEPARATOR . 'numeric.item.json';
        $exportedJson = file_get_contents($exportedFile);
        self::assertIsString($exportedJson);
        self::assertStringContainsString("\"numericMap\": {\n        \"0\": \"a\",\n        \"1\": \"b\"\n    }", $exportedJson);
        self::assertStringContainsString("\"nestedNumericObjMap\": {\n        \"0\": {},\n        \"1\": {}\n    }", $exportedJson);
        self::assertSame(hash_file('sha256', $exportedFile), $setResult->afterHash);
    }

    public function testDatabaseImportCommitsOrRollsBackAllWritesAndDeletesInSingleTransaction(): void
    {
        $connection = new SpyDatabaseConnection();
        $storage = new DatabaseConfigStorage($connection);
        $snapshots = new DatabaseSnapshotStore($connection);
        $storage->ensureSchema();
        $snapshots->ensureSchema();

        $storage->write('system.site', ['name' => 'Original']);
        $storage->write('legacy.one', ['order' => 1]);
        $storage->write('legacy.two', ['order' => 2]);

        $events = [];
        $manager = $this->createManager($storage, $snapshots, [], $events);

        // 1. Mid-batch failure on second delete rolls back prior create, update, and first delete in a single transaction
        $connection->resetCounters();
        $deletes = 0;
        $connection->beforeMutation = static function (string $operation, string $table) use (&$deletes): void {
            if ($table === DatabaseConfigStorage::DEFAULT_TABLE && $operation === 'delete') {
                ++$deletes;
                if ($deletes === 2) {
                    throw new RuntimeException('Simulated mid-batch DB failure.');
                }
            }
        };

        try {
            $manager->import([
                'a.created' => ['new' => true],
                'system.site' => ['name' => 'Updated'],
            ], 'agent:1', deleteMissing: true);
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Simulated mid-batch DB failure.', $e->getMessage());
        }

        $connection->beforeMutation = null;

        self::assertSame(1, $connection->outerTransactionsStarted);
        self::assertSame(0, $connection->outerTransactionsCommitted);
        self::assertSame(1, $connection->outerTransactionsRolledBack);
        self::assertSame(0, $connection->configMutationsOutsideTransaction);
        self::assertSame([
            'legacy.one' => ['order' => 1],
            'legacy.two' => ['order' => 2],
            'system.site' => ['name' => 'Original'],
        ], $storage->readAll());
        self::assertSame([], $events);

        // 2. Successful multi-config import commits all creates, updates, and deletes in one outer transaction
        $connection->resetCounters();
        $result = $manager->import([
            'a.created' => ['new' => true],
            'system.site' => ['name' => 'Updated'],
        ], 'agent:1', deleteMissing: true);

        self::assertFalse($result->dryRun);
        self::assertSame(1, $connection->outerTransactionsStarted);
        self::assertSame(1, $connection->outerTransactionsCommitted);
        self::assertSame(0, $connection->outerTransactionsRolledBack);
        self::assertSame(0, $connection->configMutationsOutsideTransaction);
        self::assertSame([
            'a.created' => ['new' => true],
            'system.site' => ['name' => 'Updated'],
        ], $storage->readAll());
        self::assertCount(1, $events);
    }

    public function testDatabaseRollbackRollsBackAllPriorWritesAndDeletesInSingleTransactionOnMidBatchFailure(): void
    {
        $connection = new SpyDatabaseConnection();
        $storage = new DatabaseConfigStorage($connection);
        $snapshots = new DatabaseSnapshotStore($connection);
        $storage->ensureSchema();
        $snapshots->ensureSchema();

        $events = [];
        $manager = $this->createManager($storage, $snapshots, [], $events);

        // Build target state to snapshot: a.restored + system.site (v1)
        $storage->write('a.restored', ['v' => 1]);
        $storage->write('system.site', ['name' => 'V1']);

        // Capture snapshot of V1 state via import changing to V2 (deletes a.restored, updates system.site, creates extra.temp)
        $importResult = $manager->import([
            'extra.temp' => ['temp' => true],
            'system.site' => ['name' => 'V2'],
        ], 'agent:1', deleteMissing: true);
        self::assertIsString($importResult->snapshotId);
        $targetSnapshotId = $importResult->snapshotId;

        $eventsCountBefore = count($events);
        $connection->resetCounters();

        // Inject failure on the delete step during rollback (after a.restored insert and system.site update ran)
        $connection->beforeMutation = static function (string $operation, string $table): void {
            if ($table === DatabaseConfigStorage::DEFAULT_TABLE && $operation === 'delete') {
                throw new RuntimeException('Simulated rollback delete failure.');
            }
        };

        try {
            $manager->rollback($targetSnapshotId, 'agent:1');
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Simulated rollback delete failure.', $e->getMessage());
        }

        $connection->beforeMutation = null;

        self::assertSame(1, $connection->outerTransactionsStarted);
        self::assertSame(0, $connection->outerTransactionsCommitted);
        self::assertSame(1, $connection->outerTransactionsRolledBack);
        self::assertSame(0, $connection->configMutationsOutsideTransaction);
        self::assertSame([
            'extra.temp' => ['temp' => true],
            'system.site' => ['name' => 'V2'],
        ], $storage->readAll());
        self::assertCount($eventsCountBefore, $events);

        // Subsequent rollback without failure restores V1 cleanly in a single outer transaction
        $connection->resetCounters();
        $rollbackResult = $manager->rollback($targetSnapshotId, 'agent:1');
        self::assertFalse($rollbackResult->dryRun);
        self::assertSame(1, $connection->outerTransactionsStarted);
        self::assertSame(1, $connection->outerTransactionsCommitted);
        self::assertSame(0, $connection->outerTransactionsRolledBack);
        self::assertSame(0, $connection->configMutationsOutsideTransaction);
        self::assertSame([
            'a.restored' => ['v' => 1],
            'system.site' => ['name' => 'V1'],
        ], $storage->readAll());
        self::assertCount($eventsCountBefore + 1, $events);
    }

    /**
     * @param list<ConfigSchemaProviderInterface> $providers
     * @param list<ConfigChangedEvent> $events
     * @param-out list<ConfigChangedEvent> $events
     */
    private function createManager(
        ConfigStorageInterface $storage,
        SnapshotStoreInterface $snapshots,
        array $providers,
        array &$events,
        ?ClockInterface $clock = null,
        ?ConfigStorageInterface $syncStorage = null,
    ): ConfigManager {
        $listenerProvider = new ListenerProvider();
        $listenerProvider->addListener(
            ConfigChangedEvent::class,
            static function (ConfigChangedEvent $event) use (&$events): void {
                $events[] = $event;
            },
        );

        return new ConfigManager(
            storage: $storage,
            snapshotStore: $snapshots,
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: $providers,
            differ: new ConfigDiffer(),
            eventDispatcher: new EventDispatcher($listenerProvider),
            clock: $clock ?? $this->fixedClock(new DateTimeImmutable('2026-11-23T00:00:00+00:00', new DateTimeZone('UTC'))),
            syncStorage: $syncStorage,
        );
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

    private function fixedClock(DateTimeImmutable $now): ClockInterface
    {
        return new readonly class ($now) implements ClockInterface {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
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
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}
