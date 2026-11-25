<?php

declare(strict_types=1);

namespace PhrameCms\Config\Operation;

use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;

final readonly class ConfigGetOperation implements OperationInterface
{
    public function __construct(
        private ConfigManager $manager,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'config.get',
            description: 'Read a single configuration object by name.',
            inputSchema: [
                'type' => 'object',
                'required' => ['name'],
                'properties' => [
                    'name' => [
                        'type' => 'string',
                        'pattern' => ConfigOperationSchemas::CONFIG_NAME_PATTERN,
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['name', 'exists', 'data', 'hash'],
                'properties' => [
                    'name' => ['type' => 'string'],
                    'exists' => ['type' => 'boolean'],
                    'data' => ['type' => ['object', 'null']],
                    'hash' => ['type' => ['string', 'null']],
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [],
            mutatesState: false,
            supportsDryRun: false,
            discoveryPermissionPatterns: ['config.read', 'config.*.read'],
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $name = $input['name'] ?? null;
        if (!is_string($name)) {
            throw new ConfigException('Input "name" must be a string.');
        }

        ConfigPermissionGuard::assertAllowed(
            policyEnforcer: $this->policyEnforcer,
            context: $context,
            operation: 'config.get',
            configName: $name,
            action: 'read',
            input: $input,
        );

        $data = $this->manager->get($name);
        if ($data === null) {
            return new OperationResult(
                data: [
                    'name' => $name,
                    'exists' => false,
                    'data' => null,
                    'hash' => null,
                ],
                dryRun: false,
                target: $name,
            );
        }

        $hash = Canonicalizer::hash($data);

        return new OperationResult(
            data: [
                'name' => $name,
                'exists' => true,
                'data' => $data,
                'hash' => $hash,
            ],
            dryRun: false,
            target: $name,
            afterHash: $hash,
        );
    }
}
