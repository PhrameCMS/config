<?php

declare(strict_types=1);

namespace PhrameCms\Config\Contract;

use PhrameCms\Config\Exception\InvalidConfigNameException;

interface ConfigStorageInterface
{
    /**
     * @throws InvalidConfigNameException
     */
    public function exists(string $name): bool;

    /**
     * @return array<string, mixed>|null
     *
     * @throws InvalidConfigNameException
     */
    public function read(string $name): ?array;

    /**
     * @param array<string, mixed> $data
     *
     * @throws InvalidConfigNameException
     */
    public function write(string $name, array $data): void;

    /**
     * @throws InvalidConfigNameException
     */
    public function delete(string $name): void;

    /**
     * Returns all stored configuration names matching the optional prefix, sorted lexicographically.
     *
     * @return list<string>
     */
    public function listAll(string $prefix = ''): array;

    /**
     * Returns all stored configuration objects matching the optional prefix, keyed by sorted name.
     *
     * @return array<string, array<string, mixed>>
     */
    public function readAll(string $prefix = ''): array;
}
