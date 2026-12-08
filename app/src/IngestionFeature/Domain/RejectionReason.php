<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * Machine-readable classification of a rejected supplier record — the single
 * taxonomy shared by the adapter-level parse rejects and the contract gate.
 * The value is what lands in raw_quarantine.reason_code, the metric
 * dimension and the log line, so ops can group and alert on kinds instead of
 * grepping free text.
 *
 * One rejection standard: every uningestible record is either quarantined
 * under one of these reasons (record identified) or fails the pull loudly
 * (no record identity — transport/page-level corruption, not covered here).
 */
enum RejectionReason: string
{
    case MalformedJson = 'malformed_json';
    case MalformedRecord = 'malformed_record';
    case NonObjectRecord = 'non_object_record';
    case MissingField = 'missing_field';
    case InvalidTimestamp = 'invalid_timestamp';
    case InvalidStarRating = 'invalid_star_rating';
    case InvalidCoordinates = 'invalid_coordinates';
    case InvalidTime = 'invalid_time';
    case RecordTooLarge = 'record_too_large';
    case DescriptionTooLong = 'description_too_long';
    case TooManyPhotos = 'too_many_photos';
    case PhotoUrlTooLong = 'photo_url_too_long';
    case TooManyRooms = 'too_many_rooms';
}
