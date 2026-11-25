<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Exception;

/**
 * Hotel data cannot be assembled into a valid CanonicalHotel (violates a
 * canonical invariant — e.g. star rating out of range). Purely a data-quality
 * signal; consumers decide how to react (e.g. ingestion records a terminal
 * failure, other features may map it to a 4xx). Terminal: never retried —
 * see TerminalIngestionFailureInterface for the structural contract.
 */
class InvalidCanonicalHotelDataException extends \DomainException implements TerminalIngestionFailureInterface
{
}
