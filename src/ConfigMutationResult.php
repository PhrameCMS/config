<?php

declare(strict_types=1);

namespace PhrameCms\Config;

final readonly class ConfigMutationResult
{
    public function __construct(
        public ConfigDiff $diff,
        public bool $dryRun,
        public ?string $snapshotId = null,
        public ?string $beforeHash = null,
        public ?string $afterHash = null,
    ) {}
}
