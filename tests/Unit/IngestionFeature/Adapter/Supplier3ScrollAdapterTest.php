<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Adapter;

use App\IngestionFeature\Domain\NormalizedHotel;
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

        /** @var NormalizedHotel $hotel */
        $hotel = $pages[0][0];
        self::assertSame('s3', $hotel->supplierCode);
        self::assertSame('S3-H-00001', $hotel->supplierHotelId);
        self::assertSame('Grand Moscow', $hotel->name);
        self::assertSame(5, $hotel->starRating);
        self::assertSame('9000.00', $hotel->rooms[0]['price_per_night']);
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
