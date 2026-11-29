<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\RateLimiter;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Port decorator: one token per fetched page, state shared in Redis
 * (symfony/rate-limiter + RedisStore). The pull is the one place allowed to
 * wait — a short wait is fine, a very long one (S2's 10-minute window) aborts
 * with a clear "re-run later" instead of blocking the batch.
 *
 * The token is reserved BEFORE the inner generator advances: the adapter's
 * HTTP fetch happens on rewind()/next(), so checking afterwards would let the
 * first page of every pull bypass the cadence — and S2 (one page = the whole
 * XML dump) would fetch the entire dump before aborting. Manual
 * rewind/next/valid/current plumbing instead of foreach on purpose.
 */
final class SupplierRateLimitDecorator implements CatalogSourceInterface
{
    private const MAX_WAIT_SECONDS = 30;

    public function __construct(
        private readonly CatalogSourceInterface $inner,
        private readonly RateLimiterFactory $limiterFactory,
        private readonly string $supplierCode,
    ) {
    }

    public function pull(): iterable
    {
        $limiter = $this->limiterFactory->create();
        $inner = $this->inner->pull();
        $started = false;

        while (true) {
            $rateLimit = $limiter->reserve(1);

            if ($rateLimit->getWaitDuration() > self::MAX_WAIT_SECONDS) {
                throw new SupplierPullFailedException(
                    $this->supplierCode,
                    sprintf(
                        'catalog rate limit exhausted; retry in ~%d seconds',
                        (int) $rateLimit->getWaitDuration(),
                    ),
                );
            }

            $rateLimit->wait();

            // the fetch happens here — only AFTER the token was granted
            $started ? $inner->next() : $inner->rewind();
            $started = true;

            if (!$inner->valid()) {
                break;
            }

            yield $inner->current();
        }
    }
}
