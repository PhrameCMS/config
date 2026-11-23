<?php

declare(strict_types=1);

namespace PhrameCms\Config\Operation;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;

final readonly class ConfigListOperation implements OperationInterface
{
    public function __construct(
        private ConfigManager $manager,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'config.list',
            description: 'List configuration object names matching an optional prefix.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'prefix' => ['type' => 'string'],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['names', 'count'],
                'properties' => [
                    'names' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'count' => ['type' => 'integer', 'minimum' => 0],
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

        $names = $this->manager->list($prefix);

        return new OperationResult(
            data: [
                'names' => $names,
                'count' => count($names),
            ],
            dryRun: false,
            target: $prefix !== '' ? $prefix : null,
        );
    }
}
