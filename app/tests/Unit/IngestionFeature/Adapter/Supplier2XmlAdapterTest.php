<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Adapter;

use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Infrastructure\Adapter\Supplier2XmlAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class Supplier2XmlAdapterTest extends TestCase
{
    public function testParsesGoldenDump(): void
    {
        $client = new MockHttpClient([
            new MockResponse(
                file_get_contents(__DIR__ . '/../../Fixtures/s2_hotels.xml') ?: '',
                ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/xml']],
            ),
        ]);

        $adapter = new Supplier2XmlAdapter($client, new NullLogger());

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(1, $pages);

        /** @var NormalizedHotel $hotel */
        $hotel = $pages[0]->hotels[0];
        self::assertSame('s2', $hotel->supplierCode);
        self::assertSame('S2-H-00001', $hotel->supplierHotelId);
        self::assertSame('Ibis Moscow', $hotel->name);
        self::assertSame('55.7', $hotel->latitude);
        self::assertSame(3, $hotel->starRating);
        self::assertNull($hotel->description);
        self::assertNull($hotel->checkInTime);

        $room = $hotel->rooms[0];
        self::assertSame('Standard Twin', $room['room_type_name']);
        self::assertSame('8500.00', $room['price_per_night']);
        self::assertSame(5, $room['rooms_count']);
        self::assertSame('RUB', $room['currency']);
    }
}
