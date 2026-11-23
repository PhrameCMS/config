<?php

declare(strict_types=1);

namespace PhrameCms\Config;

use DateTimeImmutable;

final readonly class ConfigSnapshot
{
    /**
     * @param array<string, array<string, mixed>> $data
     */
    public function __construct(
        public string $id,
        public DateTimeImmutable $createdAt,
        public string $actorId,
        public string $reason,
        public string $hash,
        public array $data = [],
    ) {}
}
