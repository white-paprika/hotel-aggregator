<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * A record the adapter could not normalize into a NormalizedHotel — carried
 * inside the PullPage instead of being skipped, so the pull's single
 * rejection sink (quarantine) preserves it under the same reason taxonomy as
 * contract violations. The supplier hotel id is a best effort: null means
 * the id itself was unparseable and the sink derives a deterministic
 * placeholder from the body hash.
 */
final class RejectedRecord
{
    public function __construct(
        public readonly string $supplierCode,
        public readonly ?string $supplierHotelId,
        public readonly RejectionReason $rejectionReason,
        public readonly string $message,
        public readonly string $rawBody,
    ) {
    }
}
