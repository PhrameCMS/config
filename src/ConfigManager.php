<?php

declare(strict_types=1);

namespace PhrameCms\Config;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SchemaAwareConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Contract\TransactionalConfigStorageInterface;
use PhrameCms\Config\Event\ConfigChangedEvent;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Config\Exception\InvalidConfigNameException;
use PhrameCms\Config\Exception\SnapshotNotFoundException;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Schema\ValidationError;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final class ConfigManager
{
    public const string LOG_CHANNEL = 'config';

    private readonly SchemaRegistry $schemaRegistry;

    /**
     * @param iterable<ConfigSchemaProviderInterface> $schemaProviders
     */
    public function __construct(
        private readonly ConfigStorageInterface $storage,
        private readonly SnapshotStoreInterface $snapshotStore,
        private readonly SchemaValidatorInterface $schemaValidator,
        iterable $schemaProviders = [],
        private readonly ConfigDiffer $differ = new ConfigDiffer(),
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly ?ConfigStorageInterface $syncStorage = null,
        private readonly ?LoggerChannelFactoryInterface $loggerFactory = null,
    ) {
        $this->schemaRegistry = new SchemaRegistry($schemaProviders);
    }

    public function hasSyncStorage(): bool
    {
        return $this->syncStorage !== null;
    }

    /**
     * @return list<string>
     */
    public function list(string $prefix = ''): array
    {
        return $this->storage->listAll($prefix);
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws InvalidConfigNameException
     */
    public function get(string $name): ?array
    {
        ConfigNameValidator::assertValid($name);

        return $this->storage->read($name);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function readAll(string $prefix = ''): array
    {
        return $this->storage->readAll($prefix);
    }

    /**
     * Validates a configuration object name and payload against all most-specific matching schema providers.
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidConfigNameException
     * @throws ConfigValidationException
     */
    public function validate(string $name, array $data): void
    {
        ConfigNameValidator::assertValid($name);

        $providers = $this->schemaRegistry->matchingProviders($name);
        foreach ($providers as $provider) {
            $result = $this->schemaValidator->validate($data, $provider->schema());
            if (!$result->isValid()) {
                throw ConfigValidationException::fromResult($name, $result);
            }
        }
    }

    /**
     * Computes the deterministic SHA-256 hex digest for a configuration object using its matching schemas.
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidConfigNameException
     * @throws ConfigException
     */
    public function hash(string $name, array $data): string
    {
        ConfigNameValidator::assertValid($name);

        return Canonicalizer::hashWithSchemas($data, $this->schemaRegistry->schemasFor($name));
    }

    /**
     * @param array<string, array<string, mixed>> $target
     *
     * @throws InvalidConfigNameException
     */
    public function diff(array $target, string $prefix = ''): ConfigDiff
    {
        $canonicalTarget = [];
        foreach ($target as $name => $data) {
            ConfigNameValidator::assertValid($name);
            if ($prefix !== '' && !str_starts_with($name, $prefix)) {
                continue;
            }
            $canonicalTarget[$name] = Canonicalizer::canonicalizeObject($data);
        }

        return $this->differ->diff($this->storage->readAll($prefix), $canonicalTarget);
    }

    /**
     * @throws ConfigException
     */
    public function diffWithSync(?ConfigStorageInterface $syncStorage = null, string $prefix = ''): ConfigDiff
    {
        $resolvedSync = $syncStorage ?? $this->syncStorage;
        if ($resolvedSync === null) {
            throw new ConfigException('No sync storage configured or provided for diff.');
        }

        return $this->differ->diff(
            $this->storage->readAll($prefix),
            $resolvedSync->readAll($prefix),
        );
    }

    /**
     * @throws SnapshotNotFoundException
     */
    public function diffWithSnapshot(string $snapshotId, string $prefix = ''): ConfigDiff
    {
        $snapshot = $this->snapshotStore->get($snapshotId);
        if ($snapshot === null) {
            throw SnapshotNotFoundException::forId($snapshotId);
        }

        $target = [];
        foreach ($snapshot->data as $name => $data) {
            if ($prefix === '' || str_starts_with($name, $prefix)) {
                $target[$name] = $data;
            }
        }

        return $this->differ->diff($this->storage->readAll($prefix), $target);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws InvalidConfigNameException
     * @throws ConfigValidationException
     * @throws ConfigException
     */
    public function set(
        string $name,
        array $data,
        string $actorId = 'system',
        bool $dryRun = false,
        ?string $reason = null,
    ): ConfigMutationResult {
        $this->validate($name, $data);

        $before = $this->storage->read($name);
        $canonicalAfter = Canonicalizer::canonicalizeObject($data);

        $diff = $this->differ->diff(
            $before !== null ? [$name => $before] : [],
            [$name => $canonicalAfter],
        );

        $beforeHash = $before !== null ? $this->hash($name, $before) : null;
        $afterHash = $this->hash($name, $canonicalAfter);

        if ($dryRun || $diff->isEmpty()) {
            return new ConfigMutationResult(
                diff: $diff,
                dryRun: $dryRun,
                snapshotId: null,
                beforeHash: $beforeHash,
                afterHash: $afterHash,
            );
        }

        $snapshot = $this->snapshotStore->create(
            $this->storage->readAll(),
            $actorId,
            $reason ?? sprintf('Before config.set "%s"', $name),
        );

        $this->writeToStorage($this->storage, $name, $canonicalAfter);

        $this->dispatchChangedEvent('set', $diff, $actorId, $snapshot->id);

        return new ConfigMutationResult(
            diff: $diff,
            dryRun: false,
            snapshotId: $snapshot->id,
            beforeHash: $beforeHash,
            afterHash: $afterHash,
        );
    }

    /**
     * @throws InvalidConfigNameException
     * @throws ConfigException
     */
    public function delete(
        string $name,
        string $actorId = 'system',
        bool $dryRun = false,
        ?string $reason = null,
    ): ConfigMutationResult {
        ConfigNameValidator::assertValid($name);

        $before = $this->storage->read($name);
        $diff = $this->differ->diff(
            $before !== null ? [$name => $before] : [],
            [],
        );

        $beforeHash = $before !== null ? $this->hash($name, $before) : null;

        if ($dryRun || $diff->isEmpty()) {
            return new ConfigMutationResult(
                diff: $diff,
                dryRun: $dryRun,
                snapshotId: null,
                beforeHash: $beforeHash,
                afterHash: null,
            );
        }

        $snapshot = $this->snapshotStore->create(
            $this->storage->readAll(),
            $actorId,
            $reason ?? sprintf('Before config.delete "%s"', $name),
        );

        $this->storage->delete($name);

        $this->dispatchChangedEvent('delete', $diff, $actorId, $snapshot->id);

        return new ConfigMutationResult(
            diff: $diff,
            dryRun: false,
            snapshotId: $snapshot->id,
            beforeHash: $beforeHash,
            afterHash: null,
        );
    }

    /**
     * Validates all incoming configurations before performing any snapshot or storage write.
     *
     * @param array<string, array<string, mixed>> $configs
     *
     * @throws InvalidConfigNameException
     * @throws ConfigValidationException
     * @throws ConfigException
     */
    public function import(
        array $configs,
        string $actorId = 'system',
        bool $dryRun = false,
        bool $deleteMissing = false,
        string $prefix = '',
        ?string $reason = null,
    ): ConfigMutationResult {
        /** @var array<string, array<string, mixed>> $canonicalIncoming */
        $canonicalIncoming = [];

        foreach ($configs as $name => $data) {
            if ($prefix !== '' && !str_starts_with($name, $prefix)) {
                throw new ConfigException(sprintf(
                    'Configuration "%s" does not match import prefix "%s".',
                    $name,
                    $prefix,
                ));
            }

            try {
                $this->validate($name, $data);
            } catch (ConfigValidationException $e) {
                $this->logSchemaValidationMismatch($name, $e, $dryRun);

                throw $e;
            }

            $canonicalIncoming[$name] = Canonicalizer::canonicalizeObject($data);
        }

        ksort($canonicalIncoming, SORT_STRING);

        $snapshotId = null;
        $failedConfigName = null;

        try {
            $fullBefore = $this->storage->readAll();
            $scopedBefore = $prefix === ''
                ? $fullBefore
                : array_filter(
                    $fullBefore,
                    static fn(string $name): bool => str_starts_with($name, $prefix),
                    ARRAY_FILTER_USE_KEY,
                );

            $scopedAfter = $deleteMissing
                ? $canonicalIncoming
                : array_merge($scopedBefore, $canonicalIncoming);
            ksort($scopedAfter, SORT_STRING);

            $diff = $this->differ->diff($scopedBefore, $scopedAfter);
            $fullAfter = $this->applyDiffToMap($fullBefore, $diff);

            $beforeHash = Canonicalizer::hash($fullBefore);
            $afterHash = Canonicalizer::hash($fullAfter);

            if ($dryRun || $diff->isEmpty()) {
                return new ConfigMutationResult(
                    diff: $diff,
                    dryRun: $dryRun,
                    snapshotId: null,
                    beforeHash: $beforeHash,
                    afterHash: $afterHash,
                );
            }

            $snapshot = $this->snapshotStore->create(
                $fullBefore,
                $actorId,
                $reason ?? 'Before config.import',
            );
            $snapshotId = $snapshot->id;

            $this->applyDiffAtomically($this->storage, $diff, $failedConfigName);
        } catch (Throwable $e) {
            $context = [
                'exception' => $e,
                'prefix' => $prefix,
                'dry_run' => $dryRun,
            ];

            if ($snapshotId !== null) {
                $context['snapshot_id'] = $snapshotId;
            }

            if ($failedConfigName !== null) {
                $context['config_name'] = $failedConfigName;
            }

            $this->logger()?->error('Config import failed.', $context);

            throw $e;
        }

        $this->dispatchChangedEvent('import', $diff, $actorId, $snapshot->id);

        return new ConfigMutationResult(
            diff: $diff,
            dryRun: false,
            snapshotId: $snapshot->id,
            beforeHash: $beforeHash,
            afterHash: $afterHash,
        );
    }

    /**
     * @throws ConfigException
     * @throws ConfigValidationException
     * @throws InvalidConfigNameException
     */
    public function importFromStorage(
        ?ConfigStorageInterface $source = null,
        string $actorId = 'system',
        bool $dryRun = false,
        bool $deleteMissing = true,
        string $prefix = '',
        ?string $reason = null,
    ): ConfigMutationResult {
        $resolvedSource = $source ?? $this->syncStorage;
        if ($resolvedSource === null) {
            throw new ConfigException('No sync storage configured or provided for import.');
        }

        try {
            $configs = $resolvedSource->readAll($prefix);
        } catch (Throwable $e) {
            $this->logger()?->error('Config import failed while reading sync storage.', [
                'exception' => $e,
                'prefix' => $prefix,
                'dry_run' => $dryRun,
            ]);

            throw $e;
        }

        return $this->import(
            configs: $configs,
            actorId: $actorId,
            dryRun: $dryRun,
            deleteMissing: $deleteMissing,
            prefix: $prefix,
            reason: $reason,
        );
    }

    /**
     * @throws ConfigException
     */
    public function export(
        ?ConfigStorageInterface $target = null,
        bool $dryRun = false,
        bool $deleteExtra = true,
        string $prefix = '',
    ): ConfigExportResult {
        $activeAll = $this->storage->readAll($prefix);
        $resolvedTarget = $target ?? $this->syncStorage;

        if ($resolvedTarget === null) {
            return new ConfigExportResult(
                diff: $this->differ->diff([], $activeAll),
                dryRun: $dryRun,
                configs: $activeAll,
                beforeHash: null,
                afterHash: Canonicalizer::hash($activeAll),
            );
        }

        $existingTarget = $resolvedTarget->readAll($prefix);
        $targetAfter = $deleteExtra ? $activeAll : array_merge($existingTarget, $activeAll);
        ksort($targetAfter, SORT_STRING);

        $diff = $this->differ->diff($existingTarget, $targetAfter);
        $beforeHash = Canonicalizer::hash($existingTarget);
        $afterHash = Canonicalizer::hash($targetAfter);

        if (!$dryRun && !$diff->isEmpty()) {
            $this->applyDiffAtomically($resolvedTarget, $diff);
        }

        return new ConfigExportResult(
            diff: $diff,
            dryRun: $dryRun,
            configs: $activeAll,
            beforeHash: $beforeHash,
            afterHash: $afterHash,
        );
    }

    /**
     * @return list<ConfigSnapshot>
     */
    public function snapshots(int $limit = 50): array
    {
        return $this->snapshotStore->list($limit);
    }

    public function getSnapshot(string $snapshotId): ?ConfigSnapshot
    {
        return $this->snapshotStore->get($snapshotId);
    }

    /**
     * Restores exact state from the target snapshot after creating a reversible pre-rollback snapshot.
     *
     * @throws SnapshotNotFoundException
     * @throws ConfigException
     */
    public function rollback(
        string $snapshotId,
        string $actorId = 'system',
        bool $dryRun = false,
        ?string $reason = null,
    ): ConfigMutationResult {
        $preRollbackSnapshotId = null;
        $failedConfigName = null;

        try {
            $snapshot = $this->snapshotStore->get($snapshotId);
            if ($snapshot === null) {
                throw SnapshotNotFoundException::forId($snapshotId);
            }

            $currentAll = $this->storage->readAll();
            $targetAll = [];
            foreach ($snapshot->data as $name => $data) {
                $targetAll[$name] = Canonicalizer::canonicalizeObject($data);
            }
            ksort($targetAll, SORT_STRING);

            $diff = $this->differ->diff($currentAll, $targetAll);
            $beforeHash = Canonicalizer::hash($currentAll);
            $afterHash = Canonicalizer::hash($targetAll);

            if ($dryRun || $diff->isEmpty()) {
                return new ConfigMutationResult(
                    diff: $diff,
                    dryRun: $dryRun,
                    snapshotId: null,
                    beforeHash: $beforeHash,
                    afterHash: $afterHash,
                );
            }

            $preRollbackSnapshot = $this->snapshotStore->create(
                $currentAll,
                $actorId,
                $reason ?? sprintf('Pre-rollback snapshot before restoring "%s"', $snapshotId),
            );
            $preRollbackSnapshotId = $preRollbackSnapshot->id;

            $this->applyDiffAtomically($this->storage, $diff, $failedConfigName);
        } catch (SnapshotNotFoundException $e) {
            throw $e;
        } catch (Throwable $e) {
            $context = [
                'exception' => $e,
                'snapshot_id' => $snapshotId,
                'dry_run' => $dryRun,
            ];

            if ($preRollbackSnapshotId !== null) {
                $context['pre_rollback_snapshot_id'] = $preRollbackSnapshotId;
            }

            if ($failedConfigName !== null) {
                $context['config_name'] = $failedConfigName;
            }

            $this->logger()?->error('Config rollback to snapshot "{snapshot_id}" failed.', $context);

            throw $e;
        }

        $this->dispatchChangedEvent('rollback', $diff, $actorId, $preRollbackSnapshot->id);

        return new ConfigMutationResult(
            diff: $diff,
            dryRun: false,
            snapshotId: $preRollbackSnapshot->id,
            beforeHash: $beforeHash,
            afterHash: $afterHash,
        );
    }

    /**
     * @param array<string, array<string, mixed>> $base
     *
     * @return array<string, array<string, mixed>>
     */
    private function applyDiffToMap(array $base, ConfigDiff $diff): array
    {
        $result = $base;

        foreach ($diff->deleted as $change) {
            unset($result[$change->name]);
        }

        foreach ($diff->created as $change) {
            if ($change->after !== null) {
                $result[$change->name] = $change->after;
            }
        }

        foreach ($diff->updated as $change) {
            if ($change->after !== null) {
                $result[$change->name] = $change->after;
            }
        }

        ksort($result, SORT_STRING);

        return $result;
    }

    /**
     * @param-out string|null $failedConfigName
     */
    private function applyDiffAtomically(
        ConfigStorageInterface $storage,
        ConfigDiff $diff,
        ?string &$failedConfigName = null,
    ): void {
        if ($storage instanceof TransactionalConfigStorageInterface) {
            $storage->transactional(function () use ($storage, $diff, &$failedConfigName): void {
                foreach ([...$diff->created, ...$diff->updated] as $change) {
                    if ($change->after !== null) {
                        $failedConfigName = $change->name;
                        $this->writeToStorage($storage, $change->name, $change->after);
                    }
                }

                foreach ($diff->deleted as $change) {
                    $failedConfigName = $change->name;
                    $storage->delete($change->name);
                }

                $failedConfigName = null;
            });

            return;
        }

        $appliedCreated = [];
        $appliedUpdated = [];
        $appliedDeleted = [];

        try {
            foreach ($diff->created as $change) {
                if ($change->after === null) {
                    continue;
                }

                $failedConfigName = $change->name;
                $this->writeToStorage($storage, $change->name, $change->after);
                $appliedCreated[] = $change;
            }

            foreach ($diff->updated as $change) {
                if ($change->after === null) {
                    continue;
                }

                $failedConfigName = $change->name;
                $this->writeToStorage($storage, $change->name, $change->after);
                $appliedUpdated[] = $change;
            }

            foreach ($diff->deleted as $change) {
                $failedConfigName = $change->name;
                $storage->delete($change->name);
                $appliedDeleted[] = $change;
            }
        } catch (Throwable $e) {
            foreach ($appliedCreated as $change) {
                try {
                    $storage->delete($change->name);
                } catch (Throwable) {
                }
            }

            foreach ($appliedUpdated as $change) {
                if ($change->before !== null) {
                    try {
                        $this->writeToStorage($storage, $change->name, $change->before);
                    } catch (Throwable) {
                    }
                }
            }

            foreach ($appliedDeleted as $change) {
                if ($change->before !== null) {
                    try {
                        $this->writeToStorage($storage, $change->name, $change->before);
                    } catch (Throwable) {
                    }
                }
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeToStorage(ConfigStorageInterface $storage, string $name, array $data): void
    {
        if ($storage instanceof SchemaAwareConfigStorageInterface) {
            $storage->writeWithSchemas($name, $data, $this->schemaRegistry->schemasFor($name));

            return;
        }

        $storage->write($name, $data);
    }

    private function dispatchChangedEvent(
        string $operation,
        ConfigDiff $diff,
        string $actorId,
        string $snapshotId,
    ): void {
        if ($this->eventDispatcher === null) {
            return;
        }

        $this->eventDispatcher->dispatch(new ConfigChangedEvent(
            operation: $operation,
            diff: $diff,
            actorId: $actorId,
            snapshotId: $snapshotId,
            occurredAt: $this->clock->now(),
        ));
    }

    private function logger(): ?LoggerInterface
    {
        return $this->loggerFactory?->channel(self::LOG_CHANNEL);
    }

    private function logSchemaValidationMismatch(
        string $configName,
        ConfigValidationException $exception,
        bool $dryRun,
    ): void {
        $logger = $this->logger();
        if ($logger === null) {
            return;
        }

        $errors = $exception->validationResult()->errors;
        $summary = array_map(
            static fn(ValidationError $error): array => $error->toArray(),
            $errors,
        );

        $logger->warning('Config schema validation mismatch during import for "{config_name}".', [
            'config_name' => $configName,
            'error_count' => count($errors),
            'errors' => $summary,
            'dry_run' => $dryRun,
        ]);
    }
}
