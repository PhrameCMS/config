<?php

declare(strict_types=1);

namespace PhrameCms\Config\Event;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Config\ConfigDiff;

final readonly class ConfigChangedEvent
{
    public function __construct(
        public string $operation,
        public ConfigDiff $diff,
        public string $actorId,
        public ?string $snapshotId = null,
        public DateTimeImmutable $occurredAt = new DateTimeImmutable('now', new DateTimeZone('UTC')),
    ) {}
}
