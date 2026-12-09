<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Adapter;

use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\RejectionReason;
use App\IngestionFeature\Infrastructure\Adapter\Supplier1JsonlAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class Supplier1JsonlAdapterTest extends TestCase
{
    public function testParsesGoldenPage(): void
    {
        $client = new MockHttpClient([
            new MockResponse(
                file_get_contents(__DIR__ . '/../../Fixtures/s1_page.jsonl') ?: '',
                ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/x-ndjson']],
            ),
        ]);

        $adapter = new Supplier1JsonlAdapter($client, new NullLogger());

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(1, $pages);

        $hotels = $pages[0]->hotels;
        self::assertCount(2, $hotels);

        $first = $hotels[0];
        self::assertSame('s1', $first->supplierCode);
        self::assertSame('S1-H-000001', $first->supplierHotelId);
        self::assertSame('Moscow', $first->city);
        self::assertSame('55.7558', $first->latitude);
        self::assertSame(4, $first->starRating);
        self::assertSame('14:00', $first->checkInTime);
        self::assertCount(1, $first->photos);
        self::assertSame('Standard Double', $first->rooms[0]['room_type_name']);
        self::assertSame('2026-01-01T00:10:03+00:00', $first->updatedAt->format(\DateTimeInterface::ATOM));
        self::assertSame('S1-H-000001', $first->rawPayload['supplier_hotel_id']);
    }

    public function testFollowsCursorWithOneSecondOverlapAndStopsOnShortPage(): void
    {
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = $options['query'] ?? [];

            $page = (string) file_get_contents(__DIR__ . '/../../Fixtures/s1_page.jsonl');

            if (count($requests) === 1) {
                return new MockResponse($page, [
                    'http_code' => 200,
                    'response_headers' => ['X-Next-Since' => '2026-01-01T00:10:04Z'],
                ]);
            }

            // second page: short page, no cursor → done
            return new MockResponse("", ['http_code' => 200]);
        });

        $adapter = new Supplier1JsonlAdapter($client, new NullLogger());

        $pages = iterator_to_array($adapter->pull(), false);

        // The empty short page is not yielded, but the pull made both requests.
        self::assertCount(1, $pages);
        self::assertCount(2, $requests);
        // first page: no cursor
        self::assertArrayNotHasKey('since', $requests[0]);
        // −1s overlap: the cursor moves to (cutoff − 1 second)
        self::assertSame('2026-01-01T00:10:03Z', $requests[1]['since']);
        self::assertSame(1000, $requests[1]['limit']);
    }

    public function testClassifiesMalformedLinesIntoRejectedInsteadOfSkipping(): void
    {
        $content = "not-json\n" . (string) file_get_contents(__DIR__ . '/../../Fixtures/s1_page.jsonl');

        $client = new MockHttpClient([
            new MockResponse($content, ['http_code' => 200]),
        ]);

        $adapter = new Supplier1JsonlAdapter($client, new NullLogger());

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(1, $pages);
        self::assertCount(2, $pages[0]->hotels, 'the valid records still flow');
        self::assertCount(1, $pages[0]->rejected);

        $rejected = $pages[0]->rejected[0];
        self::assertSame(RejectionReason::MalformedJson, $rejected->rejectionReason);
        self::assertSame('not-json', $rejected->rawBody, 'the verbatim line is preserved for quarantine');
        self::assertNull($rejected->supplierHotelId, 'the id is unparseable — the pull derives it');
    }

    public function testClassifiesOversizedLinesWithoutDecoding(): void
    {
        $oversized = json_encode([
            'supplier_hotel_id' => 'S1-H-BIG',
            'blob' => str_repeat('x', 300_000),
        ], JSON_THROW_ON_ERROR);

        $client = new MockHttpClient([
            new MockResponse($oversized . "\n", ['http_code' => 200]),
        ]);

        $adapter = new Supplier1JsonlAdapter($client, new NullLogger());

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(1, $pages);
        self::assertSame([], $pages[0]->hotels);
        self::assertCount(1, $pages[0]->rejected);
        self::assertSame(RejectionReason::RecordTooLarge, $pages[0]->rejected[0]->rejectionReason);
        self::assertSame($oversized, $pages[0]->rejected[0]->rawBody);
    }

    public function testClassifiesAMissingFieldWithTheExtractedHotelId(): void
    {
        $line = '{"supplier_hotel_id":"S1-H-000042","city":"Moscow"}'; // no name/coords/rooms

        $client = new MockHttpClient([
            new MockResponse($line . "\n", ['http_code' => 200]),
        ]);

        $adapter = new Supplier1JsonlAdapter($client, new NullLogger());

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(1, $pages);
        self::assertSame([], $pages[0]->hotels);
        self::assertCount(1, $pages[0]->rejected);
        self::assertSame(RejectionReason::MissingField, $pages[0]->rejected[0]->rejectionReason);
        self::assertSame('S1-H-000042', $pages[0]->rejected[0]->supplierHotelId);
        self::assertSame($line, $pages[0]->rejected[0]->rawBody);
    }

    public function testAPageAboveTheDeclaredCeilingFailsLoudly(): void
    {
        // the buffered-by-design S1 page must fail on its DECLARED size
        // before the body is buffered — the injectable ceiling makes the
        // tripwire testable without a 256 MiB fixture.
        $client = new MockHttpClient([
            new MockResponse(str_repeat('x', 11), [
                'http_code' => 200,
                'response_headers' => ['Content-Length' => '11'],
            ]),
        ]);

        $adapter = new Supplier1JsonlAdapter($client, new NullLogger(), maxPageBytes: 10);

        $this->expectException(\App\IngestionFeature\Domain\Exception\SupplierPullFailedException::class);
        $this->expectExceptionMessage('page ceiling');

        iterator_to_array($adapter->pull(), false);
    }
}
