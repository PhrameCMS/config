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

final readonly class ConfigDiffOperation implements OperationInterface
{
    public function __construct(
        private ConfigManager $manager,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'config.diff',
            description: 'Compute configuration diff between active storage and a sync directory, inline config map, or snapshot.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'prefix' => ['type' => 'string'],
                    'directory' => ['type' => 'string', 'minLength' => 1],
                    'configs' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'object'],
                    ],
                    'snapshot_id' => ['type' => 'string', 'minLength' => 1],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['empty', 'diff'],
                'properties' => [
                    'empty' => ['type' => 'boolean'],
                    'diff' => ConfigOperationSchemas::diffSchema(),
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: ['config.read'],
            mutatesState: false,
            supportsDryRun: false,
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $prefix = $input['prefix'] ?? '';
        if (!is_string($prefix)) {
            throw new ConfigException('Input "prefix" must be a string.');
        }

        $hasConfigs = array_key_exists('configs', $input);
        $hasDirectory = array_key_exists('directory', $input);
        $hasSnapshotId = array_key_exists('snapshot_id', $input);

        $sourceCount = ($hasConfigs ? 1 : 0) + ($hasDirectory ? 1 : 0) + ($hasSnapshotId ? 1 : 0);
        if ($sourceCount > 1) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError(
                        path: '',
                        message: 'Specify at most one of "configs", "directory", or "snapshot_id".',
                        keyword: 'oneOf',
                    ),
                ]),
            );
        }

        if ($hasConfigs) {
            $rawConfigs = $input['configs'];
            if (!is_array($rawConfigs)) {
                throw new ConfigException('Input "configs" must be an object/array.');
            }

            $diff = $this->manager->diff(
                target: ConfigOperationSchemas::normalizeConfigMap($rawConfigs),
                prefix: $prefix,
            );
            $target = 'inline';
        } elseif ($hasDirectory) {
            $directory = $input['directory'];
            if (!is_string($directory) || $directory === '') {
                throw new ConfigException('Input "directory" must be a non-empty string.');
            }

            $diff = $this->manager->diffWithSync(new FileConfigStorage($directory), $prefix);
            $target = $directory;
        } elseif ($hasSnapshotId) {
            $snapshotId = $input['snapshot_id'];
            if (!is_string($snapshotId) || $snapshotId === '') {
                throw new ConfigException('Input "snapshot_id" must be a non-empty string.');
            }

            $diff = $this->manager->diffWithSnapshot($snapshotId, $prefix);
            $target = $snapshotId;
        } else {
            $diff = $this->manager->diffWithSync(null, $prefix);
            $target = 'sync';
        }

        $diffArray = $diff->toArray();

        return new OperationResult(
            data: [
                'empty' => $diff->isEmpty(),
                'diff' => $diffArray,
            ],
            dryRun: false,
            diff: $diffArray,
            target: $target,
        );
    }
}
