<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\RateLimiter;

/**
 * What a rate-limit reservation attempt produced, and therefore what the pull
 * loop should do next:
 *
 * - Granted:   the limiter granted the tokens (waiting inside $maxTime) —
 *              the next page may be fetched.
 * - NotNeeded: the page costs no tokens (S2 beyond the first page: its single
 *              request was already charged to the first page) — nothing to
 *              reserve, the next page may be fetched.
 * - Stop:      the limiter cannot grant a token mid-pull (expected
 *              operation, already logged) — the loop breaks and the
 *              remaining pages resume next window.
 */
enum ReserveOutcome
{
    case Granted;
    case NotNeeded;
    case Stop;
}
