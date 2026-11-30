<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Matcher;

use App\CatalogFeature\Domain\Exception\UnknownRoomTypeException;
use App\CatalogFeature\Domain\Port\RoomTypeMatcher;
use App\CatalogFeature\Domain\Repository\SupplierRoomTypeLinkRepositoryInterface;

/**
 * Deterministic lookup over the supplier-declared vocabulary. Room types are
 * never fuzzy-matched: the mapping is data agreed at onboarding.
 */
final class DeclaredVocabularyRoomTypeMatcher implements RoomTypeMatcher
{
    public function __construct(private readonly SupplierRoomTypeLinkRepositoryInterface $supplierRoomTypeLinkRepository)
    {
    }

    public function match(string $supplierCode, string $roomTypeName): int
    {
        $canonicalId = $this->supplierRoomTypeLinkRepository->find($supplierCode, $roomTypeName);

        if ($canonicalId === null) {
            throw new UnknownRoomTypeException($supplierCode, $roomTypeName);
        }

        return $canonicalId;
    }
}
