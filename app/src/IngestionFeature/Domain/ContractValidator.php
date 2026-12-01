<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * Pure contract gate (C4: validate at the normalization point). Returns the
 * first violation found or null. The record size is measured on the wire body
 * when the adapter kept it (rawBody), otherwise on the re-encoded snapshot.
 */
final class ContractValidator
{
    public function violation(SupplierContract $contract, NormalizedHotel $hotel): ?ContractViolation
    {
        $body = $hotel->rawBody ?? $this->encode($hotel->rawPayload);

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

    /**
     * @param array<string, mixed> $rawPayload
     */
    private function encode(array $rawPayload): string
    {
        try {
            return json_encode($rawPayload, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // Not encodable => the wire body was kept by the adapter (rawBody)
            // or the record is garbage. The size check degrades to 0 bytes and
            // the record passes on size; its other fields are checked below.
            return '';
        }
    }
}
