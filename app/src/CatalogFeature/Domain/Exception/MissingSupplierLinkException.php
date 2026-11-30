<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Exception;

/**
 * The provenance bridge has no entry for this supplier hotel — the event
 * arrived without a preceding pull (which always writes the link row with the
 * raw snapshot). Terminal: onboarding without the snapshot would silently lose
 * provenance.
 */
final class MissingSupplierLinkException extends \DomainException
{
    public function __construct(string $supplierCode, string $supplierHotelId)
    {
        parent::__construct(sprintf(
            'No supplier link for %s/%s — event without a preceding pull.',
            $supplierCode,
            $supplierHotelId,
        ));
    }
}
