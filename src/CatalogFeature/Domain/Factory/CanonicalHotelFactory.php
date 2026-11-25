<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Factory;

use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Exception\InvalidCanonicalHotelDataException;
use App\CatalogFeature\Domain\ValueObject\City;
use App\CatalogFeature\Domain\ValueObject\GeoPoint;
use App\CatalogFeature\Domain\ValueObject\HotelId;
use App\CatalogFeature\Domain\ValueObject\StarRating;

/**
 * Single place where a CanonicalHotel is assembled from primitives.
 */
final class CanonicalHotelFactory
{
    /**
     * @param list<string> $photos
     *
     * @throws InvalidCanonicalHotelDataException when the data violates a canonical invariant
     */
    public function create(
        ?int $id,
        string $name,
        string $city,
        ?string $address,
        ?string $normalizedAddress,
        string $latitude,
        string $longitude,
        int $starRating,
        ?string $description,
        ?string $checkInTime,
        ?string $checkOutTime,
        array $photos,
        string $primarySupplierCode,
        \DateTimeImmutable $updatedAt,
    ): CanonicalHotel {
        try {
            // Schema-bound guards (A2): the canonical_hotels columns are the only
            // length validators unless the factory is — an overlong value must be
            // a terminal data failure, never a 'value too long' DB error that
            // retries forever.
            if (mb_strlen($name) > 255) {
                throw new \InvalidArgumentException(sprintf('Hotel name exceeds 255 characters (%d).', mb_strlen($name)));
            }
            if ($address !== null && mb_strlen($address) > 255) {
                throw new \InvalidArgumentException('Hotel address exceeds 255 characters.');
            }
            foreach (['check_in' => $checkInTime, 'check_out' => $checkOutTime] as $label => $time) {
                if ($time !== null && preg_match('/^\d{2}:\d{2}$/', $time) !== 1) {
                    throw new \InvalidArgumentException(sprintf('Invalid %s time "%s"; expected HH:MM.', $label, $time));
                }
            }
            if (mb_strlen($primarySupplierCode) > 8) {
                throw new \InvalidArgumentException(sprintf('Supplier code "%s" exceeds 8 characters.', $primarySupplierCode));
            }

            return new CanonicalHotel(
                new HotelId($id),
                $name,
                new City($city),
                $address,
                $normalizedAddress,
                new GeoPoint($latitude, $longitude),
                new StarRating($starRating),
                $description,
                $checkInTime,
                $checkOutTime,
                $photos,
                $primarySupplierCode,
                $updatedAt,
            );
        } catch (\InvalidArgumentException $e) {
            throw new InvalidCanonicalHotelDataException($e->getMessage(), 0, $e);
        }
    }
}
