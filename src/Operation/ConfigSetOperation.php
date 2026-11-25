<?php

declare(strict_types=1);

namespace PhrameCms\Config\Operation;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;

final readonly class ConfigSetOperation implements OperationInterface
{
    public function __construct(
        private ConfigManager $manager,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'config.set',
            description: 'Validate and write a configuration object with automatic snapshot creation and dry-run support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['name', 'data'],
                'properties' => [
                    'name' => [
                        'type' => 'string',
                        'pattern' => ConfigOperationSchemas::CONFIG_NAME_PATTERN,
                    ],
                    'data' => ['type' => 'object'],
                    'reason' => ['type' => 'string'],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['name', 'changed', 'snapshot_id', 'diff'],
                'properties' => [
                    'name' => ['type' => 'string'],
                    'changed' => ['type' => 'boolean'],
                    'snapshot_id' => ['type' => ['string', 'null']],
                    'diff' => ConfigOperationSchemas::diffSchema(),
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [],
            mutatesState: true,
            supportsDryRun: true,
            discoveryPermissionPatterns: ['config.write', 'config.*.write'],
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $name = $input['name'] ?? null;
        $rawData = $input['data'] ?? null;
        $reason = $input['reason'] ?? null;

        if (!is_string($name)) {
            throw new ConfigException('Input "name" must be a string.');
        }

        if (!is_array($rawData)) {
            throw new ConfigException('Input "data" must be an object/array.');
        }

        if ($reason !== null && !is_string($reason)) {
            throw new ConfigException('Input "reason" must be a string when provided.');
        }

        ConfigPermissionGuard::assertAllowed(
            policyEnforcer: $this->policyEnforcer,
            context: $context,
            operation: 'config.set',
            configName: $name,
            action: 'write',
            input: $input,
        );

        $result = $this->manager->set(
            name: $name,
            data: ConfigOperationSchemas::normalizeObject($rawData),
            actorId: $context->actor->id(),
            dryRun: $context->dryRun,
            reason: $reason,
        );

        $diffArray = $result->diff->toArray();

        return new OperationResult(
            data: [
                'name' => $name,
                'changed' => !$result->diff->isEmpty(),
                'snapshot_id' => $result->snapshotId,
                'diff' => $diffArray,
            ],
            dryRun: $result->dryRun,
            diff: $diffArray,
            target: $name,
            beforeHash: $result->beforeHash,
            afterHash: $result->afterHash,
        );
    }
}
