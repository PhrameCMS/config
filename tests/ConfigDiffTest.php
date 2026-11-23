<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigChange;
use PhrameCms\Config\ConfigDiff;
use PhrameCms\Config\ConfigSnapshot;

final class ConfigDiffTest extends TestCase
{
    public function testEmptyDiffReportsIsEmptyTrueAndSerializesEmptyArrays(): void
    {
        $diff = new ConfigDiff();

        self::assertTrue($diff->isEmpty());
        self::assertSame([
            'created' => [],
            'updated' => [],
            'deleted' => [],
        ], $diff->toArray());
    }

    public function testIsEmptyReturnsFalseWhenAnyChangeListIsPopulated(): void
    {
        $created = new ConfigChange('system.site', null, ['name' => 'PhrameCMS']);
        $updated = new ConfigChange('entity.type.node', ['label' => 'Node'], ['label' => 'Content']);
        $deleted = new ConfigChange('legacy.feature', ['enabled' => true], null);

        self::assertFalse((new ConfigDiff(created: [$created]))->isEmpty());
        self::assertFalse((new ConfigDiff(updated: [$updated]))->isEmpty());
        self::assertFalse((new ConfigDiff(deleted: [$deleted]))->isEmpty());
    }

    public function testToArraySerializesCreatedUpdatedAndDeletedChanges(): void
    {
        $created = new ConfigChange('system.site', null, ['name' => 'PhrameCMS']);
        $updated = new ConfigChange('entity.type.node', ['label' => 'Node'], ['label' => 'Content']);
        $deleted = new ConfigChange('legacy.feature', ['enabled' => true], null);

        $diff = new ConfigDiff(
            created: [$created],
            updated: [$updated],
            deleted: [$deleted],
        );

        self::assertFalse($diff->isEmpty());
        self::assertSame([
            'created' => [
                [
                    'name' => 'system.site',
                    'before' => null,
                    'after' => ['name' => 'PhrameCMS'],
                ],
            ],
            'updated' => [
                [
                    'name' => 'entity.type.node',
                    'before' => ['label' => 'Node'],
                    'after' => ['label' => 'Content'],
                ],
            ],
            'deleted' => [
                [
                    'name' => 'legacy.feature',
                    'before' => ['enabled' => true],
                    'after' => null,
                ],
            ],
        ], $diff->toArray());
    }

    public function testSnapshotDtoRetainsReadonlyMetadataAndData(): void
    {
        $createdAt = new DateTimeImmutable('2026-11-23T12:00:00+00:00');
        $data = ['system.site' => ['name' => 'PhrameCMS']];

        $snapshot = new ConfigSnapshot(
            id: 'snap-001',
            createdAt: $createdAt,
            actorId: 'agent:claude',
            reason: 'Initial setup',
            hash: 'abc123',
            data: $data,
        );

        self::assertSame('snap-001', $snapshot->id);
        self::assertSame($createdAt, $snapshot->createdAt);
        self::assertSame('agent:claude', $snapshot->actorId);
        self::assertSame('Initial setup', $snapshot->reason);
        self::assertSame('abc123', $snapshot->hash);
        self::assertSame($data, $snapshot->data);
    }
}
