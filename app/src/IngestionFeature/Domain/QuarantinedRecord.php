<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * One rejected supplier record, ready for the quarantine store. The body is
 * the full original payload (rawBody when the adapter kept the wire format,
 * otherwise the re-encoded snapshot) — the store writes it as an immutable,
 * content-addressed object and indexes it in `raw_quarantine`. The reason
 * comes from the shared rejection taxonomy: adapter-level parse rejects and
 * contract violations are the same thing here.
 */
final class QuarantinedRecord
{
    public function __construct(
        public readonly string $supplierCode,
        public readonly string $supplierHotelId,
        public readonly RejectionReason $rejectionReason,
        public readonly string $body,
        public readonly int $sizeBytes,
        public readonly string $sha256,
    ) {
    }
}
