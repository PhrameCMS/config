<?php

declare(strict_types=1);

namespace PhrameCms\Config\Storage;

use DirectoryIterator;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\ConfigNameValidator;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Contract\SchemaAwareConfigStorageInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\InvalidConfigNameException;
use PhrameCms\Config\SchemaRegistry;
use Throwable;

final class FileConfigStorage implements SchemaAwareConfigStorageInterface
{
    private readonly string $directory;

    private readonly SchemaRegistry $schemaRegistry;

    /**
     * @param iterable<ConfigSchemaProviderInterface> $schemaProviders
     */
    public function __construct(string $directory, iterable $schemaProviders = [])
    {
        $trimmed = rtrim($directory, "/\\");
        if ($trimmed === '') {
            if ($directory === '/') {
                $trimmed = '/';
            } else {
                throw new ConfigException('Configuration directory path cannot be empty.');
            }
        }

        $this->directory = $trimmed;
        $this->schemaRegistry = new SchemaRegistry($schemaProviders);
    }

    public function exists(string $name): bool
    {
        return is_file($this->pathFor($name));
    }

    public function read(string $name): ?array
    {
        $path = $this->pathFor($name);

        if (!is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new ConfigException(sprintf('Failed to read configuration file "%s".', $path));
        }

        return Canonicalizer::decode($contents);
    }

    public function write(string $name, array $data): void
    {
        $this->writeWithSchemas($name, $data, $this->schemaRegistry->schemasFor($name));
    }

    public function writeWithSchemas(string $name, array $data, array $schemas): void
    {
        $path = $this->pathFor($name);
        $json = Canonicalizer::encodeWithSchemas($data, $schemas);
        $this->ensureDirectoryExists();

        $tempPath = $this->directory . DIRECTORY_SEPARATOR . '.' . $name . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($tempPath, 'xb');
        if ($handle === false) {
            throw new ConfigException(sprintf('Failed to create temporary configuration file "%s".', $tempPath));
        }

        try {
            $written = @fwrite($handle, $json);
            $closed = @fclose($handle);
            if ($written !== strlen($json) || !$closed) {
                throw new ConfigException(sprintf('Failed to write configuration file "%s".', $path));
            }

            if (!@rename($tempPath, $path)) {
                throw new ConfigException(sprintf('Failed to atomically replace configuration file "%s".', $path));
            }
        } catch (Throwable $e) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }

            throw $e;
        }
    }

    public function delete(string $name): void
    {
        $path = $this->pathFor($name);

        if (!is_file($path)) {
            return;
        }

        if (!unlink($path)) {
            throw new ConfigException(sprintf('Failed to delete configuration file "%s".', $path));
        }
    }

    public function listAll(string $prefix = ''): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }

        $names = [];
        foreach (new DirectoryIterator($this->directory) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }

            $filename = $entry->getFilename();
            if (!str_ends_with($filename, '.json')) {
                continue;
            }

            $name = substr($filename, 0, -5);
            if (!ConfigNameValidator::isValid($name)) {
                continue;
            }

            if ($prefix === '' || str_starts_with($name, $prefix)) {
                $names[] = $name;
            }
        }

        sort($names, SORT_STRING);

        return $names;
    }

    public function readAll(string $prefix = ''): array
    {
        $result = [];
        foreach ($this->listAll($prefix) as $name) {
            $data = $this->read($name);
            if ($data !== null) {
                $result[$name] = $data;
            }
        }

        return $result;
    }

    /**
     * @throws InvalidConfigNameException
     */
    private function pathFor(string $name): string
    {
        ConfigNameValidator::assertValid($name);

        return $this->directory . DIRECTORY_SEPARATOR . $name . '.json';
    }

    /**
     * @throws ConfigException
     */
    private function ensureDirectoryExists(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (!mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new ConfigException(sprintf('Failed to create configuration directory "%s".', $this->directory));
        }
    }
}
