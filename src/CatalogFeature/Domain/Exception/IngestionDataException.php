<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Exception;

/**
 * The supplier's data for this hotel cannot be canonicalized (violates a
 * canonical invariant — e.g. star rating out of range). This is a permanent,
 * deterministic failure: re-processing the same event will always fail, so it
 * must not be retried. The handler acks it and signals the data-quality gap.
 */
class IngestionDataException extends \DomainException
{
}
