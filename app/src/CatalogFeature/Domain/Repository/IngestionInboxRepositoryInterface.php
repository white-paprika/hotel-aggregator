<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Domain port for the dedupe inbox: at-least-once → exactly-once.
 */
interface IngestionInboxRepositoryInterface
{
    /**
     * Claim-or-detect-duplicate in one statement: inserts the inbox row
     * (the claim) and reports whether the row already existed. The claim
     * commits only together with the caller's final outcome.
     */
    public function claim(string $messageId): InboxClaimResult;
}
