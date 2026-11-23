<?php

declare(strict_types=1);

namespace PhrameCms\Config\Contract;

interface ConfigSchemaProviderInterface
{
    public const string SERVICE_TAG = 'phrame.config_schema';

    public function prefix(): string;

    /**
     * Returns a JSON Schema (draft 2020-12) definition for configuration objects matching {@see prefix()}.
     *
     * @return array<string, mixed>
     */
    public function schema(): array;
}
