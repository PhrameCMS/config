<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests\Storage;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\InvalidConfigNameException;
use PhrameCms\Config\Storage\FileConfigStorage;
use stdClass;

final class FileConfigStorageTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phrame_file_storage_' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->tempDir);
    }

    public function testWritesCanonicalJsonFileWithLfAndTrailingNewline(): void
    {
        $storage = new FileConfigStorage($this->tempDir);
        $storage->write('entity.bundle.content.article', [
            'z_field' => 'body',
            'a_label' => 'Article',
            'nested' => [
                'z' => true,
                'a' => false,
            ],
            'order' => ['second', 'first'],
        ]);

        $filePath = $this->tempDir . DIRECTORY_SEPARATOR . 'entity.bundle.content.article.json';
        self::assertFileExists($filePath);

        $raw = file_get_contents($filePath);
        self::assertIsString($raw);
        self::assertStringNotContainsString("\r\n", $raw);
        self::assertStringEndsWith("\n", $raw);
        self::assertSame(
            "{\n    \"a_label\": \"Article\",\n    \"nested\": {\n        \"a\": false,\n        \"z\": true\n    },\n    \"order\": [\n        \"second\",\n        \"first\"\n    ],\n    \"z_field\": \"body\"\n}\n",
            $raw,
        );
    }

    public function testReExportingWithDifferentlyOrderedKeysProducesByteIdenticalFilesAndHashes(): void
    {
        $dirA = $this->tempDir . DIRECTORY_SEPARATOR . 'export_a';
        $dirB = $this->tempDir . DIRECTORY_SEPARATOR . 'export_b';

        $storageA = new FileConfigStorage($dirA);
        $storageB = new FileConfigStorage($dirB);

        $configOrder1 = [
            'z' => ['d' => 4, 'a' => 1],
            'm' => [
                ['z' => 1, 'a' => 2],
                ['b' => 3, 'a' => 4],
            ],
            'a' => 'alpha',
        ];

        $configOrder2 = [
            'a' => 'alpha',
            'm' => [
                ['a' => 2, 'z' => 1],
                ['a' => 4, 'b' => 3],
            ],
            'z' => ['a' => 1, 'd' => 4],
        ];

        $storageA->write('system.site', $configOrder1);
        $storageB->write('system.site', $configOrder2);

        $fileA = $dirA . DIRECTORY_SEPARATOR . 'system.site.json';
        $fileB = $dirB . DIRECTORY_SEPARATOR . 'system.site.json';

        $bytesA = file_get_contents($fileA);
        $bytesB = file_get_contents($fileB);
        self::assertSame($bytesA, $bytesB);

        $fileHashA = hash_file('sha256', $fileA);
        $fileHashB = hash_file('sha256', $fileB);
        self::assertSame($fileHashA, $fileHashB);
        self::assertSame(Canonicalizer::hash($configOrder1), $fileHashA);
        self::assertSame(Canonicalizer::hash($configOrder2), $fileHashB);
    }

    public function testBlocksPathTraversalBeforeTouchingFilesystem(): void
    {
        // Directory does not exist yet; invalid names must throw before mkdir/touching disk.
        $storage = new FileConfigStorage($this->tempDir);

        $traversalAttempts = [
            '../etc/passwd',
            '..\\etc\\passwd',
            'system.site/../../secret',
            'foo/bar',
            "system.site\0.json",
        ];

        foreach ($traversalAttempts as $attempt) {
            try {
                $storage->write($attempt, ['secret' => 'x']);
                self::fail(sprintf('Expected InvalidConfigNameException for "%s".', $attempt));
            } catch (InvalidConfigNameException $exception) {
                self::assertSame($attempt, $exception->configName());
            }
        }

        self::assertDirectoryDoesNotExist($this->tempDir);
    }

    public function testUnencodablePayloadThrowsConfigExceptionBeforeCreatingDirectory(): void
    {
        $storage = new FileConfigStorage($this->tempDir);

        foreach ([['bad' => INF], ['bad' => "\xFF\xFE"]] as $payload) {
            try {
                $storage->write('system.site', $payload);
                self::fail('Expected ConfigException for unencodable payload.');
            } catch (ConfigException $exception) {
                self::assertStringContainsString('Failed to encode canonical configuration JSON', $exception->getMessage());
            }

            self::assertDirectoryDoesNotExist($this->tempDir);
        }
    }

    public function testListAllIgnoresNonConfigFilesAndSubdirectories(): void
    {
        $storage = new FileConfigStorage($this->tempDir);
        $storage->write('system.site', ['name' => 'Test']);

        // Create unrelated files and directories inside the sync directory.
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'README.md', "# Notes\n");
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'invalid-name.json', "{}\n");
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'subdir.json');

        self::assertSame(['system.site'], $storage->listAll());
        self::assertSame(['system.site' => ['name' => 'Test']], $storage->readAll());
    }

    public function testEmptyDirectoryPathThrowsConfigException(): void
    {
        $this->expectException(ConfigException::class);
        new FileConfigStorage('');
    }

    public function testWritesSchemaGuidedEmptyObjectsAndKeepsEmptyArrays(): void
    {
        $provider = new readonly class implements ConfigSchemaProviderInterface {
            public function prefix(): string
            {
                return 'field.instance.';
            }

            public function schema(): array
            {
                return [
                    'type' => 'object',
                    'properties' => [
                        'settings' => ['type' => 'object'],
                        'constraints' => ['type' => 'object'],
                        'permissions' => ['type' => 'array'],
                        'items' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'options' => ['type' => 'object'],
                                ],
                            ],
                        ],
                    ],
                ];
            }
        };

        $storage = new FileConfigStorage($this->tempDir, [$provider]);
        $storage->write('field.instance.node.article.body', [
            'z_extra' => ['b' => 2, 'a' => 1],
            'settings' => [],
            'constraints' => [],
            'permissions' => [],
            'items' => [['options' => []]],
        ]);
        $storage->write('unmatched.item', ['nested' => []]);

        $matchedJson = file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'field.instance.node.article.body.json');
        self::assertIsString($matchedJson);
        self::assertStringContainsString('"settings": {}', $matchedJson);
        self::assertStringContainsString('"constraints": {}', $matchedJson);
        self::assertStringContainsString('"permissions": []', $matchedJson);
        self::assertStringContainsString('"options": {}', $matchedJson);
        $decodedMatched = json_decode($matchedJson, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decodedMatched);
        self::assertSame(
            ['constraints', 'items', 'permissions', 'settings', 'z_extra'],
            array_keys(get_object_vars($decodedMatched)),
        );
        self::assertSame(
            [
                'constraints' => [],
                'items' => [['options' => []]],
                'permissions' => [],
                'settings' => [],
                'z_extra' => ['a' => 1, 'b' => 2],
            ],
            $storage->read('field.instance.node.article.body'),
        );

        $unmatchedJson = file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'unmatched.item.json');
        self::assertIsString($unmatchedJson);
        self::assertStringContainsString('"nested": []', $unmatchedJson);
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
