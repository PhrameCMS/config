<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use PHPUnit\Framework\TestCase;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Config\Exception\InvalidConfigNameException;
use PhrameCms\Config\Exception\SnapshotNotFoundException;
use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Exception\DomainErrorCategory;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use ReflectionClass;

final class ConfigExceptionTest extends TestCase
{
    public function testConfigExceptionHierarchyExtendsCoreException(): void
    {
        $exception = new ConfigException('boom');
        self::assertInstanceOf(CoreException::class, $exception);
        self::assertFalse((new ReflectionClass(ConfigException::class))->implementsInterface(ClientErrorExceptionInterface::class));
    }

    public function testInvalidConfigNameExceptionStoresConfigName(): void
    {
        $exception = InvalidConfigNameException::forName('../bad');

        self::assertInstanceOf(ConfigException::class, $exception);
        self::assertInstanceOf(ClientErrorExceptionInterface::class, $exception);
        self::assertSame(DomainErrorCategory::InvalidInput, $exception->errorCategory());
        self::assertSame('../bad', $exception->configName());
        self::assertStringContainsString('../bad', $exception->getMessage());

        $default = new InvalidConfigNameException();
        self::assertInstanceOf(ClientErrorExceptionInterface::class, $default);
        self::assertSame(DomainErrorCategory::InvalidInput, $default->errorCategory());
    }

    public function testSnapshotNotFoundExceptionStoresSnapshotId(): void
    {
        $exception = SnapshotNotFoundException::forId('snap-404');

        self::assertInstanceOf(ConfigException::class, $exception);
        self::assertInstanceOf(ClientErrorExceptionInterface::class, $exception);
        self::assertSame(DomainErrorCategory::NotFound, $exception->errorCategory());
        self::assertSame('snap-404', $exception->snapshotId());
        self::assertStringContainsString('snap-404', $exception->getMessage());

        $default = new SnapshotNotFoundException();
        self::assertInstanceOf(ClientErrorExceptionInterface::class, $default);
        self::assertSame(DomainErrorCategory::NotFound, $default->errorCategory());
    }

    public function testConfigValidationExceptionFromResultFormatsErrors(): void
    {
        $result = ValidationResult::invalid([
            new ValidationError('name', 'is required', 'required'),
            new ValidationError('', 'additional properties not allowed', 'additionalProperties'),
        ]);

        $exception = ConfigValidationException::fromResult('system.site', $result);

        self::assertInstanceOf(ConfigException::class, $exception);
        self::assertInstanceOf(ClientErrorExceptionInterface::class, $exception);
        self::assertSame(DomainErrorCategory::InvalidInput, $exception->errorCategory());
        self::assertSame('system.site', $exception->configName());
        self::assertSame($result, $exception->validationResult());
        self::assertStringContainsString('system.site', $exception->getMessage());
        self::assertStringContainsString('name: is required', $exception->getMessage());
        self::assertStringContainsString('additional properties not allowed', $exception->getMessage());

        $default = new ConfigValidationException();
        self::assertInstanceOf(ClientErrorExceptionInterface::class, $default);
        self::assertSame(DomainErrorCategory::InvalidInput, $default->errorCategory());
    }

    public function testConfigValidationExceptionFromValidResultUsesFallbackMessage(): void
    {
        $result = ValidationResult::valid();
        $exception = ConfigValidationException::fromResult('system.site', $result);

        self::assertSame('Configuration validation failed for "system.site".', $exception->getMessage());
    }
}
