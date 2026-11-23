<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests\Storage;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Database\Driver\InMemoryConnection;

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
}
