<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\SchemaRegistry;

final class SchemaRegistryTest extends TestCase
{
    public function testEmptyRegistryReturnsNoProvidersOrSchemas(): void
    {
        $registry = new SchemaRegistry();

        self::assertSame([], $registry->matchingProviders('system.site'));
        self::assertSame([], $registry->schemasFor('system.site'));
    }

    public function testLongestPrefixDotBoundaryAndTiedProviders(): void
    {
        $catchAll = $this->provider('', ['id' => 'catch-all']);
        $entityPrefix = $this->provider('entity.', ['id' => 'entity']);
        $exactSite = $this->provider('system.site', ['id' => 'site']);
        $tiedTypeA = $this->provider('entity.type.', ['id' => 'type-a']);
        $tiedTypeB = $this->provider('entity.type.', ['id' => 'type-b']);

        $registry = new SchemaRegistry([
            $catchAll,
            $entityPrefix,
            $exactSite,
            $tiedTypeA,
            $tiedTypeB,
        ]);

        // Exact match wins over catch-all, but does NOT match system.sitemap
        self::assertSame([$exactSite], $registry->matchingProviders('system.site'));
        self::assertSame([['id' => 'site']], $registry->schemasFor('system.site'));

        // Dot-boundary child of exact prefix matches system.site
        self::assertSame([$exactSite], $registry->matchingProviders('system.site.extra'));

        // Sibling prefix system.sitemap falls back to catch-all, NOT system.site
        self::assertSame([$catchAll], $registry->matchingProviders('system.sitemap'));

        // Tied longest-prefix providers both returned in registration order
        self::assertSame([$tiedTypeA, $tiedTypeB], $registry->matchingProviders('entity.type.node'));
        self::assertSame([['id' => 'type-a'], ['id' => 'type-b']], $registry->schemasFor('entity.type.node'));

        // Shorter dot prefix matches when longer prefix does not match
        self::assertSame([$entityPrefix], $registry->matchingProviders('entity.bundle.article'));
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function provider(string $prefix, array $schema): ConfigSchemaProviderInterface
    {
        return new readonly class ($prefix, $schema) implements ConfigSchemaProviderInterface {
            /**
             * @param array<string, mixed> $schema
             */
            public function __construct(
                private string $prefix,
                private array $schema,
            ) {}

            public function prefix(): string
            {
                return $this->prefix;
            }

            public function schema(): array
            {
                return $this->schema;
            }
        };
    }
}
