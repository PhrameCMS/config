<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Driver\InMemoryConnection;
use PHPUnit\Framework\TestCase;

final class BootstrapTest extends TestCase
{
    public function testAutoloadingResolvesPackageAndDependencies(): void
    {
        self::assertTrue(class_exists(self::class));
        self::assertTrue(class_exists(Kernel::class));
        self::assertTrue(interface_exists(ModuleInterface::class));
        self::assertTrue(class_exists(InMemoryConnection::class));
        self::assertTrue(interface_exists(ConnectionInterface::class));
    }
}
