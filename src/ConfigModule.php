<?php

declare(strict_types=1);

namespace PhrameCms\Config;

use Closure;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Operation\ConfigDeleteOperation;
use PhrameCms\Config\Operation\ConfigDiffOperation;
use PhrameCms\Config\Operation\ConfigExportOperation;
use PhrameCms\Config\Operation\ConfigGetOperation;
use PhrameCms\Config\Operation\ConfigImportOperation;
use PhrameCms\Config\Operation\ConfigListOperation;
use PhrameCms\Config\Operation\ConfigRollbackOperation;
use PhrameCms\Config\Operation\ConfigSetOperation;
use PhrameCms\Config\Operation\ConfigSnapshotsOperation;
use PhrameCms\Config\Storage\ConfigDatabaseSchemaInstaller;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

final class ConfigModule implements ModuleInterface
{
    public const string NAME = 'phrame.config';

    public const string SYNC_STORAGE_SERVICE = 'phrame.config.sync_storage';

    public const int SCHEMA_INSTALLER_PRIORITY = 150;

    /** @var Closure(ContainerInterface): ConfigStorageInterface */
    private readonly Closure $storageFactory;

    /** @var Closure(ContainerInterface): SnapshotStoreInterface */
    private readonly Closure $snapshotStoreFactory;

    /** @var (Closure(ContainerInterface): ConfigStorageInterface)|null */
    private readonly ?Closure $syncStorageFactory;

    /**
     * @param ConfigStorageInterface|callable(ContainerInterface): ConfigStorageInterface|null $storage
     * @param SnapshotStoreInterface|callable(ContainerInterface): SnapshotStoreInterface|null $snapshotStore
     * @param ConfigStorageInterface|callable(ContainerInterface): ConfigStorageInterface|null $syncStorage
     */
    public function __construct(
        ConfigStorageInterface|callable|null $storage = null,
        SnapshotStoreInterface|callable|null $snapshotStore = null,
        ConfigStorageInterface|callable|null $syncStorage = null,
    ) {
        if ($storage instanceof ConfigStorageInterface) {
            $this->storageFactory = static fn(): ConfigStorageInterface => $storage;
        } elseif ($storage !== null) {
            $factory = Closure::fromCallable($storage);
            $this->storageFactory = static function (ContainerInterface $container) use ($factory): ConfigStorageInterface {
                $resolved = $factory($container);
                if (!$resolved instanceof ConfigStorageInterface) {
                    throw new ConfigException(sprintf(
                        'Config storage factory must return an instance of %s, got %s.',
                        ConfigStorageInterface::class,
                        get_debug_type($resolved),
                    ));
                }

                return $resolved;
            };
        } else {
            $this->storageFactory = static fn(): ConfigStorageInterface => new InMemoryConfigStorage();
        }

        if ($snapshotStore instanceof SnapshotStoreInterface) {
            $this->snapshotStoreFactory = static fn(): SnapshotStoreInterface => $snapshotStore;
        } elseif ($snapshotStore !== null) {
            $factory = Closure::fromCallable($snapshotStore);
            $this->snapshotStoreFactory = static function (ContainerInterface $container) use ($factory): SnapshotStoreInterface {
                $resolved = $factory($container);
                if (!$resolved instanceof SnapshotStoreInterface) {
                    throw new ConfigException(sprintf(
                        'Snapshot store factory must return an instance of %s, got %s.',
                        SnapshotStoreInterface::class,
                        get_debug_type($resolved),
                    ));
                }

                return $resolved;
            };
        } else {
            $this->snapshotStoreFactory = static function (ContainerInterface $container): SnapshotStoreInterface {
                $clock = $container->has(ClockInterface::class)
                    ? self::resolveClock($container)
                    : new SystemClock();

                return new InMemorySnapshotStore($clock);
            };
        }

        if ($syncStorage instanceof ConfigStorageInterface) {
            $this->syncStorageFactory = static fn(): ConfigStorageInterface => $syncStorage;
        } elseif ($syncStorage !== null) {
            $factory = Closure::fromCallable($syncStorage);
            $this->syncStorageFactory = static function (ContainerInterface $container) use ($factory): ConfigStorageInterface {
                $resolved = $factory($container);
                if (!$resolved instanceof ConfigStorageInterface) {
                    throw new ConfigException(sprintf(
                        'Sync storage factory must return an instance of %s, got %s.',
                        ConfigStorageInterface::class,
                        get_debug_type($resolved),
                    ));
                }

                return $resolved;
            };
        } else {
            $this->syncStorageFactory = null;
        }
    }

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(ConfigStorageInterface::class, $this->storageFactory);
        $builder->singleton(SnapshotStoreInterface::class, $this->snapshotStoreFactory);

        if ($this->syncStorageFactory !== null) {
            $builder->singleton(self::SYNC_STORAGE_SERVICE, $this->syncStorageFactory);
        }

        if (interface_exists(SchemaInstallerInterface::class)) {
            $builder->singleton(
                ConfigDatabaseSchemaInstaller::class,
                static fn(ContainerInterface $container): ConfigDatabaseSchemaInstaller => new ConfigDatabaseSchemaInstaller(
                    self::resolveTyped($container, ConfigStorageInterface::class),
                    self::resolveTyped($container, SnapshotStoreInterface::class),
                ),
            );
            $builder->tag(
                ConfigDatabaseSchemaInstaller::class,
                SchemaInstallerInterface::SERVICE_TAG,
                self::SCHEMA_INSTALLER_PRIORITY,
            );
        }

        $builder->singleton(ConfigDiffer::class, ConfigDiffer::class);

        $builder->singleton(
            ConfigManager::class,
            static function (ContainerInterface $container): ConfigManager {
                $storage = self::resolveTyped($container, ConfigStorageInterface::class);
                $snapshotStore = self::resolveTyped($container, SnapshotStoreInterface::class);
                $schemaValidator = self::resolveTyped($container, SchemaValidatorInterface::class);
                $differ = self::resolveTyped($container, ConfigDiffer::class);

                $clock = $container->has(ClockInterface::class)
                    ? self::resolveClock($container)
                    : new SystemClock();

                $eventDispatcher = null;
                if ($container->has(EventDispatcherInterface::class)) {
                    $eventDispatcher = self::resolveTyped($container, EventDispatcherInterface::class);
                }

                $loggerFactory = null;
                if ($container->has(LoggerChannelFactoryInterface::class)) {
                    $loggerFactory = self::resolveTyped($container, LoggerChannelFactoryInterface::class);
                }

                $syncStorage = null;
                if ($container->has(self::SYNC_STORAGE_SERVICE)) {
                    $resolvedSync = $container->get(self::SYNC_STORAGE_SERVICE);
                    if (!$resolvedSync instanceof ConfigStorageInterface) {
                        throw new ConfigException(sprintf(
                            'Service "%s" must implement %s, got %s.',
                            self::SYNC_STORAGE_SERVICE,
                            ConfigStorageInterface::class,
                            get_debug_type($resolvedSync),
                        ));
                    }
                    $syncStorage = $resolvedSync;
                }

                $schemaProviders = [];
                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(ConfigSchemaProviderInterface::SERVICE_TAG) as $provider) {
                        if (!$provider instanceof ConfigSchemaProviderInterface) {
                            throw new ConfigException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                ConfigSchemaProviderInterface::SERVICE_TAG,
                                ConfigSchemaProviderInterface::class,
                                get_debug_type($provider),
                            ));
                        }
                        $schemaProviders[] = $provider;
                    }
                }

                return new ConfigManager(
                    storage: $storage,
                    snapshotStore: $snapshotStore,
                    schemaValidator: $schemaValidator,
                    schemaProviders: $schemaProviders,
                    differ: $differ,
                    eventDispatcher: $eventDispatcher,
                    clock: $clock,
                    syncStorage: $syncStorage,
                    loggerFactory: $loggerFactory,
                );
            },
        );

        $scopedOperationClasses = [
            ConfigGetOperation::class,
            ConfigSetOperation::class,
            ConfigDeleteOperation::class,
        ];

        foreach ($scopedOperationClasses as $operationClass) {
            $builder->singleton(
                $operationClass,
                static fn(ContainerInterface $container): object => new $operationClass(
                    self::resolveTyped($container, ConfigManager::class),
                    self::resolveTyped($container, PolicyEnforcerInterface::class),
                ),
                [OperationRegistry::OPERATION_TAG],
            );
        }

        $coarseOperationClasses = [
            ConfigListOperation::class,
            ConfigDiffOperation::class,
            ConfigExportOperation::class,
            ConfigImportOperation::class,
            ConfigSnapshotsOperation::class,
            ConfigRollbackOperation::class,
        ];

        foreach ($coarseOperationClasses as $operationClass) {
            $builder->singleton(
                $operationClass,
                static fn(ContainerInterface $container): object => new $operationClass(
                    self::resolveTyped($container, ConfigManager::class),
                ),
                [OperationRegistry::OPERATION_TAG],
            );
        }
    }

    public function boot(ContainerInterface $container): void {}

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function resolveTyped(ContainerInterface $container, string $type): object
    {
        $service = $container->get($type);
        if (!$service instanceof $type) {
            throw new ConfigException(sprintf(
                'Service "%s" must implement %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }

    private static function resolveClock(ContainerInterface $container): ClockInterface
    {
        return self::resolveTyped($container, ClockInterface::class);
    }
}
