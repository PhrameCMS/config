<?php

declare(strict_types=1);

namespace PhrameCms\Config\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigNameValidator;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\InvalidConfigNameException;

final class ConfigNameValidatorTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function validNameProvider(): iterable
    {
        yield 'two segments' => ['system.site'];
        yield 'three segments' => ['entity.type.content'];
        yield 'four segments' => ['entity.bundle.content.article'];
        yield 'underscores and digits' => ['field_storage.content_1.field_summary_2'];
        yield 'minimal single-char segments' => ['a.b'];
        yield 'numeric segments' => ['0.1'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNameProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'single segment without dot' => ['system'];
        yield 'unix path traversal' => ['../etc/passwd'];
        yield 'windows path traversal' => ['..\\etc\\passwd'];
        yield 'nested path traversal' => ['system.site/../../secret'];
        yield 'forward slash' => ['foo/bar'];
        yield 'backslash' => ['foo\\bar'];
        yield 'uppercase first segment' => ['System.site'];
        yield 'uppercase second segment' => ['system.Site'];
        yield 'leading dot' => ['.system.site'];
        yield 'trailing dot' => ['system.site.'];
        yield 'consecutive dots' => ['system..site'];
        yield 'hyphen' => ['system-site.config'];
        yield 'whitespace' => ['system.site config'];
        yield 'trailing newline' => ["system.site\n"];
        yield 'null byte' => ["system.site\0.json"];
    }

    #[DataProvider('validNameProvider')]
    public function testValidNamesAreAccepted(string $name): void
    {
        self::assertTrue(ConfigNameValidator::isValid($name));
        ConfigNameValidator::assertValid($name);
    }

    #[DataProvider('invalidNameProvider')]
    public function testInvalidNamesAreRejected(string $name): void
    {
        self::assertFalse(ConfigNameValidator::isValid($name));

        try {
            ConfigNameValidator::assertValid($name);
            self::fail(sprintf('Expected InvalidConfigNameException for "%s".', $name));
        } catch (InvalidConfigNameException $exception) {
            self::assertInstanceOf(ConfigException::class, $exception);
            self::assertSame($name, $exception->configName());
            self::assertStringContainsString($name, $exception->getMessage());
        }
    }
}
