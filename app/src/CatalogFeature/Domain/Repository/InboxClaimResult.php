<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Result of claiming a message in the ingestion inbox. Claimed = this delivery
 * owns the message and must record its final outcome; AlreadyClaimed = an
 * earlier delivery already did (duplicate).
 */
enum InboxClaimResult
{
    case Claimed;
    case AlreadyClaimed;
}
