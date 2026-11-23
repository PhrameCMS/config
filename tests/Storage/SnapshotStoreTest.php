<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests\Storage;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Storage\DatabaseSnapshotStore;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Database\Driver\InMemoryConnection;
use Psr\Clock\ClockInterface;

final class SnapshotStoreTest extends TestCase
{
    /**
     * @return iterable<string, array{callable(?ClockInterface): SnapshotStoreInterface}>
     */
    public static function snapshotStoreProvider(): iterable
    {
        yield 'in-memory' => [static fn(?ClockInterface $clock): SnapshotStoreInterface => new InMemorySnapshotStore($clock)];
        yield 'database' => [static fn(?ClockInterface $clock): SnapshotStoreInterface => new DatabaseSnapshotStore(
            new InMemoryConnection(),
            clock: $clock,
        )];
    }

    /**
     * @param callable(?ClockInterface): SnapshotStoreInterface $factory
     */
    #[DataProvider('snapshotStoreProvider')]
    public function testCreateRetrieveAndCanonicalHash(callable $factory): void
    {
        $fixedTime = new DateTimeImmutable('2026-11-23T12:00:00.123456+00:00');
        $clock = self::createFixedClock($fixedTime);
        $store = $factory($clock);

        $configOrder1 = [
            'system.site' => ['slogan' => 'Hello', 'name' => 'PhrameCMS'],
            'entity.type.content' => ['label' => 'Content', 'id' => 'content'],
        ];
        $configOrder2 = [
            'entity.type.content' => ['id' => 'content', 'label' => 'Content'],
            'system.site' => ['name' => 'PhrameCMS', 'slogan' => 'Hello'],
        ];

        $snap1 = $store->create($configOrder1, 'agent-1', 'Create article bundle');
        $snap2 = $store->create($configOrder2, 'agent-2', 'Re-ordered equivalent');

        self::assertNotSame($snap1->id, $snap2->id);
        self::assertSame($fixedTime->format('Y-m-d\TH:i:s.uP'), $snap1->createdAt->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('agent-1', $snap1->actorId);
        self::assertSame('Create article bundle', $snap1->reason);
        self::assertSame(64, strlen($snap1->hash));
        self::assertSame($snap1->hash, $snap2->hash);
        self::assertSame(Canonicalizer::hash($configOrder1), $snap1->hash);

        $loaded = $store->get($snap1->id);
        self::assertNotNull($loaded);
        self::assertSame($snap1->id, $loaded->id);
        self::assertSame($snap1->actorId, $loaded->actorId);
        self::assertSame($snap1->reason, $loaded->reason);
        self::assertSame($snap1->hash, $loaded->hash);
        self::assertSame([
            'entity.type.content' => ['id' => 'content', 'label' => 'Content'],
            'system.site' => ['name' => 'PhrameCMS', 'slogan' => 'Hello'],
        ], $loaded->data);

        self::assertNull($store->get('snap_nonexistent'));
    }

    /**
     * @param callable(?ClockInterface): SnapshotStoreInterface $factory
     */
    #[DataProvider('snapshotStoreProvider')]
    public function testListReturnsSnapshotsNewestFirstEvenWithSameTimestamp(callable $factory): void
    {
        $clock = self::createAdvancingClock([
            new DateTimeImmutable('2026-11-23T12:00:00.000000+00:00'),
            new DateTimeImmutable('2026-11-23T12:00:00.000000+00:00'),
            new DateTimeImmutable('2026-11-23T12:05:00.000000+00:00'),
        ]);
        $store = $factory($clock);

        $first = $store->create(['system.site' => ['step' => 1]], 'actor-a', 'first');
        $second = $store->create(['system.site' => ['step' => 2]], 'actor-b', 'second');
        $third = $store->create(['system.site' => ['step' => 3]], 'actor-c', 'third');

        $all = $store->list();
        self::assertCount(3, $all);
        self::assertSame([$third->id, $second->id, $first->id], [
            $all[0]->id,
            $all[1]->id,
            $all[2]->id,
        ]);

        $limited = $store->list(2);
        self::assertCount(2, $limited);
        self::assertSame([$third->id, $second->id], [
            $limited[0]->id,
            $limited[1]->id,
        ]);

        self::assertSame([], $store->list(0));
    }

    /**
     * @param callable(?ClockInterface): SnapshotStoreInterface $factory
     */
    #[DataProvider('snapshotStoreProvider')]
    public function testListRejectsNegativeLimit(callable $factory): void
    {
        $store = $factory(null);

        $this->expectException(ConfigException::class);
        $store->list(-1);
    }

    private static function createFixedClock(DateTimeImmutable $instant): ClockInterface
    {
        return new readonly class ($instant) implements ClockInterface {
            public function __construct(private DateTimeImmutable $instant) {}

            public function now(): DateTimeImmutable
            {
                return $this->instant;
            }
        };
    }

    /**
     * @param non-empty-list<DateTimeImmutable> $instants
     */
    private static function createAdvancingClock(array $instants): ClockInterface
    {
        return new class ($instants) implements ClockInterface {
            private int $index = 0;

            /** @param non-empty-list<DateTimeImmutable> $instants */
            public function __construct(private readonly array $instants) {}

            public function now(): DateTimeImmutable
            {
                $instant = $this->instants[$this->index] ?? $this->instants[array_key_last($this->instants)];
                $this->index++;

                return $instant;
            }
        };
    }
}
