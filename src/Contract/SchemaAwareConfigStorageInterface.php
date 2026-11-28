<?php

declare(strict_types=1);

namespace PhrameCms\Config\Contract;

use PhrameCms\Config\Exception\InvalidConfigNameException;

interface SchemaAwareConfigStorageInterface extends ConfigStorageInterface
{
    /**
     * Persists a configuration object using matching JSON Schemas for canonical serialization.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $schemas
     *
     * @throws InvalidConfigNameException
     */
    public function writeWithSchemas(string $name, array $data, array $schemas): void;
}
