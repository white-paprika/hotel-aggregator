<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Exception;

/**
 * The referenced blob does not exist in the object store. Distinct from a
 * store outage (which throws): the read path can report this precisely.
 */
final class BlobNotFoundException extends \RuntimeException
{
    public function __construct(string $objectKey)
    {
        parent::__construct(sprintf('Blob not found: %s', $objectKey));
    }
}
