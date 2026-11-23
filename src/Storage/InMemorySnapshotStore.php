<?php

declare(strict_types=1);

namespace PhrameCms\Config\Storage;

use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\ConfigSnapshot;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Clock\SystemClock;
use Psr\Clock\ClockInterface;

final class InMemorySnapshotStore implements SnapshotStoreInterface
{
    /** @var array<string, array{seq: int, snapshot: ConfigSnapshot}> */
    private array $snapshots = [];

    private int $nextSequence = 1;

    private readonly ClockInterface $clock;

    public function __construct(?ClockInterface $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();
    }

    public function create(array $allConfig, string $actorId, string $reason): ConfigSnapshot
    {
        $canonicalAll = [];
        foreach ($allConfig as $name => $data) {
            $canonicalAll[(string) $name] = Canonicalizer::canonicalizeObject($data);
        }

        ksort($canonicalAll, SORT_STRING);

        $createdAt = $this->clock->now();
        $id = 'snap_' . bin2hex(random_bytes(12));
        $hash = Canonicalizer::hash($canonicalAll);

        $snapshot = new ConfigSnapshot(
            id: $id,
            createdAt: $createdAt,
            actorId: $actorId,
            reason: $reason,
            hash: $hash,
            data: $canonicalAll,
        );

        $this->snapshots[$id] = [
            'seq' => $this->nextSequence++,
            'snapshot' => $snapshot,
        ];

        return $snapshot;
    }

    public function get(string $snapshotId): ?ConfigSnapshot
    {
        return $this->snapshots[$snapshotId]['snapshot'] ?? null;
    }

    public function list(int $limit = 50): array
    {
        if ($limit < 0) {
            throw new ConfigException(sprintf('Snapshot list limit must be non-negative, got %d.', $limit));
        }

        if ($limit === 0 || $this->snapshots === []) {
            return [];
        }

        $entries = array_values($this->snapshots);
        usort($entries, static function (array $a, array $b): int {
            $timeCmp = $b['snapshot']->createdAt <=> $a['snapshot']->createdAt;
            if ($timeCmp !== 0) {
                return $timeCmp;
            }

            return $b['seq'] <=> $a['seq'];
        });

        $result = [];
        foreach (array_slice($entries, 0, $limit) as $entry) {
            $result[] = $entry['snapshot'];
        }

        return $result;
    }
}
