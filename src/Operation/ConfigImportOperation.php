<?php

declare(strict_types=1);

namespace PhrameCms\Config\Operation;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Storage\FileConfigStorage;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;

final readonly class ConfigImportOperation implements OperationInterface
{
    public function __construct(
        private ConfigManager $manager,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'config.import',
            description: 'Validate and atomically import configuration from an inline map or sync directory with dry-run support.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'configs' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'object'],
                    ],
                    'directory' => ['type' => 'string', 'minLength' => 1],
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
        $hasDirectory = array_key_exists('directory', $input);

        if ($hasConfigs && $hasDirectory) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError(
                        path: '',
                        message: 'Specify either "configs" or "directory", not both.',
                        keyword: 'oneOf',
                    ),
                ]),
            );
        }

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
        } elseif ($hasDirectory) {
            $directory = $input['directory'];
            if (!is_string($directory) || $directory === '') {
                throw new ConfigException('Input "directory" must be a non-empty string.');
            }

            $deleteMissing = (bool) ($input['delete_missing'] ?? true);
            $result = $this->manager->importFromStorage(
                source: new FileConfigStorage($directory),
                actorId: $context->actor->id(),
                dryRun: $context->dryRun,
                deleteMissing: $deleteMissing,
                prefix: $prefix,
                reason: $reason,
            );
            $target = $directory;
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
