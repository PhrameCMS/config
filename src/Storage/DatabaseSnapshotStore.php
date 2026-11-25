<?php

declare(strict_types=1);

namespace PhrameCms\Config\Storage;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\ConfigSnapshot;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use Psr\Clock\ClockInterface;
use Throwable;

final class DatabaseSnapshotStore implements SnapshotStoreInterface
{
    public const string DEFAULT_TABLE = 'phrame_config_snapshots';

    private bool $schemaEnsured = false;

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly string $tableName = self::DEFAULT_TABLE,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    public function tableName(): string
    {
        return $this->tableName;
    }

    public function isSchemaInstalled(): bool
    {
        return $this->connection->schema()->hasTable($this->tableName);
    }

    public function ensureSchema(): void
    {
        if ($this->schemaEnsured) {
            return;
        }

        $schema = $this->connection->schema();
        if (!$schema->hasTable($this->tableName)) {
            $schema->createTable($this->tableName, static function (TableBlueprint $table): void {
                $table->column('seq', ColumnType::Integer, autoIncrement: true);
                $table->column('id', ColumnType::String, length: 64);
                $table->column('created_at', ColumnType::String, length: 64);
                $table->column('actor_id', ColumnType::String, length: 255);
                $table->column('reason', ColumnType::Text);
                $table->column('hash', ColumnType::String, length: 64);
                $table->column('data', ColumnType::Text);
                $table->primaryKey('seq');
                $table->uniqueIndex(['id']);
            });
        }

        $this->schemaEnsured = true;
    }

    public function create(array $allConfig, string $actorId, string $reason): ConfigSnapshot
    {
        $this->ensureSchema();

        $canonicalAll = [];
        foreach ($allConfig as $name => $data) {
            $canonicalAll[(string) $name] = Canonicalizer::canonicalizeObject($data);
        }

        ksort($canonicalAll, SORT_STRING);

        $createdAt = $this->clock->now();
        $createdAtUtc = $createdAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
        $id = 'snap_' . bin2hex(random_bytes(12));
        $encoded = Canonicalizer::encode($canonicalAll);
        $hash = hash('sha256', $encoded);

        $this->connection->query()
            ->table($this->tableName)
            ->insert([
                'id' => $id,
                'created_at' => $createdAtUtc,
                'actor_id' => $actorId,
                'reason' => $reason,
                'hash' => $hash,
                'data' => $encoded,
            ]);

        return new ConfigSnapshot(
            id: $id,
            createdAt: new DateTimeImmutable($createdAtUtc),
            actorId: $actorId,
            reason: $reason,
            hash: $hash,
            data: $canonicalAll,
        );
    }

    public function get(string $snapshotId): ?ConfigSnapshot
    {
        $this->ensureSchema();

        $row = $this->connection->query()
            ->table($this->tableName)
            ->select('id', 'created_at', 'actor_id', 'reason', 'hash', 'data')
            ->where('id', '=', $snapshotId)
            ->first();

        if ($row === null) {
            return null;
        }

        return $this->hydrateRow($row);
    }

    public function list(int $limit = 50): array
    {
        if ($limit < 0) {
            throw new ConfigException(sprintf('Snapshot list limit must be non-negative, got %d.', $limit));
        }

        if ($limit === 0) {
            return [];
        }

        $this->ensureSchema();

        $rows = $this->connection->query()
            ->table($this->tableName)
            ->select('id', 'created_at', 'actor_id', 'reason', 'hash', 'data')
            ->orderBy('created_at', 'DESC')
            ->orderBy('seq', 'DESC')
            ->limit($limit)
            ->get();

        $snapshots = [];
        foreach ($rows as $row) {
            $snapshots[] = $this->hydrateRow($row);
        }

        return $snapshots;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws ConfigException
     */
    private function hydrateRow(array $row): ConfigSnapshot
    {
        $id = $row['id'] ?? null;
        $createdAtRaw = $row['created_at'] ?? null;
        $actorId = $row['actor_id'] ?? null;
        $reason = $row['reason'] ?? null;
        $hash = $row['hash'] ?? null;
        $dataRaw = $row['data'] ?? null;

        if (
            !is_string($id)
            || !is_string($createdAtRaw)
            || !is_string($actorId)
            || !is_string($reason)
            || !is_string($hash)
            || !is_string($dataRaw)
        ) {
            throw new ConfigException('Stored snapshot row contains invalid column types.');
        }

        try {
            $createdAt = new DateTimeImmutable($createdAtRaw);
        } catch (Throwable $e) {
            throw new ConfigException(
                sprintf('Stored snapshot "%s" has invalid created_at timestamp "%s".', $id, $createdAtRaw),
                0,
                $e,
            );
        }

        $decoded = Canonicalizer::decode($dataRaw);
        $data = [];
        foreach ($decoded as $configName => $configPayload) {
            if (!is_array($configPayload)) {
                throw new ConfigException(sprintf(
                    'Stored snapshot "%s" entry "%s" must be an object/array.',
                    $id,
                    (string) $configName,
                ));
            }

            $normalizedEntry = [];
            foreach ($configPayload as $k => $v) {
                $normalizedEntry[(string) $k] = $v;
            }

            $data[(string) $configName] = $normalizedEntry;
        }

        return new ConfigSnapshot(
            id: $id,
            createdAt: $createdAt,
            actorId: $actorId,
            reason: $reason,
            hash: $hash,
            data: $data,
        );
    }
}
