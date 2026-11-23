<?php

declare(strict_types=1);

namespace PhrameCms\Config;

final readonly class ConfigChange
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function __construct(
        public string $name,
        public ?array $before,
        public ?array $after,
    ) {}

    /**
     * @return array{
     *     name: string,
     *     before: array<string, mixed>|null,
     *     after: array<string, mixed>|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'before' => $this->before,
            'after' => $this->after,
        ];
    }
}
