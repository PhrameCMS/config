<?php

declare(strict_types=1);

namespace PhrameCms\Config\Operation;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;

final readonly class ConfigExportOperation implements OperationInterface
{
    public function __construct(
        private ConfigManager $manager,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'config.export',
            description: 'Export active configuration deterministically to configured sync storage or return canonical config map.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'prefix' => ['type' => 'string'],
                    'delete_extra' => ['type' => 'boolean'],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['count', 'configs', 'diff'],
                'properties' => [
                    'count' => ['type' => 'integer', 'minimum' => 0],
                    'configs' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'object'],
                    ],
                    'diff' => ConfigOperationSchemas::diffSchema(),
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: ['config.export'],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $prefix = $input['prefix'] ?? '';
        $deleteExtra = $input['delete_extra'] ?? true;

        if (!is_string($prefix)) {
            throw new ConfigException('Input "prefix" must be a string.');
        }

        if (!is_bool($deleteExtra)) {
            throw new ConfigException('Input "delete_extra" must be a boolean.');
        }

        $exportResult = $this->manager->export(
            target: null,
            dryRun: $context->dryRun,
            deleteExtra: $deleteExtra,
            prefix: $prefix,
        );

        $diffArray = $exportResult->diff->toArray();

        return new OperationResult(
            data: [
                'count' => count($exportResult->configs),
                'configs' => $exportResult->configs,
                'diff' => $diffArray,
            ],
            dryRun: $exportResult->dryRun,
            diff: $diffArray,
            target: $this->manager->hasSyncStorage() ? 'sync' : null,
            beforeHash: $exportResult->beforeHash,
            afterHash: $exportResult->afterHash,
        );
    }
}
