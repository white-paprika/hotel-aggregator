<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\RateLimiter;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullShape;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\Exception\MaxWaitDurationExceededException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Port decorator: one rate-limiter token per fetched page, state shared in
 * Redis (symfony/rate-limiter + RedisStore). The pull is the one place
 * allowed to wait — a short wait is fine, a very long one aborts instead of
 * blocking the batch.
 *
 * The token is reserved BEFORE the inner source is touched, so the first page
 * is gated like every other and a throttled pull aborts before fetching
 * anything (S2: the whole XML dump). reserve() is called with $maxTime:
 * when the wait exceeds it, the limiter throws WITHOUT consuming the token.
 * That is what keeps the protocol's inevitable trailing token (the loop can
 * only discover the last page by advancing) harmless — the final iteration
 * breaks without burning the next window's token, which would otherwise
 * throttle the next run and halve the effective cadence.
 */
final class SupplierRateLimitDecorator implements CatalogSourceInterface
{
    private const MAX_WAIT_SECONDS = 30;

    public function __construct(
        private readonly CatalogSourceInterface $inner,
        private readonly RateLimiterFactory $limiterFactory,
        private readonly string $supplierCode,
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function pullShape(): PullShape
    {
        return $this->inner->pullShape();
    }

    public function pull(?string $cursor = null): \Generator
    {
        $limiter = $this->limiterFactory->create();
        $shape = $this->inner->pullShape();
        $inner = null;
        $pages = 0;

        while (true) {
            $reserveOutcome = $this->reserveForNextPage($limiter, $pages, $shape);

            if ($reserveOutcome === ReserveOutcome::Stop) {
                break;
            }

            // the inner source is created only AFTER the token was granted;
            // a Generator is lazy — the actual fetch happens on rewind()/next()
            // (the port return type : \Generator guarantees the laziness)
            if ($inner === null) {
                $inner = $this->inner->pull($cursor);
                $inner->rewind();
            } else {
                $inner->next();
            }

            if (!$inner->valid()) {
                break;
            }

            ++$pages;
            yield $inner->current();
        }
    }

    /**
     * Reserves the tokens for the page about to be fetched and reports what
     * happened: Granted and NotNeeded let the loop continue; Stop comes only
     * when the limiter cannot grant a token after real work was done (already
     * logged) — the caller breaks and the remaining pages resume next window.
     */
    private function reserveForNextPage(LimiterInterface $limiter, int $pagesDone, PullShape $shape): ReserveOutcome
    {
        $isFirstPage = $pagesDone === 0;

        // one token per HTTP request — the first page always makes at least
        // one, which is what gates every pull
        $tokens = $shape->requestsForNextPage($isFirstPage);

        if ($tokens === 0) {
            // a slice of the request the first page already paid for (PerPull)
            return ReserveOutcome::NotNeeded;
        }

        try {
            $limiter->reserve($tokens, self::MAX_WAIT_SECONDS)->wait();

            return ReserveOutcome::Granted;
        } catch (MaxWaitDurationExceededException $e) {
            // the first page is the only point where nothing has been fetched
            // yet — a refusal here must fail loudly, not log-and-resume
            if ($isFirstPage) {
                throw new SupplierPullFailedException(
                    $this->supplierCode,
                    sprintf(
                        'catalog rate limit exhausted; retry in ~%d seconds',
                        (int) ($e->getRateLimit()->getRetryAfter()->getTimestamp() - time()),
                    ),
                );
            }

            // trailing token after real work — the limiter consumed nothing;
            // the remaining pages continue next window
            $this->integrationLogger->warning('Pull throttled; continuing next window', [
                'supplier_id' => $this->supplierCode,
                'outcome' => 'pull_throttled',
                'pages' => $pagesDone,
            ]);

            return ReserveOutcome::Stop; // throttled mid-pull
        }
    }
}
