<?php

declare(strict_types=1);

namespace PhrameCms\Config\Operation;

use PhrameCms\Config\ConfigNameValidator;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;

/**
 * @internal
 */
final class ConfigPermissionGuard
{
    /**
     * Authorizes a config operation when the actor satisfies either the coarse
     * permission (`config.<action>`) or the config-name-scoped permission
     * (`config.<name>.<action>`).
     *
     * @param array<string, mixed> $input
     *
     * @throws AuthorizationException
     */
    public static function assertAllowed(
        ?PolicyEnforcerInterface $policyEnforcer,
        ExecutionContext $context,
        string $operation,
        string $configName,
        string $action,
        array $input,
    ): void {
        if ($policyEnforcer === null) {
            return;
        }

        ConfigNameValidator::assertValid($configName);

        $coarsePermission = sprintf('config.%s', $action);
        $scopedPermission = sprintf('config.%s.%s', $configName, $action);

        $authContext = [
            'input' => $input,
            'dryRun' => $context->dryRun,
            'correlationId' => $context->correlationId,
            'config_name' => $configName,
        ];

        try {
            $policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: $operation,
                requiredPermissions: [$coarsePermission],
                context: $authContext,
            );

            return;
        } catch (AuthorizationException) {
            // Fall through to check the config-name-scoped permission.
        }

        try {
            $policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: $operation,
                requiredPermissions: [$scopedPermission],
                context: $authContext,
            );
        } catch (AuthorizationException $scopedException) {
            throw AuthorizationException::denied(
                actorId: $context->actor->id(),
                operation: $operation,
                requiredPermissions: [$coarsePermission, $scopedPermission],
                reason: sprintf('Requires either "%s" or "%s".', $coarsePermission, $scopedPermission),
                previous: $scopedException,
            );
        }
    }
}
