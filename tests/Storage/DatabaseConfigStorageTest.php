<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests\Storage;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\Contract\TransactionalConfigStorageInterface;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Database\Driver\InMemoryConnection;
use RuntimeException;

final class DatabaseConfigStorageTest extends TestCase
{
    public function testCreatesPhrameConfigTableViaSchemaBuilder(): void
    {
        $connection = new InMemoryConnection();
        $storage = new DatabaseConfigStorage($connection);

        self::assertFalse($connection->schema()->hasTable(DatabaseConfigStorage::DEFAULT_TABLE));

        $storage->ensureSchema();
        self::assertTrue($connection->schema()->hasTable(DatabaseConfigStorage::DEFAULT_TABLE));
        self::assertTrue($connection->schema()->hasColumn(DatabaseConfigStorage::DEFAULT_TABLE, 'name'));
        self::assertTrue($connection->schema()->hasColumn(DatabaseConfigStorage::DEFAULT_TABLE, 'data'));
        self::assertTrue($connection->schema()->hasColumn(DatabaseConfigStorage::DEFAULT_TABLE, 'hash'));
        self::assertTrue($connection->schema()->hasColumn(DatabaseConfigStorage::DEFAULT_TABLE, 'updated_at'));

        // Subsequent calls remain idempotent.
        $storage->ensureSchema();
        $storage->write('system.site', ['name' => 'PhrameCMS']);
        self::assertSame(['name' => 'PhrameCMS'], $storage->read('system.site'));
    }

    public function testWorksInsideExistingTransactionAndSupportsCustomTableName(): void
    {
        $connection = new InMemoryConnection();
        $storage = new DatabaseConfigStorage($connection, 'custom_config');
        $storage->ensureSchema();

        $connection->transactional(static function () use ($storage): void {
            $storage->write('system.site', ['name' => 'Initial']);
            $storage->write('system.site', ['name' => 'Updated']);
        });

        self::assertSame(['name' => 'Updated'], $storage->read('system.site'));
    }

    public function testWriteWithSchemasStoresSchemaGuidedJsonAndMatchingHash(): void
    {
        $connection = new InMemoryConnection();
        $storage = new DatabaseConfigStorage($connection);

        $schema = [
            'type' => 'object',
            'properties' => [
                'settings' => ['type' => 'object'],
                'permissions' => ['type' => 'array'],
            ],
        ];
        $data = [
            'settings' => [],
            'permissions' => [],
        ];

        $storage->writeWithSchemas('field.storage.node.body', $data, [$schema]);

        $row = $connection->query()
            ->table(DatabaseConfigStorage::DEFAULT_TABLE)
            ->select('data', 'hash')
            ->where('name', '=', 'field.storage.node.body')
            ->first();

        self::assertIsArray($row);
        self::assertSame(Canonicalizer::encode($data, $schema), $row['data']);
        self::assertSame(Canonicalizer::hash($data, $schema), $row['hash']);
        self::assertSame(['permissions' => [], 'settings' => []], $storage->read('field.storage.node.body'));
    }

    public function testTransactionalCommitsRollsBackAndReusesExistingOuterTransaction(): void
    {
        $connection = new SpyDatabaseConnection();
        $storage = new DatabaseConfigStorage($connection);
        self::assertInstanceOf(TransactionalConfigStorageInterface::class, $storage);

        // Calling transactional() on a fresh connection ensures schema before starting the transaction
        $schemaReady = $storage->transactional(static fn(): bool => $connection->schema()->hasTable(DatabaseConfigStorage::DEFAULT_TABLE));
        self::assertTrue($schemaReady);
        self::assertSame(1, $connection->outerTransactionsStarted);

        $storage->write('system.site', ['name' => 'Initial']);
        $connection->resetCounters();

        // Successful transactional batch returns callback result and commits in one outer transaction
        $result = $storage->transactional(static function () use ($storage): string {
            $storage->write('system.site', ['name' => 'Updated']);
            $storage->write('a.new', ['enabled' => true]);

            return 'committed';
        });

        self::assertSame('committed', $result);
        self::assertSame(1, $connection->outerTransactionsStarted);
        self::assertSame(1, $connection->outerTransactionsCommitted);
        self::assertSame(0, $connection->outerTransactionsRolledBack);
        self::assertSame(['name' => 'Updated'], $storage->read('system.site'));
        self::assertSame(['enabled' => true], $storage->read('a.new'));

        // Failed transactional batch rolls back all prior writes and deletes
        $connection->resetCounters();
        $exceptionMessage = null;
        try {
            $storage->transactional(static function () use ($storage): void {
                $storage->write('system.site', ['name' => 'RolledBack']);
                $storage->delete('a.new');
                throw new RuntimeException('Abort batch');
            });
        } catch (RuntimeException $e) {
            $exceptionMessage = $e->getMessage();
        }
        self::assertSame('Abort batch', $exceptionMessage);

        self::assertSame(1, $connection->outerTransactionsStarted);
        self::assertSame(0, $connection->outerTransactionsCommitted);
        self::assertSame(1, $connection->outerTransactionsRolledBack);
        self::assertSame(['name' => 'Updated'], $storage->read('system.site'));
        self::assertSame(['enabled' => true], $storage->read('a.new'));

        // When already inside a connection transaction, transactional() delegates without starting a second outer transaction
        $connection->resetCounters();
        $nestedResult = $connection->transactional(static fn(): string => $storage->transactional(static function () use ($storage): string {
            $storage->write('system.site', ['name' => 'InsideOuter']);

            return 'reused';
        }));

        self::assertSame('reused', $nestedResult);
        self::assertSame(1, $connection->outerTransactionsStarted);
        self::assertSame(1, $connection->outerTransactionsCommitted);
        self::assertSame(1, $connection->totalBeginCalls);
        self::assertSame(['name' => 'InsideOuter'], $storage->read('system.site'));
    }

    public function testWriteWithSchemasRecoversFromConcurrentInsertUniqueConstraintViolation(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'settings' => ['type' => 'object'],
                'name' => ['type' => 'string'],
            ],
        ];

        $connection = new SpyDatabaseConnection();
        $storage = new DatabaseConfigStorage($connection);
        $storage->ensureSchema();

        // Seed row as if committed by a racing concurrent writer
        $storage->writeWithSchemas('system.site', ['name' => 'FirstWriter', 'settings' => []], [$schema]);
        $connection->resetCounters();

        // 1. Standalone write hits UniqueConstraintViolationException on insert and recovers via update
        $connection->simulateNextFirstMiss = true;
        $standaloneData = ['name' => 'SecondWriter', 'settings' => []];
        $storage->writeWithSchemas('system.site', $standaloneData, [$schema]);

        self::assertSame(1, $connection->uniqueConstraintViolationsThrown);
        self::assertSame(2, $connection->outerTransactionsStarted);
        self::assertSame(1, $connection->outerTransactionsRolledBack);
        self::assertSame(1, $connection->outerTransactionsCommitted);

        $row = $connection->query()
            ->table(DatabaseConfigStorage::DEFAULT_TABLE)
            ->select('data', 'hash')
            ->where('name', '=', 'system.site')
            ->first();
        self::assertIsArray($row);
        self::assertSame(Canonicalizer::encode($standaloneData, $schema), $row['data']);
        self::assertSame(Canonicalizer::hash($standaloneData, $schema), $row['hash']);

        // 2. Write inside an existing transaction recovers via nested savepoint without aborting outer transaction
        $connection->resetCounters();
        $inTxData = ['name' => 'ThirdWriter', 'settings' => []];
        $connection->transactional(static function () use ($connection, $storage, $inTxData, $schema): void {
            $storage->write('other.config', ['preserved' => true]);
            $connection->simulateNextFirstMiss = true;
            $storage->writeWithSchemas('system.site', $inTxData, [$schema]);
        });

        self::assertSame(1, $connection->uniqueConstraintViolationsThrown);
        self::assertSame(1, $connection->outerTransactionsStarted);
        self::assertSame(1, $connection->outerTransactionsCommitted);
        self::assertSame(0, $connection->outerTransactionsRolledBack);
        self::assertSame(['preserved' => true], $storage->read('other.config'));
        self::assertSame(['name' => 'ThirdWriter', 'settings' => []], $storage->read('system.site'));
    }
}
