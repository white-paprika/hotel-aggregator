<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Adapter;

use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Infrastructure\Adapter\Supplier4JsonlAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

final class Supplier4JsonlAdapterTest extends TestCase
{
    public function testStreamsOnePageAndYieldsNormalizedHotelsWithMedia(): void
    {
        $adapter = $this->adapter([
            new MockResponse(
                self::line('S4-H-000001', null) . self::line('S4-H-000010', 'MEDIA'),
                ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson']],
            ),
        ]);

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(1, $pages);
        $hotels = $pages[0]->hotels;
        self::assertCount(2, $hotels);
        self::assertSame('s4', $hotels[0]->supplierCode);
        self::assertSame('S4-H-000001', $hotels[0]->supplierHotelId);
        self::assertArrayNotHasKey('media', $hotels[0]->rawPayload);
        self::assertSame('MEDIA', $hotels[1]->rawPayload['media']);
        self::assertSame(rtrim(self::line('S4-H-000010', 'MEDIA'), "\n"), $hotels[1]->rawBody);
        self::assertNull($pages[0]->nextCursor, 'a short page ends the pull');
    }

    public function testPaginatesWithTheXNextSinceOverlap(): void
    {
        $requests = [];
        $adapter = $this->adapter([
            new MockResponse(
                self::line('S4-H-000001', null),
                ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson', 'X-Next-Since' => '2026-01-01T00:10:00Z']],
            ),
            new MockResponse(
                self::line('S4-H-000002', null),
                ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson']],
            ),
        ], $requests);

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(2, $pages);
        self::assertSame('2026-01-01T00:10:00Z', $pages[0]->nextCursor);
        self::assertNull($pages[1]->nextCursor);

        // the second request resumes one second EARLIER (keyset overlap)
        self::assertSame('2026-01-01T00:09:59Z', $requests[1]['query']['since']);
    }

    public function testSplitsOneResponseIntoByteBoundedSubPagesWithOneHttpRequest(): void
    {
        // budget ~2 lines: 4 rows must arrive as 2 sub-pages from ONE request;
        // the walk then continues (header said "full") and ends on the short page
        $adapter = new Supplier4JsonlAdapter(
            $this->client([
                new MockResponse(
                    self::line('S4-H-000001', null, '2026-01-01T00:00:01Z')
                    . self::line('S4-H-000002', null, '2026-01-01T00:00:02Z')
                    . self::line('S4-H-000003', null, '2026-01-01T00:00:03Z')
                    . self::line('S4-H-000004', null, '2026-01-01T00:00:04Z'),
                    ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson', 'X-Next-Since' => '2026-01-01T00:00:04Z']],
                ),
                new MockResponse(
                    self::line('S4-H-000005', null, '2026-01-01T00:00:05Z'),
                    ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson']],
                ),
            ]),
            new NullLogger(),
            self::lineBytes() * 2, // two lines per sub-page
        );

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(3, $pages);
        self::assertCount(2, $pages[0]->hotels);
        self::assertCount(2, $pages[1]->hotels);

        // an intermediate sub-page's cursor is its last row's updated_at...
        self::assertSame('2026-01-01T00:00:02Z', $pages[0]->nextCursor);
        // ...the final one uses the response header (== the last row)...
        self::assertSame('2026-01-01T00:00:04Z', $pages[1]->nextCursor);
        // ...and the short terminating page has none
        self::assertNull($pages[2]->nextCursor);
    }

    public function testFinalSubPageUsesTheResponseHeaderCursor(): void
    {
        $adapter = new Supplier4JsonlAdapter(
            $this->client([
                new MockResponse(
                    self::line('S4-H-000001', null, '2026-01-01T00:00:07Z'),
                    ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson', 'X-Next-Since' => '2026-01-01T00:00:07Z']],
                ),
                new MockResponse(
                    '',
                    ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson']],
                ),
            ]),
            new NullLogger(),
        );

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(1, $pages);
        self::assertSame('2026-01-01T00:00:07Z', $pages[0]->nextCursor);
    }

    public function testTruncationAfterSubPagesYieldsEarlierPagesThenFails(): void
    {
        // budget 1 line: the first complete line is yielded as a committed
        // sub-page, THEN the cut line fails the pull loudly (a partial
        // unflushed sub-page is never yielded — the next run re-fetches it)
        $adapter = new Supplier4JsonlAdapter(
            $this->client([
                new MockResponse(
                    self::line('S4-H-000001', null, '2026-01-01T00:00:05Z')
                    . self::line('S4-H-000002', null, '2026-01-01T00:00:06Z')
                    . '{"supplier_hotel_id":"S4-H-000003","name":"cut-o',
                    ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson']],
                ),
            ]),
            new NullLogger(),
            self::lineBytes(),
        );

        $pages = [];
        try {
            foreach ($adapter->pull() as $page) {
                $pages[] = $page;
            }
            self::fail('expected SupplierPullFailedException');
        } catch (SupplierPullFailedException $e) {
            self::assertStringContainsString('truncated dump stream', $e->getMessage());
        }

        // honest partial ingestion: the complete prefix was already yielded
        self::assertCount(1, $pages);
        self::assertInstanceOf(PullPage::class, $pages[0]);
        self::assertCount(1, $pages[0]->hotels);
        self::assertSame('S4-H-000001', $pages[0]->hotels[0]->supplierHotelId);
        self::assertSame('2026-01-01T00:00:05Z', $pages[0]->nextCursor);
    }

    public function testOversizedLineFailsTheContractGuard(): void
    {
        // a tiny per-line guard: any record above it is a supplier contract break
        $adapter = new Supplier4JsonlAdapter(
            $this->client([
                new MockResponse(
                    self::line('S4-H-000001', null),
                    ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson']],
                ),
            ]),
            new NullLogger(),
            1024 * 1024,
            100,
        );

        $this->expectException(SupplierPullFailedException::class);
        $this->expectExceptionMessage('contract guard');

        iterator_to_array($adapter->pull(), false);
    }

    public function testNonAdvancingCursorStopsThePull(): void
    {
        $adapter = $this->adapter([
            new MockResponse(
                self::line('S4-H-000001', null),
                ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson', 'X-Next-Since' => '2026-01-01T00:00:01Z']],
            ),
            // the overlap would send since=2026-01-01T00:00:00Z; a non-advancing
            // sim answers the same cursor again → the adapter must stop, not loop
            new MockResponse(
                self::line('S4-H-000001', null),
                ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson', 'X-Next-Since' => '2026-01-01T00:00:01Z']],
            ),
        ], $requests);

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(2, $pages, 'the second page is consumed, then the pull stops');
        self::assertCount(2, $requests);
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function client(array $responses): HttpClientInterface
    {
        return new MockHttpClient($responses);
    }

    /**
     * @param list<MockResponse> $responses
     * @param list<array<string, mixed>>|null $requests
     */
    private function adapter(array $responses, ?array &$requests = null): Supplier4JsonlAdapter
    {
        $inner = new MockHttpClient($responses);
        $requests = [];
        $recording = new class($inner, $requests) implements HttpClientInterface {
            /**
             * @param list<array<string, mixed>> $requests
             */
            public function __construct(
                private readonly MockHttpClient $inner,
                public array &$requests,
            ) {
            }

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                $this->requests[] = $options;

                return $this->inner->request($method, $url, $options);
            }

            public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
            {
                return $this->inner->stream($responses, $timeout);
            }

            public function withOptions(array $options): static
            {
                return $this;
            }
        };

        return new Supplier4JsonlAdapter($recording, new NullLogger());
    }

    private static function line(string $id, ?string $media, string $updatedAt = '2026-01-01T00:10:03Z'): string
    {
        $payload = [
            'supplier_hotel_id' => $id,
            'name' => 'Hotel',
            'city' => 'Moscow',
            'address' => '1 Test Street',
            'coordinates' => ['lat' => '55.7000', 'lng' => '37.6000'],
            'description' => null,
            'check_in_time' => '14:00',
            'check_out_time' => '12:00',
            'stars' => 4,
            'amenities' => ['wifi'],
            'photos' => [],
            'rooms' => [],
            'updated_at' => $updatedAt,
        ];
        if ($media !== null) {
            $payload['media'] = $media;
        }

        return json_encode($payload, JSON_THROW_ON_ERROR) . "\n";
    }

    private static function lineBytes(): int
    {
        return strlen(self::line('S4-H-000001', null));
    }
}
