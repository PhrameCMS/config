<?php

declare(strict_types=1);

namespace PhrameCms\Config\Storage;

use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;

final readonly class ConfigDatabaseSchemaInstaller implements SchemaInstallerInterface
{
    public function __construct(
        private ConfigStorageInterface $storage,
        private SnapshotStoreInterface $snapshotStore,
    ) {}

    public function name(): string
    {
        return ConfigModule::NAME;
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        $tables = [];

        if ($this->storage instanceof DatabaseConfigStorage) {
            $tables[] = $this->storage->tableName();
        }

        if ($this->snapshotStore instanceof DatabaseSnapshotStore) {
            $tables[] = $this->snapshotStore->tableName();
        }

        return $tables;
    }

    public function isInstalled(): bool
    {
        if ($this->storage instanceof DatabaseConfigStorage && !$this->storage->isSchemaInstalled()) {
            return false;
        }

        if ($this->snapshotStore instanceof DatabaseSnapshotStore && !$this->snapshotStore->isSchemaInstalled()) {
            return false;
        }

        return true;
    }

    public function install(): void
    {
        if ($this->storage instanceof DatabaseConfigStorage) {
            $this->storage->ensureSchema();
        }

        if ($this->snapshotStore instanceof DatabaseSnapshotStore) {
            $this->snapshotStore->ensureSchema();
        }
    }
}
