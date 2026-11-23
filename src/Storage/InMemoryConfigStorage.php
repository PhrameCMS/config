<?php

declare(strict_types=1);

namespace PhrameCms\Config\Storage;

use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\ConfigNameValidator;
use PhrameCms\Config\Contract\ConfigStorageInterface;

final class InMemoryConfigStorage implements ConfigStorageInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $configs = [];

    public function exists(string $name): bool
    {
        ConfigNameValidator::assertValid($name);

        return array_key_exists($name, $this->configs);
    }

    public function read(string $name): ?array
    {
        ConfigNameValidator::assertValid($name);

        return $this->configs[$name] ?? null;
    }

    public function write(string $name, array $data): void
    {
        ConfigNameValidator::assertValid($name);

        $this->configs[$name] = Canonicalizer::canonicalizeObject($data);
    }

    public function delete(string $name): void
    {
        ConfigNameValidator::assertValid($name);

        unset($this->configs[$name]);
    }

    public function listAll(string $prefix = ''): array
    {
        $names = [];
        foreach ($this->configs as $name => $_data) {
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
            $result[$name] = $this->configs[$name];
        }

        return $result;
    }
}
