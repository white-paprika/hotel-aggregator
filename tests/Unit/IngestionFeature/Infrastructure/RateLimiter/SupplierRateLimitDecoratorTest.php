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

            public function pull(): iterable
            {
                $this->started = true;

                yield 'page-1';
            }
        };

        $factory = $this->factory(interval: '60 seconds');
        $factory->create('s1')->consume(1); // drain the bucket: next token in ~60s

        $decorator = new SupplierRateLimitDecorator($source, $factory, 's1');

        $this->expectException(SupplierPullFailedException::class);
        $this->expectExceptionMessage('Pull from s1 failed');

        iterator_to_array($decorator->pull());

        self::assertFalse($source->started, 'the adapter fetch must not begin when the wait is too long');
    }

    public function testFirstPageIsThrottledNotBypassed(): void
    {
        $factory = $this->factory(interval: '1 second');
        $factory->create('s1')->consume(1); // next token in ~1s — the first page must wait for it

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

    public function testEagerSourceIsNotCalledWhenTheWaitIsTooLong(): void
    {
        // an eager (non-generator) source fetches inside pull() itself — the
        // decorator must not even CALL it when the token is too far away
        $source = new class implements CatalogSourceInterface {
            public bool $fetched = false;

            public function pull(): iterable
            {
                $this->fetched = true;

                return ['page-1'];
            }
        };

        $factory = $this->factory(interval: '60 seconds');
        $factory->create('s1')->consume(1);

        $decorator = new SupplierRateLimitDecorator($source, $factory, 's1');

        $this->expectException(SupplierPullFailedException::class);

        iterator_to_array($decorator->pull());

        self::assertFalse($source->fetched, 'an eager source must not fetch before the token is granted');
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

            public function pull(): iterable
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
