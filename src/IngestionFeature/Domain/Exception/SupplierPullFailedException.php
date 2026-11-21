<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Exception;

/**
 * The pull cannot continue: transport failure, contract error, or rate limit.
 * The pull command aborts with a clear message; re-running is the retry.
 */
final class SupplierPullFailedException extends \RuntimeException
{
    public function __construct(string $supplierCode, string $reason)
    {
        parent::__construct(sprintf('Pull from %s failed: %s', $supplierCode, $reason));
    }
}
