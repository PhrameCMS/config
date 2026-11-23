<?php

declare(strict_types=1);

namespace PhrameCms\Config;

final readonly class ConfigExportResult
{
    /**
     * @param array<string, array<string, mixed>> $configs
     */
    public function __construct(
        public ConfigDiff $diff,
        public bool $dryRun,
        public array $configs,
        public ?string $beforeHash = null,
        public ?string $afterHash = null,
    ) {}
}
