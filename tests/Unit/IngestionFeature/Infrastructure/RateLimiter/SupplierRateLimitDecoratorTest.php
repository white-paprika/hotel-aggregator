<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure\RateLimiter;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Infrastructure\RateLimiter\SupplierRateLimitDecorator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class SupplierRateLimitDecoratorTest extends TestCase
{
    public function testYieldsPagesWhenTheBucketHasTokens(): void
    {
        $decorator = new SupplierRateLimitDecorator(
            $this->source(['page-1', 'page-2']),
            $this->factory(interval: '1 second'),
            's1',
        );

        self::assertSame(['page-1', 'page-2'], iterator_to_array($decorator->pull()));
    }

    public function testAbortsBeforeFetchingWhenTheWaitIsTooLong(): void
    {
        $source = new class implements CatalogSourceInterface {
            public bool $started = false;

            public function pull(): \Generator
            {
                $this->started = true;

                yield 'page-1';
            }
        };

        $factory = $this->factory(interval: '60 seconds');
        $factory->create()->consume(1); // drain the DECORATOR's bucket: next token in ~60s

        $decorator = new SupplierRateLimitDecorator($source, $factory, 's1');

        try {
            iterator_to_array($decorator->pull());
            self::fail('expected SupplierPullFailedException');
        } catch (SupplierPullFailedException $e) {
            self::assertStringContainsString('Pull from s1 failed', $e->getMessage());
        }

        self::assertFalse($source->started, 'the adapter fetch must not begin when the wait is too long');
    }

    public function testFirstPageIsThrottledNotBypassed(): void
    {
        $factory = $this->factory(interval: '1 second');
        $factory->create()->consume(1); // next token in ~1s — the first page must wait for it

        $decorator = new SupplierRateLimitDecorator(
            $this->source(['page-1']),
            $factory,
            's1',
        );

        $startedAt = microtime(true);
        $pages = iterator_to_array($decorator->pull());
        $elapsed = microtime(true) - $startedAt;

        self::assertSame(['page-1'], $pages);
        self::assertGreaterThanOrEqual(0.8, $elapsed, 'the first page must have waited for the token');
    }

    public function testTrailingTokenNeverAbortsASuccessfulPull(): void
    {
        // S2's shape: one page per pull, 600s cadence. The reserve-before-advance
        // protocol pays one trailing token after the last page — it must NOT
        // turn a successful fetch into a failure.
        $factory = $this->factory(interval: '60 seconds');

        $decorator = new SupplierRateLimitDecorator(
            $this->source(['page-1']),
            $factory,
            's2',
        );

        self::assertSame(['page-1'], iterator_to_array($decorator->pull()));
    }

    public function testTrailingTokenDoesNotConsumeTheNextWindow(): void
    {
        // one page, 60s cadence: the pull must consume exactly ONE token (the
        // page's) — the trailing peek must break WITHOUT consuming, otherwise
        // the wait after the pull would be ~120s instead of ~60s
        $factory = $this->factory(interval: '60 seconds');

        $decorator = new SupplierRateLimitDecorator(
            $this->source(['page-1']),
            $factory,
            's2',
        );

        self::assertSame(['page-1'], iterator_to_array($decorator->pull()));

        // measure the bucket state: reserve(1, generous max) returns the wait
        // for the next token — ~60s if the pull consumed ONE token, ~120s if
        // the trailing token was burned too (reserve(0) cannot measure an
        // empty bucket: it reports 0 there)
        $wait = $factory->create()->reserve(1, 1000)->getWaitDuration();

        self::assertGreaterThanOrEqual(50.0, $wait);
        self::assertLessThanOrEqual(61.0, $wait);
    }

    /**
     * @param list<mixed> $pages
     */
    private function source(array $pages): CatalogSourceInterface
    {
        return new class($pages) implements CatalogSourceInterface {
            public function __construct(private readonly array $pages)
            {
            }

            public function pull(): \Generator
            {
                yield from $this->pages;
            }
        };
    }

    private function factory(string $interval): RateLimiterFactory
    {
        return new RateLimiterFactory(
            [
                'id' => 's1_catalog',
                'policy' => 'token_bucket',
                'limit' => 1,
                'rate' => ['interval' => $interval, 'amount' => 1],
            ],
            new InMemoryStorage(),
        );
    }
}
