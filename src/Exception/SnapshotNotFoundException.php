<?php

declare(strict_types=1);

namespace PhrameCms\Config\Exception;

use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Exception\DomainErrorCategory;
use Throwable;

class SnapshotNotFoundException extends ConfigException implements ClientErrorExceptionInterface
{
    public function __construct(
        string $message = 'Configuration snapshot was not found.',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $snapshotId = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function forId(string $snapshotId, int $code = 0, ?Throwable $previous = null): self
    {
        return new self(
            sprintf('Configuration snapshot "%s" was not found.', $snapshotId),
            $code,
            $previous,
            $snapshotId,
        );
    }

    public function snapshotId(): ?string
    {
        return $this->snapshotId;
    }

    public function errorCategory(): DomainErrorCategory
    {
        return DomainErrorCategory::NotFound;
    }
}
