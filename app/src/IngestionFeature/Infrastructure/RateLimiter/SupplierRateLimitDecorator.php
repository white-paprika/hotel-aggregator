<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\RateLimiter;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\Exception\MaxWaitDurationExceededException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Port decorator: one token per fetched page, state shared in Redis
 * (symfony/rate-limiter + RedisStore). The pull is the one place allowed to
 * wait — a short wait is fine, a very long one aborts instead of blocking the
 * batch.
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

    public function isSingleRequest(): bool
    {
        return $this->inner->isSingleRequest();
    }

    public function pull(?string $cursor = null): \Generator
    {
        $limiter = $this->limiterFactory->create();
        $inner = null;
        $pages = 0;

        // S2 serves the whole catalog in one streamed response: its pages are
        // slices of a single request, so the token granularity is one per PULL
        // (not per page). S1/S3 keep one token per page/request.
        $reservePerPage = !$this->inner->isSingleRequest();

        while (true) {
            if ($reservePerPage || $pages === 0) {
                try {
                    $rateLimit = $limiter->reserve(1, self::MAX_WAIT_SECONDS);
                } catch (MaxWaitDurationExceededException $e) {
                    if ($pages === 0) {
                        throw new SupplierPullFailedException(
                            $this->supplierCode,
                            sprintf(
                                'catalog rate limit exhausted; retry in ~%d seconds',
                                (int) ($e->getRateLimit()->getRetryAfter()->getTimestamp() - time()),
                            ),
                        );
                    }

                    // trailing token after real work — the limiter consumed
                    // nothing; the remaining pages continue next window
                    $this->integrationLogger->warning('Pull throttled; continuing next window', [
                        'supplier_id' => $this->supplierCode,
                        'outcome' => 'pull_throttled',
                        'pages' => $pages,
                    ]);
                    break;
                }

                $rateLimit->wait();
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
}
