<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * Pure contract gate: validates at the normalization point. Returns the
 * first violation found or null. The record size is measured on rawBody —
 * the record's canonical wire form produced by the adapter.
 *
 * Besides the storage-oriented limits, the gate also checks the canonical
 * field invariants (star range, coordinate format, HH:MM times) so supplier
 * bugs are quarantined HERE, at the source, instead of surfacing later as a
 * terminal write failure (the writer's factory VOs remain the canonical
 * side's defense in depth).
 */
final class ContractValidator
{
    private const COORD_PATTERN = '/^-?\d{1,3}(\.\d{1,15})?$/';

    private const TIME_PATTERN = '/^\d{2}:\d{2}$/';

    public function violation(SupplierContract $contract, NormalizedHotel $hotel): ?ContractViolation
    {
        $body = $hotel->rawBody;

        if (strlen($body) > $contract->maxRecordBytes) {
            return new ContractViolation(
                RejectionReason::RecordTooLarge,
                sprintf(
                    'record is %d bytes, limit is %d',
                    strlen($body),
                    $contract->maxRecordBytes,
                ),
            );
        }

        if ($hotel->description !== null && mb_strlen($hotel->description) > $contract->maxDescriptionChars) {
            return new ContractViolation(
                RejectionReason::DescriptionTooLong,
                sprintf(
                    'description is %d chars, limit is %d',
                    mb_strlen($hotel->description),
                    $contract->maxDescriptionChars,
                ),
            );
        }

        if (count($hotel->photos) > $contract->maxPhotos) {
            return new ContractViolation(
                RejectionReason::TooManyPhotos,
                sprintf('photos count is %d, limit is %d', count($hotel->photos), $contract->maxPhotos),
            );
        }

        foreach ($hotel->photos as $url) {
            if (mb_strlen($url) > $contract->maxPhotoUrlChars) {
                return new ContractViolation(
                    RejectionReason::PhotoUrlTooLong,
                    sprintf('photo url is %d chars, limit is %d', mb_strlen($url), $contract->maxPhotoUrlChars),
                );
            }
        }

        if (count($hotel->rooms) > $contract->maxRooms) {
            return new ContractViolation(
                RejectionReason::TooManyRooms,
                sprintf('rooms count is %d, limit is %d', count($hotel->rooms), $contract->maxRooms),
            );
        }

        if ($hotel->starRating < 1 || $hotel->starRating > 5) {
            return new ContractViolation(
                RejectionReason::InvalidStarRating,
                sprintf('star rating must be between 1 and 5, got %d', $hotel->starRating),
            );
        }

        if (preg_match(self::COORD_PATTERN, $hotel->latitude) !== 1 || preg_match(self::COORD_PATTERN, $hotel->longitude) !== 1) {
            return new ContractViolation(
                RejectionReason::InvalidCoordinates,
                sprintf('coordinates "%s", "%s" are not decimal strings', $hotel->latitude, $hotel->longitude),
            );
        }

        foreach (['check_in' => $hotel->checkInTime, 'check_out' => $hotel->checkOutTime] as $label => $time) {
            if ($time !== null && preg_match(self::TIME_PATTERN, $time) !== 1) {
                return new ContractViolation(
                    RejectionReason::InvalidTime,
                    sprintf('invalid %s time "%s"; expected HH:MM', $label, $time),
                );
            }
        }

        return null;
    }
}
