<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Adapter;

use App\IngestionFeature\API\Service\PullShape;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\RejectionReason;
use App\IngestionFeature\Infrastructure\Adapter\Supplier2XmlAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class Supplier2XmlAdapterTest extends TestCase
{
    public function testParsesGoldenDump(): void
    {
        $adapter = $this->adapter((string) file_get_contents(__DIR__ . '/../../Fixtures/s2_hotels.xml'));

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
        self::assertNotNull($hotel->rawBody);
        self::assertStringContainsString('<hotel id="S2-H-00001"', $hotel->rawBody);

        $room = $hotel->rooms[0];
        self::assertSame('Standard Twin', $room['room_type_name']);
        self::assertSame('8500.00', $room['price_per_night']);
        self::assertSame(5, $room['rooms_count']);
        self::assertSame('RUB', $room['currency']);
    }

    public function testPullShapeIsPerPull(): void
    {
        self::assertSame(PullShape::PerPull, $this->adapter('<hotels></hotels>')->pullShape());
    }

    public function testChunksTheDocumentIntoBoundedPages(): void
    {
        $adapter = $this->adapter($this->document(2500));

        $pages = iterator_to_array($adapter->pull(), false);

        self::assertCount(3, $pages);
        self::assertCount(1000, $pages[0]->hotels);
        self::assertCount(1000, $pages[1]->hotels);
        self::assertCount(500, $pages[2]->hotels);
        self::assertNull($pages[2]->nextCursor);
        self::assertSame('S2-H-00001', $pages[0]->hotels[0]->supplierHotelId);
        self::assertSame('S2-H-02500', $pages[2]->hotels[499]->supplierHotelId);
    }

    public function testMalformedDocumentFailsThePull(): void
    {
        $adapter = $this->adapter('<hotels><hotel id="S2-H-1" stars="3" updated_at="2026-01-01T00:00:00Z"><name>Broken</hotels>');

        $this->expectException(\App\IngestionFeature\Domain\Exception\SupplierPullFailedException::class);
        $this->expectExceptionMessage('malformed XML document');

        iterator_to_array($adapter->pull(), false);
    }

    public function testClassifiesAnIncompleteHotelElementIntoRejected(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><hotels generated_at="2026-01-01T00:00:00Z">'
            . '<hotel id="S2-H-00001" stars="3" updated_at="2026-01-01T00:00:00Z">'
            . '<name>Ibis Moscow</name><city>Moscow</city><coordinates lat="55.7" lng="37.6"/>'
            . '<rooms><room><type>Standard Twin</type><capacity>2</capacity><rooms_count>5</rooms_count>'
            . '<price_per_night currency="RUB">8500.00</price_per_night></room></rooms></hotel>'
            . '<hotel id="S2-H-BROKEN" stars="3" updated_at="2026-01-01T00:00:00Z">'
            . '<city>Moscow</city></hotel>' // no name, no coordinates, no rooms
            . '</hotels>';

        $pages = iterator_to_array($this->adapter($xml)->pull(), false);

        self::assertCount(1, $pages);
        self::assertCount(1, $pages[0]->hotels);
        self::assertSame('S2-H-00001', $pages[0]->hotels[0]->supplierHotelId);

        self::assertCount(1, $pages[0]->rejected);
        self::assertSame(RejectionReason::MissingField, $pages[0]->rejected[0]->rejectionReason);
        self::assertSame('S2-H-BROKEN', $pages[0]->rejected[0]->supplierHotelId);
        self::assertStringContainsString('S2-H-BROKEN', $pages[0]->rejected[0]->rawBody, 'the verbatim element is preserved');
    }

    private function adapter(string $xml): Supplier2XmlAdapter
    {
        $client = new MockHttpClient([
            new MockResponse(
                $xml,
                ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/xml']],
            ),
        ]);

        return new Supplier2XmlAdapter($client);
    }

    private function document(int $hotels): string
    {
        $lines = ['<?xml version="1.0" encoding="UTF-8"?>', '<hotels generated_at="2026-01-01T00:00:00Z">'];

        for ($i = 1; $i <= $hotels; ++$i) {
            $lines[] = sprintf(
                '<hotel id="S2-H-%05d" stars="3" updated_at="2026-01-01T00:00:00Z">'
                . '<name>Hotel %d</name><city>Moscow</city><address>Street %d</address>'
                . '<coordinates lat="55.7" lng="37.6"/>'
                . '<rooms><room><type>Standard Twin</type><capacity>2</capacity><rooms_count>5</rooms_count>'
                . '<price_per_night currency="RUB">8500.00</price_per_night>'
                . '<cancellation_policy><type>free_until</type><free_until>2026-01-10</free_until><penalty_percent>0</penalty_percent></cancellation_policy>'
                . '</room></rooms></hotel>',
                $i,
                $i,
                $i,
            );
        }

        $lines[] = '</hotels>';

        return implode("\n", $lines);
    }
}
