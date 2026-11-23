<?php

declare(strict_types=1);

namespace PhrameCms\Config;

final readonly class ConfigDiff
{
    /**
     * @param list<ConfigChange> $created
     * @param list<ConfigChange> $updated
     * @param list<ConfigChange> $deleted
     */
    public function __construct(
        public array $created = [],
        public array $updated = [],
        public array $deleted = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->created === [] && $this->updated === [] && $this->deleted === [];
    }

    /**
     * @return array{
     *     created: list<array{name: string, before: array<string, mixed>|null, after: array<string, mixed>|null}>,
     *     updated: list<array{name: string, before: array<string, mixed>|null, after: array<string, mixed>|null}>,
     *     deleted: list<array{name: string, before: array<string, mixed>|null, after: array<string, mixed>|null}>,
     * }
     */
    public function toArray(): array
    {
        $serialize = static fn(ConfigChange $change): array => $change->toArray();

        return [
            'created' => array_map($serialize, $this->created),
            'updated' => array_map($serialize, $this->updated),
            'deleted' => array_map($serialize, $this->deleted),
        ];
    }
}
