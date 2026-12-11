<?php

declare(strict_types=1);

namespace PhrameCms\Config\Operation;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;

final readonly class ConfigImportOperation implements OperationInterface
{
    public function __construct(
        private ConfigManager $manager,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'config.import',
            description: 'Validate and atomically import configuration from an inline map or configured sync storage with dry-run support.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'configs' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'object'],
                    ],
                    'prefix' => ['type' => 'string'],
                    'delete_missing' => ['type' => 'boolean'],
                    'reason' => ['type' => 'string'],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['changed', 'snapshot_id', 'diff'],
                'properties' => [
                    'changed' => ['type' => 'boolean'],
                    'snapshot_id' => ['type' => ['string', 'null']],
                    'diff' => ConfigOperationSchemas::diffSchema(),
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: ['config.import'],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $prefix = $input['prefix'] ?? '';
        $reason = $input['reason'] ?? null;

        if (!is_string($prefix)) {
            throw new ConfigException('Input "prefix" must be a string.');
        }

        if ($reason !== null && !is_string($reason)) {
            throw new ConfigException('Input "reason" must be a string when provided.');
        }

        $hasConfigs = array_key_exists('configs', $input);

        if (array_key_exists('delete_missing', $input) && !is_bool($input['delete_missing'])) {
            throw new ConfigException('Input "delete_missing" must be a boolean.');
        }

        if ($hasConfigs) {
            $rawConfigs = $input['configs'];
            if (!is_array($rawConfigs)) {
                throw new ConfigException('Input "configs" must be an object/array.');
            }

            $deleteMissing = (bool) ($input['delete_missing'] ?? false);
            $result = $this->manager->import(
                configs: ConfigOperationSchemas::normalizeConfigMap($rawConfigs),
                actorId: $context->actor->id(),
                dryRun: $context->dryRun,
                deleteMissing: $deleteMissing,
                prefix: $prefix,
                reason: $reason,
            );
            $target = 'inline';
        } else {
            $deleteMissing = (bool) ($input['delete_missing'] ?? true);
            $result = $this->manager->importFromStorage(
                source: null,
                actorId: $context->actor->id(),
                dryRun: $context->dryRun,
                deleteMissing: $deleteMissing,
                prefix: $prefix,
                reason: $reason,
            );
            $target = 'sync';
        }

        $diffArray = $result->diff->toArray();

        return new OperationResult(
            data: [
                'changed' => !$result->diff->isEmpty(),
                'snapshot_id' => $result->snapshotId,
                'diff' => $diffArray,
            ],
            dryRun: $result->dryRun,
            diff: $diffArray,
            target: $target,
            beforeHash: $result->beforeHash,
            afterHash: $result->afterHash,
        );
    }
}
