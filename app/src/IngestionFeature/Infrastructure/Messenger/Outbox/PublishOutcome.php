<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger\Outbox;

/**
 * The classified result of handling one outbox row: the message was sent,
 * dropped as permanently corrupt, or the send failed (transient — fail-fast,
 * the row stays leased).
 */
enum PublishOutcome
{
    case Sent;
    case Dropped;
    case Failed;
}
