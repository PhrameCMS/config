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

final readonly class ConfigDeleteOperation implements OperationInterface
{
    public function __construct(
        private ConfigManager $manager,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'config.delete',
            description: 'Delete a configuration object with automatic snapshot creation and dry-run support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['name'],
                'properties' => [
                    'name' => [
                        'type' => 'string',
                        'pattern' => ConfigOperationSchemas::CONFIG_NAME_PATTERN,
                    ],
                    'reason' => ['type' => 'string'],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['name', 'deleted', 'snapshot_id', 'diff'],
                'properties' => [
                    'name' => ['type' => 'string'],
                    'deleted' => ['type' => 'boolean'],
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
        $reason = $input['reason'] ?? null;

        if (!is_string($name)) {
            throw new ConfigException('Input "name" must be a string.');
        }

        if ($reason !== null && !is_string($reason)) {
            throw new ConfigException('Input "reason" must be a string when provided.');
        }

        ConfigPermissionGuard::assertAllowed(
            policyEnforcer: $this->policyEnforcer,
            context: $context,
            operation: 'config.delete',
            configName: $name,
            action: 'write',
            input: $input,
        );

        $result = $this->manager->delete(
            name: $name,
            actorId: $context->actor->id(),
            dryRun: $context->dryRun,
            reason: $reason,
        );

        $diffArray = $result->diff->toArray();

        return new OperationResult(
            data: [
                'name' => $name,
                'deleted' => !$result->diff->isEmpty(),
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
