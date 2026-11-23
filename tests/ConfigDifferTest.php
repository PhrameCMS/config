<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigChange;
use PhrameCms\Config\ConfigDiffer;

final class ConfigDifferTest extends TestCase
{
    public function testIdenticalMapsWithDifferentAssociativeKeyOrderProduceEmptyDiff(): void
    {
        $differ = new ConfigDiffer();

        $before = [
            'system.site' => [
                'name' => 'PhrameCMS',
                'meta' => ['z' => 1, 'a' => 2],
                'tags' => ['cms', 'php'],
            ],
        ];

        $after = [
            'system.site' => [
                'tags' => ['cms', 'php'],
                'meta' => ['a' => 2, 'z' => 1],
                'name' => 'PhrameCMS',
            ],
        ];

        $diff = $differ->diff($before, $after);

        self::assertTrue($diff->isEmpty());
        self::assertSame([], $diff->created);
        self::assertSame([], $diff->updated);
        self::assertSame([], $diff->deleted);
    }

    public function testListOrderChangeProducesUpdatedChange(): void
    {
        $differ = new ConfigDiffer();

        $diff = $differ->diff(
            ['system.site' => ['tags' => ['a', 'b']]],
            ['system.site' => ['tags' => ['b', 'a']]],
        );

        self::assertFalse($diff->isEmpty());
        self::assertCount(1, $diff->updated);
        self::assertSame(['tags' => ['a', 'b']], $diff->updated[0]->before);
        self::assertSame(['tags' => ['b', 'a']], $diff->updated[0]->after);
    }

    public function testDiffClassifiesAndSortsCreatedUpdatedAndDeletedDeterministically(): void
    {
        $differ = new ConfigDiffer();

        $before = [
            'z.remove' => ['enabled' => true],
            'a.remove' => ['enabled' => false],
            'm.update' => ['b' => 2, 'a' => 1],
            'b.unchanged' => ['ok' => true],
        ];

        $after = [
            'z.create' => ['b' => 2, 'a' => 1],
            'a.create' => ['x' => 10],
            'm.update' => ['a' => 1, 'b' => 3],
            'b.unchanged' => ['ok' => true],
        ];

        $diff = $differ->diff($before, $after);

        self::assertFalse($diff->isEmpty());
        self::assertEquals([
            new ConfigChange('a.create', null, ['x' => 10]),
            new ConfigChange('z.create', null, ['a' => 1, 'b' => 2]),
        ], $diff->created);

        self::assertEquals([
            new ConfigChange('m.update', ['a' => 1, 'b' => 2], ['a' => 1, 'b' => 3]),
        ], $diff->updated);

        self::assertEquals([
            new ConfigChange('a.remove', ['enabled' => false], null),
            new ConfigChange('z.remove', ['enabled' => true], null),
        ], $diff->deleted);
    }
}
