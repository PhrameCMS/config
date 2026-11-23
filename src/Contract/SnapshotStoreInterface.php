<?php

declare(strict_types=1);

namespace PhrameCms\Config\Contract;

use PhrameCms\Config\ConfigSnapshot;

interface SnapshotStoreInterface
{
    /**
     * @param array<string, array<string, mixed>> $allConfig
     */
    public function create(array $allConfig, string $actorId, string $reason): ConfigSnapshot;

    public function get(string $snapshotId): ?ConfigSnapshot;

    /**
     * Returns snapshots ordered newest-first, up to the given limit.
     *
     * @return list<ConfigSnapshot>
     */
    public function list(int $limit = 50): array;
}
