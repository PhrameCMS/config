<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests\Operation;

use ArgumentCountError;
use ArrayObject;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigDiffer;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\InvalidConfigNameException;
use PhrameCms\Config\Operation\ConfigDeleteOperation;
use PhrameCms\Config\Operation\ConfigGetOperation;
use PhrameCms\Config\Operation\ConfigSetOperation;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionNamedType;
use stdClass;
use TypeError;

final class ScopedConfigPermissionsTest extends TestCase
{
    public function testScopedOperationsDeclareDiscoveryPermissionPatterns(): void
    {
        $manager = $this->createManager(new InMemoryConfigStorage());
        $enforcer = $this->wildcardPolicyEnforcer();

        $getMetadata = (new ConfigGetOperation($manager, $enforcer))->metadata();
        self::assertSame([], $getMetadata->requiredPermissions);
        self::assertSame(['config.read', 'config.*.read'], $getMetadata->discoveryPermissionPatterns);

        $setMetadata = (new ConfigSetOperation($manager, $enforcer))->metadata();
        self::assertSame([], $setMetadata->requiredPermissions);
        self::assertSame(['config.write', 'config.*.write'], $setMetadata->discoveryPermissionPatterns);

        $deleteMetadata = (new ConfigDeleteOperation($manager, $enforcer))->metadata();
        self::assertSame([], $deleteMetadata->requiredPermissions);
        self::assertSame(['config.write', 'config.*.write'], $deleteMetadata->discoveryPermissionPatterns);
    }

    public function testConfigGetOperationEnforcesCoarseExactAndWildcardPermissions(): void
    {
        $inner = new InMemoryConfigStorage();
        $inner->write('admin.settings', ['theme' => 'dark']);
        $inner->write('admin.theme.colors', ['primary' => '#000']);
        $inner->write('system.site', ['name' => 'PhrameCMS']);
        $inner->write('entity.bundle.content.article', ['label' => 'Article']);
        $inner->write('admin_extra.settings', ['enabled' => true]);

        /** @var ArrayObject<int, string> $readCalls */
        $readCalls = new ArrayObject();
        $spyStorage = $this->spyStorage($inner, $readCalls);
        $manager = $this->createManager($spyStorage);
        $enforcer = $this->wildcardPolicyEnforcer();
        $operation = new ConfigGetOperation($manager, $enforcer);

        self::assertSame([], $operation->metadata()->requiredPermissions);

        // Exact permission config.admin.settings.read allows admin.settings
        $exactActor = $this->actor('agent:admin-reader', ['config.admin.settings.read']);
        $res = $operation->execute(
            ['name' => 'admin.settings'],
            new ExecutionContext($exactActor, 'corr-get-1'),
        );
        self::assertTrue($res->data['exists']);
        self::assertSame(['theme' => 'dark'], $res->data['data']);

        // Exact permission denies system.site and entity.bundle.content.article WITHOUT touching storage
        $readCallsBeforeDenied = $readCalls->count();
        foreach (['system.site', 'entity.bundle.content.article'] as $forbiddenName) {
            try {
                $operation->execute(
                    ['name' => $forbiddenName],
                    new ExecutionContext($exactActor, 'corr-get-deny'),
                );
                self::fail(sprintf('Expected AuthorizationException for "%s".', $forbiddenName));
            } catch (AuthorizationException $e) {
                self::assertSame('agent:admin-reader', $e->actorId());
                self::assertSame('config.get', $e->operation());
                self::assertSame(['config.read', sprintf('config.%s.read', $forbiddenName)], $e->requiredPermissions());
                self::assertStringContainsString(
                    sprintf('Requires either "config.read" or "config.%s.read".', $forbiddenName),
                    $e->getMessage(),
                );
                self::assertInstanceOf(AuthorizationException::class, $e->getPrevious());
            }
        }
        self::assertSame($readCallsBeforeDenied, $readCalls->count(), 'Storage must not be read when authorization fails.');

        // Write scope alone does NOT grant read
        $writeOnlyActor = $this->actor('agent:admin-writer', ['config.admin.settings.write']);
        try {
            $operation->execute(
                ['name' => 'admin.settings'],
                new ExecutionContext($writeOnlyActor, 'corr-get-wrong-action'),
            );
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.read', 'config.admin.settings.read'], $e->requiredPermissions());
        }

        // Wildcard prefix config.admin.* allows admin.settings and admin.theme.colors, denies system.site and admin_extra.settings
        $wildcardActor = $this->actor('agent:admin-wildcard', ['config.admin.*']);
        self::assertSame(
            ['theme' => 'dark'],
            $operation->execute(['name' => 'admin.settings'], new ExecutionContext($wildcardActor, 'corr-w1'))->data['data'],
        );
        self::assertSame(
            ['primary' => '#000'],
            $operation->execute(['name' => 'admin.theme.colors'], new ExecutionContext($wildcardActor, 'corr-w2'))->data['data'],
        );

        foreach (['system.site', 'admin_extra.settings'] as $forbiddenName) {
            try {
                $operation->execute(['name' => $forbiddenName], new ExecutionContext($wildcardActor, 'corr-w-deny'));
                self::fail(sprintf('Expected AuthorizationException for "%s".', $forbiddenName));
            } catch (AuthorizationException $e) {
                self::assertSame(['config.read', sprintf('config.%s.read', $forbiddenName)], $e->requiredPermissions());
            }
        }

        // Legacy coarse permission config.read allows all config names
        $legacyActor = $this->actor('agent:legacy-reader', ['config.read']);
        self::assertSame(
            ['name' => 'PhrameCMS'],
            $operation->execute(['name' => 'system.site'], new ExecutionContext($legacyActor, 'corr-l1'))->data['data'],
        );
        self::assertSame(
            ['theme' => 'dark'],
            $operation->execute(['name' => 'admin.settings'], new ExecutionContext($legacyActor, 'corr-l2'))->data['data'],
        );

        // Super-admin wildcard '*' allows all config names
        $superActor = $this->actor('user:root', ['*']);
        self::assertSame(
            ['name' => 'PhrameCMS'],
            $operation->execute(['name' => 'system.site'], new ExecutionContext($superActor, 'corr-s1'))->data['data'],
        );

        // Actor with no scopes is denied without touching storage
        $readCallsBeforeNoScopes = $readCalls->count();
        $noScopesActor = $this->actor('agent:none', []);
        try {
            $operation->execute(['name' => 'system.site'], new ExecutionContext($noScopesActor, 'corr-none'));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.read', 'config.system.site.read'], $e->requiredPermissions());
        }
        self::assertSame($readCallsBeforeNoScopes, $readCalls->count());
    }

    public function testConfigSetOperationEnforcesCoarseExactAndWildcardPermissions(): void
    {
        $storage = new InMemoryConfigStorage();
        $snapshots = new InMemorySnapshotStore();
        $manager = $this->createManager($storage, $snapshots);
        $enforcer = $this->wildcardPolicyEnforcer();
        $operation = new ConfigSetOperation($manager, $enforcer);

        self::assertSame([], $operation->metadata()->requiredPermissions);

        // Exact scope config.admin.settings.write allows admin.settings
        $exactActor = $this->actor('agent:admin-writer', ['config.admin.settings.write']);
        $setRes = $operation->execute(
            ['name' => 'admin.settings', 'data' => ['theme' => 'light']],
            new ExecutionContext($exactActor, 'corr-set-1'),
        );
        self::assertTrue($setRes->data['changed']);
        self::assertSame(['theme' => 'light'], $storage->read('admin.settings'));

        // Exact scope denies system.site and entity.bundle.content.article without mutating storage or snapshots
        $snapshotsBefore = count($snapshots->list());
        foreach (['system.site', 'entity.bundle.content.article'] as $forbiddenName) {
            try {
                $operation->execute(
                    ['name' => $forbiddenName, 'data' => ['hacked' => true]],
                    new ExecutionContext($exactActor, 'corr-set-deny'),
                );
                self::fail(sprintf('Expected AuthorizationException for "%s".', $forbiddenName));
            } catch (AuthorizationException $e) {
                self::assertSame('agent:admin-writer', $e->actorId());
                self::assertSame('config.set', $e->operation());
                self::assertSame(['config.write', sprintf('config.%s.write', $forbiddenName)], $e->requiredPermissions());
            }
            self::assertNull($storage->read($forbiddenName));
        }
        self::assertCount($snapshotsBefore, $snapshots->list());

        // Read scope alone does NOT grant write
        $readOnlyActor = $this->actor('agent:admin-reader', ['config.admin.settings.read']);
        try {
            $operation->execute(
                ['name' => 'admin.settings', 'data' => ['theme' => 'blocked']],
                new ExecutionContext($readOnlyActor, 'corr-set-ro'),
            );
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.write', 'config.admin.settings.write'], $e->requiredPermissions());
        }
        self::assertSame(['theme' => 'light'], $storage->read('admin.settings'));

        // Wildcard prefix config.admin.* allows admin.settings, denies system.site
        $wildcardActor = $this->actor('agent:admin-wildcard', ['config.admin.*']);
        $operation->execute(
            ['name' => 'admin.settings', 'data' => ['theme' => 'solarized']],
            new ExecutionContext($wildcardActor, 'corr-set-w1'),
        );
        self::assertSame(['theme' => 'solarized'], $storage->read('admin.settings'));

        try {
            $operation->execute(
                ['name' => 'system.site', 'data' => ['name' => 'Blocked']],
                new ExecutionContext($wildcardActor, 'corr-set-w-deny'),
            );
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.write', 'config.system.site.write'], $e->requiredPermissions());
        }
        self::assertNull($storage->read('system.site'));

        // Legacy coarse permission config.write allows any config name
        $legacyActor = $this->actor('agent:legacy-writer', ['config.write']);
        $operation->execute(
            ['name' => 'system.site', 'data' => ['name' => 'PhrameCMS']],
            new ExecutionContext($legacyActor, 'corr-set-legacy'),
        );
        self::assertSame(['name' => 'PhrameCMS'], $storage->read('system.site'));

        // Actor with no scopes is denied without touching storage
        try {
            $operation->execute(
                ['name' => 'system.site', 'data' => ['name' => 'Denied']],
                new ExecutionContext($this->actor('agent:none', []), 'corr-set-none'),
            );
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.write', 'config.system.site.write'], $e->requiredPermissions());
        }
        self::assertSame(['name' => 'PhrameCMS'], $storage->read('system.site'));
    }

    public function testConfigDeleteOperationEnforcesCoarseExactAndWildcardPermissions(): void
    {
        $storage = new InMemoryConfigStorage();
        $storage->write('admin.settings', ['theme' => 'dark']);
        $storage->write('admin.nav', ['items' => []]);
        $storage->write('system.site', ['name' => 'PhrameCMS']);
        $storage->write('entity.bundle.content.article', ['label' => 'Article']);

        $snapshots = new InMemorySnapshotStore();
        $manager = $this->createManager($storage, $snapshots);
        $enforcer = $this->wildcardPolicyEnforcer();
        $operation = new ConfigDeleteOperation($manager, $enforcer);

        self::assertSame([], $operation->metadata()->requiredPermissions);

        // Exact scope config.admin.settings.write allows deleting admin.settings
        $exactActor = $this->actor('agent:admin-writer', ['config.admin.settings.write']);
        $delRes = $operation->execute(
            ['name' => 'admin.settings'],
            new ExecutionContext($exactActor, 'corr-del-1'),
        );
        self::assertTrue($delRes->data['deleted']);
        self::assertNull($storage->read('admin.settings'));

        // Exact scope denies deleting system.site and entity.bundle.content.article without touching storage or snapshots
        $snapshotsBefore = count($snapshots->list());
        foreach (['system.site', 'entity.bundle.content.article'] as $forbiddenName) {
            try {
                $operation->execute(
                    ['name' => $forbiddenName],
                    new ExecutionContext($exactActor, 'corr-del-deny'),
                );
                self::fail(sprintf('Expected AuthorizationException for "%s".', $forbiddenName));
            } catch (AuthorizationException $e) {
                self::assertSame('agent:admin-writer', $e->actorId());
                self::assertSame('config.delete', $e->operation());
                self::assertSame(['config.write', sprintf('config.%s.write', $forbiddenName)], $e->requiredPermissions());
            }
            self::assertNotNull($storage->read($forbiddenName));
        }
        self::assertCount($snapshotsBefore, $snapshots->list());

        // Read scope alone does NOT grant delete
        $readOnlyActor = $this->actor('agent:admin-reader', ['config.admin.nav.read']);
        try {
            $operation->execute(
                ['name' => 'admin.nav'],
                new ExecutionContext($readOnlyActor, 'corr-del-ro'),
            );
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.write', 'config.admin.nav.write'], $e->requiredPermissions());
        }
        self::assertNotNull($storage->read('admin.nav'));

        // Wildcard prefix config.admin.* allows deleting admin.nav, denies system.site
        $wildcardActor = $this->actor('agent:admin-wildcard', ['config.admin.*']);
        $operation->execute(['name' => 'admin.nav'], new ExecutionContext($wildcardActor, 'corr-del-w1'));
        self::assertNull($storage->read('admin.nav'));

        try {
            $operation->execute(['name' => 'system.site'], new ExecutionContext($wildcardActor, 'corr-del-w-deny'));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.write', 'config.system.site.write'], $e->requiredPermissions());
        }
        self::assertNotNull($storage->read('system.site'));

        // Legacy coarse permission config.write allows deleting any config name
        $legacyActor = $this->actor('agent:legacy-writer', ['config.write']);
        $operation->execute(['name' => 'entity.bundle.content.article'], new ExecutionContext($legacyActor, 'corr-del-legacy'));
        self::assertNull($storage->read('entity.bundle.content.article'));

        // Actor with no scopes is denied without deleting from storage
        try {
            $operation->execute(['name' => 'system.site'], new ExecutionContext($this->actor('agent:none', []), 'corr-del-none'));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame(['config.write', 'config.system.site.write'], $e->requiredPermissions());
        }
        self::assertNotNull($storage->read('system.site'));
    }

    public function testPolicyEnforcerReceivesExactContextAndInvalidConfigNameFailsBeforeEnforcer(): void
    {
        $storage = new InMemoryConfigStorage();
        $manager = $this->createManager($storage);

        /** @var ArrayObject<int, array{actor: ActorInterface, operation: string, requiredPermissions: list<string>, context: array<string, mixed>}> $calls */
        $calls = new ArrayObject();
        $recordingEnforcer = new readonly class ($calls) implements PolicyEnforcerInterface {
            /**
             * @param ArrayObject<int, array{actor: ActorInterface, operation: string, requiredPermissions: list<string>, context: array<string, mixed>}> $calls
             */
            public function __construct(private ArrayObject $calls) {}

            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                $this->calls->append([
                    'actor' => $actor,
                    'operation' => $operation,
                    'requiredPermissions' => $requiredPermissions,
                    'context' => $context,
                ]);

                if ($requiredPermissions === ['config.admin.settings.write']) {
                    return;
                }

                throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
            }
        };

        $setOp = new ConfigSetOperation($manager, $recordingEnforcer);
        $actor = $this->actor('agent:ctx', ['config.admin.settings.write']);
        $input = ['name' => 'admin.settings', 'data' => ['k' => 'v']];

        $setOp->execute($input, new ExecutionContext($actor, 'corr-ctx', dryRun: true));

        self::assertCount(2, $calls);
        self::assertSame(['config.write'], $calls[0]['requiredPermissions'] ?? null);
        self::assertSame(['config.admin.settings.write'], $calls[1]['requiredPermissions'] ?? null);

        foreach ($calls as $call) {
            self::assertSame($actor, $call['actor']);
            self::assertSame('config.set', $call['operation']);
            self::assertSame([
                'input' => $input,
                'dryRun' => true,
                'correlationId' => 'corr-ctx',
                'config_name' => 'admin.settings',
            ], $call['context']);
        }

        // Invalid config name throws InvalidConfigNameException before consulting PolicyEnforcerInterface
        $callsBeforeInvalid = $calls->count();
        $getOp = new ConfigGetOperation($manager, $recordingEnforcer);
        try {
            $getOp->execute(['name' => '../escape'], new ExecutionContext($actor, 'corr-invalid'));
            self::fail('Expected InvalidConfigNameException.');
        } catch (InvalidConfigNameException $e) {
            self::assertSame('../escape', $e->configName());
        }
        self::assertSame($callsBeforeInvalid, $calls->count());
    }

    public function testScopedOperationsRequireNonNullPolicyEnforcerAtConstructionTime(): void
    {
        $inner = new InMemoryConfigStorage();
        $inner->write('system.site', ['name' => 'PhrameCMS']);

        /** @var ArrayObject<int, string> $readCalls */
        $readCalls = new ArrayObject();
        $manager = $this->createManager($this->spyStorage($inner, $readCalls));

        foreach ([ConfigGetOperation::class, ConfigSetOperation::class, ConfigDeleteOperation::class] as $operationClass) {
            $reflection = new ReflectionClass($operationClass);
            $constructor = $reflection->getConstructor();
            self::assertNotNull($constructor);
            self::assertSame(2, $constructor->getNumberOfRequiredParameters());

            $params = $constructor->getParameters();
            self::assertCount(2, $params);
            self::assertSame('policyEnforcer', $params[1]->getName());
            self::assertFalse($params[1]->isOptional());
            self::assertFalse($params[1]->allowsNull());

            $type = $params[1]->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            self::assertSame(PolicyEnforcerInterface::class, $type->getName());

            try {
                $reflection->newInstanceArgs([$manager]);
                self::fail(sprintf('Expected ArgumentCountError for %s without PolicyEnforcerInterface.', $operationClass));
            } catch (ArgumentCountError) {
                // Expected fail-closed behavior.
            }

            try {
                $reflection->newInstanceArgs([$manager, null]);
                self::fail(sprintf('Expected TypeError for %s with null PolicyEnforcerInterface.', $operationClass));
            } catch (TypeError) {
                // Expected fail-closed behavior.
            }
        }

        self::assertSame(0, $readCalls->count());
        self::assertSame(['name' => 'PhrameCMS'], $inner->read('system.site'));
    }

    public function testConfigModuleFailsClosedWhenPolicyEnforcerIsNotRegistered(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton(SchemaValidatorInterface::class, static fn(): SchemaValidatorInterface => new JsonSchemaValidator());

        $module = new ConfigModule();
        $module->register($builder);
        $container = $builder->build();

        self::assertFalse($container->has(PolicyEnforcerInterface::class));

        foreach ([ConfigGetOperation::class, ConfigSetOperation::class, ConfigDeleteOperation::class] as $operationClass) {
            try {
                $container->get($operationClass);
                self::fail(sprintf('Expected NotFoundExceptionInterface when resolving %s without PolicyEnforcerInterface.', $operationClass));
            } catch (NotFoundExceptionInterface $e) {
                self::assertStringContainsString(PolicyEnforcerInterface::class, $e->getMessage());
            }
        }

        // Misconfigured non-PolicyEnforcerInterface service also fails closed
        $badBuilder = new ContainerBuilder();
        $badBuilder->singleton(SchemaValidatorInterface::class, static fn(): SchemaValidatorInterface => new JsonSchemaValidator());
        $badBuilder->singleton(PolicyEnforcerInterface::class, static fn(): stdClass => new stdClass());

        $badModule = new ConfigModule();
        $badModule->register($badBuilder);
        $badContainer = $badBuilder->build();

        foreach ([ConfigGetOperation::class, ConfigSetOperation::class, ConfigDeleteOperation::class] as $operationClass) {
            try {
                $badContainer->get($operationClass);
                self::fail(sprintf('Expected ContainerException when resolving %s with invalid PolicyEnforcerInterface.', $operationClass));
            } catch (ContainerException $e) {
                self::assertInstanceOf(ConfigException::class, $e->getPrevious());
            }
        }
    }

    private function createManager(
        ConfigStorageInterface $storage,
        ?InMemorySnapshotStore $snapshots = null,
    ): ConfigManager {
        return new ConfigManager(
            storage: $storage,
            snapshotStore: $snapshots ?? new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: [],
            differ: new ConfigDiffer(),
        );
    }

    /**
     * @param ArrayObject<int, string> $readCalls
     */
    private function spyStorage(InMemoryConfigStorage $inner, ArrayObject $readCalls): ConfigStorageInterface
    {
        return new readonly class ($inner, $readCalls) implements ConfigStorageInterface {
            /**
             * @param ArrayObject<int, string> $readCalls
             */
            public function __construct(
                private InMemoryConfigStorage $inner,
                private ArrayObject $readCalls,
            ) {}

            public function exists(string $name): bool
            {
                return $this->inner->exists($name);
            }

            public function read(string $name): ?array
            {
                $this->readCalls->append($name);

                return $this->inner->read($name);
            }

            public function write(string $name, array $data): void
            {
                $this->inner->write($name, $data);
            }

            public function delete(string $name): void
            {
                $this->inner->delete($name);
            }

            public function listAll(string $prefix = ''): array
            {
                return $this->inner->listAll($prefix);
            }

            public function readAll(string $prefix = ''): array
            {
                return $this->inner->readAll($prefix);
            }
        };
    }

    private function wildcardPolicyEnforcer(): PolicyEnforcerInterface
    {
        return new class implements PolicyEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                foreach ($requiredPermissions as $required) {
                    if (!$this->isGranted($actor->scopes(), $required)) {
                        throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
                    }
                }
            }

            /**
             * @param list<string> $grantedScopes
             */
            private function isGranted(array $grantedScopes, string $required): bool
            {
                foreach ($grantedScopes as $granted) {
                    if ($granted === '*' || $granted === $required) {
                        return true;
                    }

                    if (str_ends_with($granted, '.*')) {
                        $prefix = substr($granted, 0, -2);
                        if ($prefix !== '' && str_starts_with($required, $prefix . '.')) {
                            return true;
                        }
                    }
                }

                return false;
            }
        };
    }

    /**
     * @param list<string> $scopes
     */
    private function actor(string $id, array $scopes): ActorInterface
    {
        return new readonly class ($id, $scopes) implements ActorInterface {
            /**
             * @param list<string> $scopes
             */
            public function __construct(
                private string $id,
                private array $scopes,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return ActorType::Agent;
            }

            public function scopes(): array
            {
                return $this->scopes;
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): string
            {
                return 'sess-scoped-test';
            }
        };
    }
}
