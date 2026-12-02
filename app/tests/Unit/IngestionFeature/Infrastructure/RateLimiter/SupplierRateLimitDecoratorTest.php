<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure\RateLimiter;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\API\Service\PullShape;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Infrastructure\RateLimiter\SupplierRateLimitDecorator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class SupplierRateLimitDecoratorTest extends TestCase
{
    public function testYieldsPagesWhenTheBucketHasTokens(): void
    {
        $decorator = new SupplierRateLimitDecorator(
            $this->source([new PullPage(['page-1'], 'c1'), new PullPage(['page-2'], null)]),
            $this->factory(interval: '1 second'),
            's1',
            new NullLogger(),
        );

        self::assertSame(['page-1', 'page-2'], array_map(
            static fn (PullPage $page): mixed => $page->hotels[0],
            iterator_to_array($decorator->pull()),
        ));
    }

    public function testForwardsTheResumeCursorToTheInnerSource(): void
    {
        $source = new class implements CatalogSourceInterface {
            public ?string $receivedCursor = null;

            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
            {
                $this->receivedCursor = $cursor;

                yield new PullPage([], null);
            }
        };

        $decorator = new SupplierRateLimitDecorator($source, $this->factory('1 second'), 's1', new NullLogger());

        iterator_to_array($decorator->pull('resume-here'));

        self::assertSame('resume-here', $source->receivedCursor);
    }

    public function testAbortsBeforeFetchingWhenTheWaitIsTooLong(): void
    {
        $source = new class implements CatalogSourceInterface {
            public bool $started = false;

            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
            {
                $this->started = true;

                yield new PullPage(['page-1'], null);
            }
        };

        $factory = $this->factory(interval: '60 seconds');
        $factory->create()->consume(1); // drain the DECORATOR's bucket: next token in ~60s

        $decorator = new SupplierRateLimitDecorator($source, $factory, 's1', new NullLogger());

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
            $this->source([new PullPage(['page-1'], null)]),
            $factory,
            's1',
            new NullLogger(),
        );

        $startedAt = microtime(true);
        $pages = iterator_to_array($decorator->pull());
        $elapsed = microtime(true) - $startedAt;

        self::assertCount(1, $pages);
        self::assertGreaterThanOrEqual(0.8, $elapsed, 'the first page must have waited for the token');
    }

    public function testTrailingTokenNeverAbortsASuccessfulPull(): void
    {
        // S2's shape: one page per pull, 600s cadence. The reserve-before-advance
        // protocol pays one trailing token after the last page — it must NOT
        // turn a successful fetch into a failure.
        $factory = $this->factory(interval: '60 seconds');

        $decorator = new SupplierRateLimitDecorator(
            $this->source([new PullPage(['page-1'], null)]),
            $factory,
            's2',
            new NullLogger(),
        );

        self::assertCount(1, iterator_to_array($decorator->pull()));
    }

    public function testTrailingTokenDoesNotConsumeTheNextWindow(): void
    {
        // one page, 60s cadence: the pull must consume exactly ONE token (the
        // page's) — the trailing maxTime throw must break WITHOUT consuming,
        // otherwise the wait after the pull would be ~120s instead of ~60s
        $factory = $this->factory(interval: '60 seconds');

        $decorator = new SupplierRateLimitDecorator(
            $this->source([new PullPage(['page-1'], null)]),
            $factory,
            's2',
            new NullLogger(),
        );

        self::assertCount(1, iterator_to_array($decorator->pull()));

        // measure the bucket state: reserve(1, generous max) returns the wait
        // for the next token — ~60s if the pull consumed ONE token, ~120s if
        // the trailing token was burned too (reserve(0) cannot measure an
        // empty bucket: it reports 0 there)
        $wait = $factory->create()->reserve(1, 1000)->getWaitDuration();

        self::assertGreaterThanOrEqual(50.0, $wait);
        self::assertLessThanOrEqual(61.0, $wait);
    }

    public function testPerPullShapeChargesOnlyTheFirstPage(): void
    {
        $factory = $this->factory(interval: '60 seconds');

        $source = new class implements CatalogSourceInterface {
            public function pullShape(): PullShape
            {
                return PullShape::PerPull;
            }

            public function pull(?string $cursor = null): \Generator
            {
                yield new PullPage(['page-1'], null);
                yield new PullPage(['page-2'], null);
                yield new PullPage(['page-3'], null);
            }
        };

        $decorator = new SupplierRateLimitDecorator($source, $factory, 's2', new NullLogger());

        // all three pages flow from ONE token — the pull must not wait 60s
        // between page-1 and page-2 (per-page tokens would)
        $startedAt = microtime(true);
        $pages = iterator_to_array($decorator->pull());
        $elapsed = microtime(true) - $startedAt;

        self::assertCount(3, $pages);
        self::assertLessThan(5.0, $elapsed, 'PerPull slices must not wait for tokens');

        $wait = $factory->create()->reserve(1, 1000)->getWaitDuration();
        self::assertGreaterThanOrEqual(50.0, $wait);
        self::assertLessThanOrEqual(61.0, $wait);
    }

    /**
     * @param list<PullPage> $pages
     */
    private function source(array $pages): CatalogSourceInterface
    {
        return new class($pages) implements CatalogSourceInterface {
            public function __construct(private readonly array $pages)
            {
            }

            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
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
