<?php

declare(strict_types=1);

namespace PhrameCms\Config\Exception;

use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Exception\DomainErrorCategory;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use Throwable;

class ConfigValidationException extends ConfigException implements ClientErrorExceptionInterface
{
    public function __construct(
        string $message = 'Configuration validation failed.',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ValidationResult $validationResult = new ValidationResult(),
        private readonly ?string $configName = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function fromResult(
        string $configName,
        ValidationResult $result,
        ?string $message = null,
        int $code = 0,
        ?Throwable $previous = null,
    ): self {
        if ($message === null || $message === '') {
            if ($result->isValid()) {
                $message = sprintf('Configuration validation failed for "%s".', $configName);
            } else {
                $parts = array_map(
                    static fn(ValidationError $error): string => $error->path !== ''
                        ? sprintf('%s: %s', $error->path, $error->message)
                        : $error->message,
                    $result->errors,
                );
                $message = sprintf(
                    'Configuration validation failed for "%s": %s',
                    $configName,
                    implode('; ', $parts),
                );
            }
        }

        return new self($message, $code, $previous, $result, $configName);
    }

    public function validationResult(): ValidationResult
    {
        return $this->validationResult;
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
