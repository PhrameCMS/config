<?php

declare(strict_types=1);

namespace PhrameCms\Config\Exception;

use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Exception\DomainErrorCategory;
use Throwable;

class InvalidConfigNameException extends ConfigException implements ClientErrorExceptionInterface
{
    public function __construct(
        string $message = 'Invalid configuration name.',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $configName = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function forName(string $name, int $code = 0, ?Throwable $previous = null): self
    {
        return new self(
            sprintf(
                'Invalid configuration name "%s". Names must match ^[a-z0-9_]+(\.[a-z0-9_]+)+$.',
                $name,
            ),
            $code,
            $previous,
            $name,
        );
    }

    public function configName(): ?string
    {
        return $this->configName;
    }

    public function errorCategory(): DomainErrorCategory
    {
        return DomainErrorCategory::InvalidInput;
    }
}
