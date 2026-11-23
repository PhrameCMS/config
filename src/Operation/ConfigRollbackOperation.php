<?php

declare(strict_types=1);

namespace PhrameCms\Config\Operation;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;

final readonly class ConfigRollbackOperation implements OperationInterface
{
    public function __construct(
        private ConfigManager $manager,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'config.rollback',
            description: 'Roll back active configuration to an immutable snapshot after recording a pre-rollback snapshot.',
            inputSchema: [
                'type' => 'object',
                'required' => ['snapshot_id'],
                'properties' => [
                    'snapshot_id' => ['type' => 'string', 'minLength' => 1],
                    'reason' => ['type' => 'string'],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['snapshot_id', 'pre_rollback_snapshot_id', 'changed', 'diff'],
                'properties' => [
                    'snapshot_id' => ['type' => 'string'],
                    'pre_rollback_snapshot_id' => ['type' => ['string', 'null']],
                    'changed' => ['type' => 'boolean'],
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
        $snapshotId = $input['snapshot_id'] ?? null;
        $reason = $input['reason'] ?? null;

        if (!is_string($snapshotId) || $snapshotId === '') {
            throw new ConfigException('Input "snapshot_id" must be a non-empty string.');
        }

        if ($reason !== null && !is_string($reason)) {
            throw new ConfigException('Input "reason" must be a string when provided.');
        }

        $result = $this->manager->rollback(
            snapshotId: $snapshotId,
            actorId: $context->actor->id(),
            dryRun: $context->dryRun,
            reason: $reason,
        );

        $diffArray = $result->diff->toArray();

        return new OperationResult(
            data: [
                'snapshot_id' => $snapshotId,
                'pre_rollback_snapshot_id' => $result->snapshotId,
                'changed' => !$result->diff->isEmpty(),
                'diff' => $diffArray,
            ],
            dryRun: $result->dryRun,
            diff: $diffArray,
            target: $snapshotId,
            beforeHash: $result->beforeHash,
            afterHash: $result->afterHash,
        );
    }
}
