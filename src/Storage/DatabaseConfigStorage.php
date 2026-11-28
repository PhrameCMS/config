<?php

declare(strict_types=1);

namespace PhrameCms\Config\Storage;

use DateTimeInterface;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\ConfigNameValidator;
use PhrameCms\Config\Contract\SchemaAwareConfigStorageInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use Psr\Clock\ClockInterface;

final class DatabaseConfigStorage implements SchemaAwareConfigStorageInterface
{
    public const string DEFAULT_TABLE = 'phrame_config';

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
                $table->column('name', ColumnType::String, length: 255);
                $table->column('data', ColumnType::Text);
                $table->column('hash', ColumnType::String, length: 64);
                $table->column('updated_at', ColumnType::String, length: 64);
                $table->primaryKey('name');
            });
        }

        $this->schemaEnsured = true;
    }

    public function exists(string $name): bool
    {
        ConfigNameValidator::assertValid($name);
        $this->ensureSchema();

        $row = $this->connection->query()
            ->table($this->tableName)
            ->select('name')
            ->where('name', '=', $name)
            ->first();

        return $row !== null;
    }

    public function read(string $name): ?array
    {
        ConfigNameValidator::assertValid($name);
        $this->ensureSchema();

        $row = $this->connection->query()
            ->table($this->tableName)
            ->select('data')
            ->where('name', '=', $name)
            ->first();

        if ($row === null) {
            return null;
        }

        $raw = $row['data'] ?? null;
        if (!is_string($raw)) {
            throw new ConfigException(sprintf(
                'Stored configuration "%s" has invalid data column type "%s".',
                $name,
                get_debug_type($raw),
            ));
        }

        return Canonicalizer::decode($raw);
    }

    public function write(string $name, array $data): void
    {
        $this->writeWithSchemas($name, $data, []);
    }

    public function writeWithSchemas(string $name, array $data, array $schemas): void
    {
        ConfigNameValidator::assertValid($name);
        $this->ensureSchema();

        $json = Canonicalizer::encodeWithSchemas($data, $schemas);
        $hash = hash('sha256', $json);
        $updatedAt = $this->clock->now()->format(DateTimeInterface::ATOM);

        $persist = function () use ($name, $json, $hash, $updatedAt): void {
            $existing = $this->connection->query()
                ->table($this->tableName)
                ->select('name')
                ->where('name', '=', $name)
                ->first();

            if ($existing !== null) {
                $this->connection->query()
                    ->table($this->tableName)
                    ->where('name', '=', $name)
                    ->update([
                        'data' => $json,
                        'hash' => $hash,
                        'updated_at' => $updatedAt,
                    ]);

                return;
            }

            $this->connection->query()
                ->table($this->tableName)
                    ->insert([
                        'name' => $name,
                        'data' => $json,
                        'hash' => $hash,
                        'updated_at' => $updatedAt,
                    ]);
        };

        if ($this->connection->inTransaction()) {
            $persist();
        } else {
            $this->connection->transactional($persist);
        }
    }

    public function delete(string $name): void
    {
        ConfigNameValidator::assertValid($name);
        $this->ensureSchema();

        $this->connection->query()
            ->table($this->tableName)
            ->where('name', '=', $name)
            ->delete();
    }

    public function listAll(string $prefix = ''): array
    {
        $this->ensureSchema();

        $rows = $this->connection->query()
            ->table($this->tableName)
            ->select('name')
            ->orderBy('name', 'ASC')
            ->get();

        $names = [];
        foreach ($rows as $row) {
            $name = $row['name'] ?? null;
            if (!is_string($name)) {
                throw new ConfigException(sprintf(
                    'Stored configuration row has invalid name column type "%s".',
                    get_debug_type($name),
                ));
            }

            if ($prefix === '' || str_starts_with($name, $prefix)) {
                $names[] = $name;
            }
        }

        sort($names, SORT_STRING);

        return $names;
    }

    public function readAll(string $prefix = ''): array
    {
        $this->ensureSchema();

        $rows = $this->connection->query()
            ->table($this->tableName)
            ->select('name', 'data')
            ->orderBy('name', 'ASC')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $name = $row['name'] ?? null;
            $raw = $row['data'] ?? null;

            if (!is_string($name) || !is_string($raw)) {
                throw new ConfigException('Stored configuration row contains non-string name or data.');
            }

            if ($prefix === '' || str_starts_with($name, $prefix)) {
                $result[$name] = Canonicalizer::decode($raw);
            }
        }

        ksort($result, SORT_STRING);

        return $result;
    }
}
