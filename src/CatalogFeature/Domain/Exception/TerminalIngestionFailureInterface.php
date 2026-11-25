<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Exception;

/**
 * Taxonomy marker for terminal ingestion failures: the event can never be
 * written to canonical data, so the handler records the reason and acks —
 * never retries (R4: classify before catching, catch the marker — not each
 * concrete type; new terminal failures extend the taxonomy by implementing
 * this, without touching the handler).
 *
 * Structural contract (R1): implementations MUST be thrown BEFORE any write
 * in the transaction. The handler swallows them, and the transaction
 * middleware commits whatever was written — so a terminal exception thrown
 * after writes have begun would commit partial state silently. Pre-write
 * throws leave nothing half-written by construction, and the handler
 * commits exactly gate + failure record.
 */
interface TerminalIngestionFailureInterface extends \Throwable
{
}
