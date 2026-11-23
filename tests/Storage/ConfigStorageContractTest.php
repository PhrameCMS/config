<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Exception\InvalidConfigNameException;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Config\Storage\FileConfigStorage;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Database\Driver\InMemoryConnection;

final class ConfigStorageContractTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    /**
     * @return iterable<string, array{callable(): ConfigStorageInterface}>
     */
    public static function storageProvider(): iterable
    {
        yield 'in-memory' => [static fn(): ConfigStorageInterface => new InMemoryConfigStorage()];
        yield 'file' => [static function (): ConfigStorageInterface {
            $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phrame_cfg_contract_' . bin2hex(random_bytes(8));

            return new FileConfigStorage($dir);
        }];
        yield 'database' => [static fn(): ConfigStorageInterface => new DatabaseConfigStorage(new InMemoryConnection())];
    }

    /**
     * @param callable(): ConfigStorageInterface $factory
     */
    #[DataProvider('storageProvider')]
    public function testCrudAndOverwriteBehavior(callable $factory): void
    {
        $storage = $this->createTrackedStorage($factory);

        self::assertFalse($storage->exists('system.site'));
        self::assertNull($storage->read('system.site'));

        $initial = [
            'slogan' => 'Fast and safe',
            'name' => 'PhrameCMS',
            'locales' => ['en', 'da'],
        ];
        $storage->write('system.site', $initial);

        self::assertTrue($storage->exists('system.site'));
        $loaded = $storage->read('system.site');
        self::assertNotNull($loaded);
        self::assertSame(['locales', 'name', 'slogan'], array_keys($loaded));
        self::assertSame(['en', 'da'], $loaded['locales']);
        self::assertSame('PhrameCMS', $loaded['name']);

        $updated = [
            'name' => 'PhrameCMS v2',
            'maintenance' => true,
        ];
        $storage->write('system.site', $updated);

        $reloaded = $storage->read('system.site');
        self::assertSame([
            'maintenance' => true,
            'name' => 'PhrameCMS v2',
        ], $reloaded);

        $storage->delete('system.site');
        self::assertFalse($storage->exists('system.site'));
        self::assertNull($storage->read('system.site'));

        // Deleting a non-existent key is a safe no-op.
        $storage->delete('system.site');
        self::assertFalse($storage->exists('system.site'));
    }

    /**
     * @param callable(): ConfigStorageInterface $factory
     */
    #[DataProvider('storageProvider')]
    public function testListAllAndReadAllSortLexicographicallyAndFilterByExactPrefix(callable $factory): void
    {
        $storage = $this->createTrackedStorage($factory);

        $storage->write('system.site', ['name' => 'Site']);
        $storage->write('entity.type.user', ['id' => 'user']);
        $storage->write('entity.bundle.content.article', ['id' => 'article']);
        $storage->write('entity.type.content', ['id' => 'content']);
        $storage->write('field_storage.content.title', ['type' => 'string']);
        $storage->write('fieldxstorage.content.other', ['type' => 'text']);

        self::assertSame([
            'entity.bundle.content.article',
            'entity.type.content',
            'entity.type.user',
            'field_storage.content.title',
            'fieldxstorage.content.other',
            'system.site',
        ], $storage->listAll());

        self::assertSame([
            'entity.bundle.content.article',
            'entity.type.content',
            'entity.type.user',
        ], $storage->listAll('entity.'));

        self::assertSame([
            'entity.type.content',
            'entity.type.user',
        ], $storage->listAll('entity.type.'));

        // Ensure underscore in prefix is treated literally, not as a SQL LIKE wildcard.
        self::assertSame([
            'field_storage.content.title',
        ], $storage->listAll('field_storage.'));

        self::assertSame([], $storage->listAll('nonexistent.'));

        $allEntity = $storage->readAll('entity.');
        self::assertSame([
            'entity.bundle.content.article',
            'entity.type.content',
            'entity.type.user',
        ], array_keys($allEntity));
        self::assertSame(['id' => 'article'], $allEntity['entity.bundle.content.article']);
        self::assertSame(['id' => 'content'], $allEntity['entity.type.content']);
        self::assertSame(['id' => 'user'], $allEntity['entity.type.user']);

        $all = $storage->readAll();
        self::assertCount(6, $all);
        self::assertSame('Site', $all['system.site']['name']);
    }

    /**
     * @param callable(): ConfigStorageInterface $factory
     */
    #[DataProvider('storageProvider')]
    public function testCanonicalizationMakesReadOutputOrderIndependent(callable $factory): void
    {
        $storage = $this->createTrackedStorage($factory);

        $storage->write('system.first', [
            'z' => ['b' => 2, 'a' => 1],
            'a' => ['list' => ['x', 'y']],
        ]);
        $storage->write('system.second', [
            'a' => ['list' => ['x', 'y']],
            'z' => ['a' => 1, 'b' => 2],
        ]);

        self::assertSame($storage->read('system.first'), $storage->read('system.second'));
    }

    /**
     * @param callable(): ConfigStorageInterface $factory
     */
    #[DataProvider('storageProvider')]
    public function testRejectsInvalidAndPathTraversalConfigNames(callable $factory): void
    {
        $storage = $this->createTrackedStorage($factory);

        $invalidNames = [
            '',
            'single',
            '../etc/passwd',
            '..\\etc\\passwd',
            'foo/bar',
            'System.site',
            '.leading.dot',
            'trailing.dot.',
        ];

        foreach ($invalidNames as $name) {
            foreach (['exists', 'read', 'write', 'delete'] as $method) {
                try {
                    match ($method) {
                        'exists' => $storage->exists($name),
                        'read' => $storage->read($name),
                        'write' => $storage->write($name, ['a' => 1]),
                        'delete' => $storage->delete($name),
                    };
                    self::fail(sprintf('Expected InvalidConfigNameException for %s("%s").', $method, $name));
                } catch (InvalidConfigNameException $exception) {
                    self::assertSame($name, $exception->configName());
                }
            }
        }
    }

    /**
     * @param callable(): ConfigStorageInterface $factory
     */
    private function createTrackedStorage(callable $factory): ConfigStorageInterface
    {
        $storage = $factory();

        if ($storage instanceof FileConfigStorage) {
            $reflection = new \ReflectionProperty(FileConfigStorage::class, 'directory');
            $dir = $reflection->getValue($storage);
            if (is_string($dir)) {
                $this->tempDirs[] = $dir;
            }
        }

        return $storage;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                self::removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
