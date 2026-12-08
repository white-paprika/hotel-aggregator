<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Exception;

use App\IngestionFeature\Domain\RejectionReason;

/**
 * One supplier record failed per-record normalization (field missing, shape
 * wrong, timestamp unparseable). NOT a pull failure: the adapter catches only
 * this type around normalize() and converts it into a RejectedRecord — the
 * pull continues, the record is preserved in quarantine. Any OTHER exception
 * (TypeError from a bug, etc.) propagates and fails the pull loudly.
 */
final class InvalidRecordException extends \DomainException
{
    public function __construct(
        public readonly RejectionReason $reason,
        string $message,
    ) {
        parent::__construct($message);
    }
}
