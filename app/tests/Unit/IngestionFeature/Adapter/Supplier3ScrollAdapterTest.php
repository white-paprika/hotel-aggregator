<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Adapter;

use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\RejectionReason;
use App\IngestionFeature\Infrastructure\Adapter\Supplier3ScrollAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class Supplier3ScrollAdapterTest extends TestCase
{
    public function testParsesGoldenPage(): void
    {
        $client = new MockHttpClient([
            new MockResponse(
                file_get_contents(__DIR__ . '/../../Fixtures/s3_page.json') ?: '',
                ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']],
            ),
        ]);

        $adapter = new Supplier3ScrollAdapter($client, new NullLogger());

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(1, $pages);

        $hotel = $pages[0]->hotels[0];
        self::assertSame('s3', $hotel->supplierCode);
        self::assertSame('S3-H-00001', $hotel->supplierHotelId);
        self::assertSame('Grand Moscow', $hotel->name);
        self::assertSame(5, $hotel->starRating);
        self::assertSame('9000.00', $hotel->rooms[0]['price_per_night']);
    }

    public function testRawBodyIsTheVerbatimSourceSliceNotAReencode(): void
    {
        // Deliberately unusual formatting: a re-encode would collapse this,
        // so matching the odd spacing proves the slice is source text.
        $page = <<<'JSON'
{"hotels": [
   {  "supplier_hotel_id" : "S3-H-00042", "name": "Spaced Hotel", "city": "Moscow",
      "coordinates": {"lat": "55.7", "lng": "37.6"}, "stars": 4,
      "rooms": [], "updated_at": "2026-01-01T00:00:02Z" }
], "next_cursor": null}
JSON;

        $client = new MockHttpClient([
            new MockResponse($page, ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']]),
        ]);

        $adapter = new Supplier3ScrollAdapter($client, new NullLogger());

        $hotel = iterator_to_array($adapter->pull(), false)[0]->hotels[0];

        self::assertSame(
            '{  "supplier_hotel_id" : "S3-H-00042", "name": "Spaced Hotel", "city": "Moscow",' . "\n"
            . '      "coordinates": {"lat": "55.7", "lng": "37.6"}, "stars": 4,' . "\n"
            . '      "rooms": [], "updated_at": "2026-01-01T00:00:02Z" }',
            $hotel->rawBody,
        );
    }

    public function testClassifiesAnUnparseableRecordWithItsSlice(): void
    {
        $page = <<<'JSON'
{"hotels": [
   {  "supplier_hotel_id" : "S3-H-00042", "name": "Spaced Hotel", "city": "Moscow",
      "coordinates": {"lat": "55.7", "lng": "37.6"}, "stars": 4,
      "rooms": [], "updated_at": "2026-01-01T00:00:02Z" },
   "not-an-object",
   {  "supplier_hotel_id" : "S3-H-00043", "city": "Moscow" }
], "next_cursor": null}
JSON;

        $client = new MockHttpClient([
            new MockResponse($page, ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']]),
        ]);

        $adapter = new Supplier3ScrollAdapter($client, new NullLogger());

        $result = iterator_to_array($adapter->pull(), false)[0];

        self::assertCount(1, $result->hotels);
        self::assertSame('S3-H-00042', $result->hotels[0]->supplierHotelId);

        self::assertCount(2, $result->rejected);
        self::assertSame(RejectionReason::NonObjectRecord, $result->rejected[0]->rejectionReason);
        self::assertSame('"not-an-object"', $result->rejected[0]->rawBody, 'the verbatim slice is preserved');
        self::assertNull($result->rejected[0]->supplierHotelId);

        self::assertSame(RejectionReason::MissingField, $result->rejected[1]->rejectionReason);
        self::assertSame('S3-H-00043', $result->rejected[1]->supplierHotelId, 'the id is extracted from the partial record');
    }

    public function testFollowsNextCursorUntilNull(): void
    {
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = $options['query'] ?? [];

            $page = (string) file_get_contents(__DIR__ . '/../../Fixtures/s3_page.json');

            if (count($requests) === 1) {
                $body = json_decode($page, true, flags: JSON_THROW_ON_ERROR);
                $body['next_cursor'] = 'S3-H-00001';

                return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => 200]);
            }

            return new MockResponse($page, ['http_code' => 200]); // next_cursor: null → done
        });

        $adapter = new Supplier3ScrollAdapter($client, new NullLogger());

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(2, $pages);
        self::assertSame('S3-H-00001', $requests[1]['cursor'] ?? null);
        self::assertSame(100, $requests[0]['limit']);
    }
}
