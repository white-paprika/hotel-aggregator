<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Exception;

/**
 * Machine-readable kind of a terminal ingestion failure — the failure record
 * and the integration log carry it, so ops can group/alert on kinds instead
 * of grepping free-text reasons (B3). The kind is persisted as this string
 * value in ingestion_failures.failure_kind.
 */
enum TerminalReason: string
{
    case InvalidData = 'invalid_data';
    case InvalidMessageId = 'invalid_message_id';
    case MissingLink = 'missing_link';
    case UnsupportedSchema = 'unsupported_schema';
    case UnknownRoomType = 'unknown_room_type';
}
