<?php

declare(strict_types=1);

namespace PhrameCms\Config\Contract;

use Throwable;

interface TransactionalConfigStorageInterface extends ConfigStorageInterface
{
    /**
     * Executes a callback inside a storage transaction, committing on return or rolling back on Throwable.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     *
     * @throws Throwable
     */
    public function transactional(callable $callback): mixed;
}
