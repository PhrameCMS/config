<?php

declare(strict_types=1);

namespace PhrameCms\Config;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;

final readonly class SchemaRegistry
{
    /** @var list<ConfigSchemaProviderInterface> */
    private array $providers;

    /**
     * @param iterable<ConfigSchemaProviderInterface> $providers
     */
    public function __construct(iterable $providers = [])
    {
        $list = [];
        foreach ($providers as $provider) {
            $list[] = $provider;
        }

        $this->providers = $list;
    }

    /**
     * Returns all schema providers tied for the longest matching dot-boundary prefix.
     *
     * @return list<ConfigSchemaProviderInterface>
     */
    public function matchingProviders(string $name): array
    {
        $bestLength = -1;
        $matched = [];

        foreach ($this->providers as $provider) {
            $prefix = $provider->prefix();
            if (!$this->matchesPrefix($name, $prefix)) {
                continue;
            }

            $length = strlen($prefix);
            if ($length > $bestLength) {
                $bestLength = $length;
                $matched = [$provider];
            } elseif ($length === $bestLength) {
                $matched[] = $provider;
            }
        }

        return $matched;
    }

    /**
     * Returns the JSON Schema arrays for all most-specific matching providers.
     *
     * @return list<array<string, mixed>>
     */
    public function schemasFor(string $name): array
    {
        $schemas = [];
        foreach ($this->matchingProviders($name) as $provider) {
            $schemas[] = $provider->schema();
        }

        return $schemas;
    }

    private function matchesPrefix(string $name, string $prefix): bool
    {
        if ($prefix === '' || $name === $prefix) {
            return true;
        }

        if (str_ends_with($prefix, '.')) {
            return str_starts_with($name, $prefix);
        }

        return str_starts_with($name, $prefix . '.');
    }
}
