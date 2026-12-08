<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * Pure contract gate (C4: validate at the normalization point). Returns the
 * first violation found or null. The record size is measured on rawBody —
 * the record's canonical wire form produced by the adapter.
 */
final class ContractValidator
{
    public function violation(SupplierContract $contract, NormalizedHotel $hotel): ?ContractViolation
    {
        $body = $hotel->rawBody;

        if (strlen($body) > $contract->maxRecordBytes) {
            return new ContractViolation(
                'record_too_large',
                sprintf(
                    'record is %d bytes, limit is %d',
                    strlen($body),
                    $contract->maxRecordBytes,
                ),
            );
        }

        if ($hotel->description !== null && mb_strlen($hotel->description) > $contract->maxDescriptionChars) {
            return new ContractViolation(
                'description_too_long',
                sprintf(
                    'description is %d chars, limit is %d',
                    mb_strlen($hotel->description),
                    $contract->maxDescriptionChars,
                ),
            );
        }

        if (count($hotel->photos) > $contract->maxPhotos) {
            return new ContractViolation(
                'too_many_photos',
                sprintf('photos count is %d, limit is %d', count($hotel->photos), $contract->maxPhotos),
            );
        }

        foreach ($hotel->photos as $url) {
            if (mb_strlen($url) > $contract->maxPhotoUrlChars) {
                return new ContractViolation(
                    'photo_url_too_long',
                    sprintf('photo url is %d chars, limit is %d', mb_strlen($url), $contract->maxPhotoUrlChars),
                );
            }
        }

        if (count($hotel->rooms) > $contract->maxRooms) {
            return new ContractViolation(
                'too_many_rooms',
                sprintf('rooms count is %d, limit is %d', count($hotel->rooms), $contract->maxRooms),
            );
        }

        return null;
    }
}
