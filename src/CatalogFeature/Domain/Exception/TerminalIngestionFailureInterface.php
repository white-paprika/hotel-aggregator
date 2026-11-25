<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Exception;

/**
 * Taxonomy marker for terminal ingestion failures: the event can never be
 * written to canonical data, so it must not be retried (R4). Implementations
 * are thrown by the Domain (factory, matchers) and converted by the writer
 * into a CanonicalWriteResult::terminal() inside its transform phase — where
 * the terminal outcome becomes a value before any write. New terminal
 * failures extend the taxonomy by implementing this; the writer's conversion
 * site and the handler need no change.
 *
 * Structural contract (R1): implementations MUST be thrown BEFORE any write
 * in the transaction (the writer only converts them inside its read/construct
 * phase). Throwing after writes have begun would bypass the result path and
 * propagate as a transient-looking failure that is retried in vain.
 */
interface TerminalIngestionFailureInterface extends \Throwable
{
}
