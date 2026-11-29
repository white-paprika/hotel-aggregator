<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\RateLimiter;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Port decorator: one token per fetched page, state shared in Redis
 * (symfony/rate-limiter + RedisStore). The pull is the one place allowed to
 * wait — a short wait is fine, a very long one aborts instead of blocking the
 * batch.
 *
 * The token is reserved BEFORE the inner source is touched, so the first page
 * is gated like every other and a throttled pull aborts before fetching
 * anything (S2: the whole XML dump). The reserve-before-advance protocol
 * inherently pays ONE trailing token per pull — the loop cannot know the last
 * page exists without advancing. That trailing token must not kill a
 * successful pull, so the long-wait rule is: abort only before the first page
 * was yielded; afterwards, stop the pull gracefully (partial progress is
 * resumable via the supplier cursors).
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

    public function pull(): \Generator
    {
        $limiter = $this->limiterFactory->create();
        $inner = null;
        $yielded = false;

        while (true) {
            $rateLimit = $limiter->reserve(1);

            if ($rateLimit->getWaitDuration() > self::MAX_WAIT_SECONDS) {
                if (!$yielded) {
                    throw new SupplierPullFailedException(
                        $this->supplierCode,
                        sprintf(
                            'catalog rate limit exhausted; retry in ~%d seconds',
                            (int) $rateLimit->getWaitDuration(),
                        ),
                    );
                }

                break; // trailing token after real work — finish, never abort
            }

            $rateLimit->wait();

            // the inner source is created only AFTER the token was granted;
            // a Generator is lazy — the actual fetch happens on rewind()/next()
            // (the port return type : \Generator guarantees the laziness)
            if ($inner === null) {
                $inner = $this->inner->pull();
                $inner->rewind();
            } else {
                $inner->next();
            }

            if (!$inner->valid()) {
                break;
            }

            $yielded = true;
            yield $inner->current();
        }
    }
}
