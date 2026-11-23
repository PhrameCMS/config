<?php

declare(strict_types=1);

namespace PhrameCms\Config\Storage;

use DirectoryIterator;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\ConfigNameValidator;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\InvalidConfigNameException;

final class FileConfigStorage implements ConfigStorageInterface
{
    private readonly string $directory;

    public function __construct(string $directory)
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
        $path = $this->pathFor($name);
        $this->ensureDirectoryExists();

        $json = Canonicalizer::encode($data);
        $written = file_put_contents($path, $json, LOCK_EX);

        if ($written === false) {
            throw new ConfigException(sprintf('Failed to write configuration file "%s".', $path));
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
