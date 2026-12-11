<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests\Storage;

use Closure;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use Throwable;

/**
 * Test decorator over InMemoryConnection for observing transactions, simulating
 * concurrent unique-constraint races, and injecting mid-batch failures.
 */
final class SpyDatabaseConnection implements ConnectionInterface
{
    public int $outerTransactionsStarted = 0;

    public int $outerTransactionsCommitted = 0;

    public int $outerTransactionsRolledBack = 0;

    public int $totalBeginCalls = 0;

    public int $uniqueConstraintViolationsThrown = 0;

    public int $configMutationsOutsideTransaction = 0;

    public bool $simulateNextFirstMiss = false;

    /** @var (Closure(string, string): void)|null */
    public ?Closure $beforeMutation = null;

    public function __construct(
        private readonly InMemoryConnection $inner = new InMemoryConnection(),
        private readonly string $trackedConfigTable = 'phrame_config',
    ) {}

    public function resetCounters(): void
    {
        $this->outerTransactionsStarted = 0;
        $this->outerTransactionsCommitted = 0;
        $this->outerTransactionsRolledBack = 0;
        $this->totalBeginCalls = 0;
        $this->uniqueConstraintViolationsThrown = 0;
        $this->configMutationsOutsideTransaction = 0;
    }

    public function driverName(): string
    {
        return $this->inner->driverName();
    }

    public function select(string $sql, array $params = []): array
    {
        return $this->inner->select($sql, $params);
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->inner->execute($sql, $params);
    }

    public function lastInsertId(?string $name = null): string
    {
        return $this->inner->lastInsertId($name);
    }

    public function beginTransaction(): void
    {
        $wasInTransaction = $this->inner->inTransaction();
        $this->inner->beginTransaction();
        ++$this->totalBeginCalls;

        if (!$wasInTransaction) {
            ++$this->outerTransactionsStarted;
        }
    }

    public function commit(): void
    {
        $this->inner->commit();

        if (!$this->inner->inTransaction()) {
            ++$this->outerTransactionsCommitted;
        }
    }

    public function rollback(): void
    {
        $this->inner->rollback();

        if (!$this->inner->inTransaction()) {
            ++$this->outerTransactionsRolledBack;
        }
    }

    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }

    public function transactional(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (Throwable $e) {
            if ($this->inTransaction()) {
                $this->rollback();
            }

            throw $e;
        }
    }

    public function afterCommit(callable $callback): void
    {
        $this->inner->afterCommit($callback);
    }

    public function query(): QueryBuilderInterface
    {
        return new class ($this, $this->inner->query(), $this->trackedConfigTable) implements QueryBuilderInterface {
            private string $currentTable = '';

            public function __construct(
                private readonly SpyDatabaseConnection $spy,
                private readonly QueryBuilderInterface $inner,
                private readonly string $trackedConfigTable,
            ) {}

            public function table(string $table): self
            {
                $this->currentTable = $table;
                $this->inner->table($table);

                return $this;
            }

            public function select(string ...$columns): self
            {
                $this->inner->select(...$columns);

                return $this;
            }

            public function where(string $column, string $operator, mixed $value = null): self
            {
                $this->inner->where($column, $operator, $value);

                return $this;
            }

            public function andWhere(string $column, string $operator, mixed $value = null): self
            {
                $this->inner->andWhere($column, $operator, $value);

                return $this;
            }

            public function orWhere(string $column, string $operator, mixed $value = null): self
            {
                $this->inner->orWhere($column, $operator, $value);

                return $this;
            }

            public function orderBy(string $column, string $direction = 'ASC'): self
            {
                $this->inner->orderBy($column, $direction);

                return $this;
            }

            public function limit(?int $limit): self
            {
                $this->inner->limit($limit);

                return $this;
            }

            public function offset(?int $offset): self
            {
                $this->inner->offset($offset);

                return $this;
            }

            public function get(): array
            {
                return $this->inner->get();
            }

            public function first(): ?array
            {
                if ($this->spy->simulateNextFirstMiss && $this->currentTable === $this->trackedConfigTable) {
                    $this->spy->simulateNextFirstMiss = false;

                    return null;
                }

                return $this->inner->first();
            }

            public function count(): int
            {
                return $this->inner->count();
            }

            public function insert(array $values): int
            {
                $this->recordMutation('insert');

                try {
                    return $this->inner->insert($values);
                } catch (UniqueConstraintViolationException $e) {
                    ++$this->spy->uniqueConstraintViolationsThrown;

                    throw $e;
                }
            }

            public function update(array $values): int
            {
                $this->recordMutation('update');

                return $this->inner->update($values);
            }

            public function delete(): int
            {
                $this->recordMutation('delete');

                return $this->inner->delete();
            }

            private function recordMutation(string $operation): void
            {
                if ($this->currentTable === $this->trackedConfigTable && !$this->spy->inTransaction()) {
                    ++$this->spy->configMutationsOutsideTransaction;
                }

                if ($this->spy->beforeMutation !== null) {
                    ($this->spy->beforeMutation)($operation, $this->currentTable);
                }
            }
        };
    }

    public function schema(): SchemaBuilderInterface
    {
        return $this->inner->schema();
    }
}
