<?php

declare(strict_types=1);

namespace PhrameCms\Config;

use PhrameCms\Config\Exception\InvalidConfigNameException;

final class ConfigNameValidator
{
    private const string PATTERN = '/\A[a-z0-9_]+(\.[a-z0-9_]+)+\z/';

    public static function isValid(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1;
    }

    /**
     * @throws InvalidConfigNameException
     */
    public static function assertValid(string $name): void
    {
        if (!self::isValid($name)) {
            throw InvalidConfigNameException::forName($name);
        }
    }
}
