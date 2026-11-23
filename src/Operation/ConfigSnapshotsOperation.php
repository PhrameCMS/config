<?php

declare(strict_types=1);

namespace PhrameCms\Config\Operation;

use DateTimeInterface;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigSnapshot;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;

final readonly class ConfigSnapshotsOperation implements OperationInterface
{
    public function __construct(
        private ConfigManager $manager,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'config.snapshots',
            description: 'List immutable configuration snapshots ordered newest-first.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['count', 'snapshots'],
                'properties' => [
                    'count' => ['type' => 'integer', 'minimum' => 0],
                    'snapshots' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'required' => ['id', 'created_at', 'actor_id', 'reason', 'hash', 'config_count'],
                            'properties' => [
                                'id' => ['type' => 'string'],
                                'created_at' => ['type' => 'string'],
                                'actor_id' => ['type' => 'string'],
                                'reason' => ['type' => 'string'],
                                'hash' => ['type' => 'string'],
                                'config_count' => ['type' => 'integer', 'minimum' => 0],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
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
        $limit = $input['limit'] ?? 50;
        if (!is_int($limit)) {
            throw new ConfigException('Input "limit" must be an integer.');
        }

        $snapshots = $this->manager->snapshots($limit);
        $serialized = array_map(
            static fn(ConfigSnapshot $snapshot): array => [
                'id' => $snapshot->id,
                'created_at' => $snapshot->createdAt->format(DateTimeInterface::ATOM),
                'actor_id' => $snapshot->actorId,
                'reason' => $snapshot->reason,
                'hash' => $snapshot->hash,
                'config_count' => count($snapshot->data),
            ],
            $snapshots,
        );

        return new OperationResult(
            data: [
                'count' => count($serialized),
                'snapshots' => $serialized,
            ],
            dryRun: false,
        );
    }
}
