<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure\Messenger\Outbox;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\IngestionFeature\Infrastructure\Messenger\Outbox\OutboxPayloadDecoder;
use PHPUnit\Framework\TestCase;

final class OutboxPayloadDecoderTest extends TestCase
{
    public function testOversizedPayloadIsCorruptBeforeDecoding(): void
    {
        $decoded = (new OutboxPayloadDecoder(maxPayloadBytes: 10))->decode(str_repeat('x', 11));

        self::assertTrue($decoded->isCorrupt());
        self::assertNull($decoded->message);
        self::assertSame('payload exceeds size limit', $decoded->problem);
        self::assertSame('11', $decoded->reason);
    }

    public function testValidEventDecodesToMessage(): void
    {
        $event = $this->event();

        $decoded = (new OutboxPayloadDecoder(1_048_576))->decode(serialize($event));

        self::assertFalse($decoded->isCorrupt());
        self::assertInstanceOf(NormalizedHotelEvent::class, $decoded->message);
        self::assertNull($decoded->problem);
        self::assertNull($decoded->reason);
    }

    public function testForeignClassIsCorrupt(): void
    {
        $decoded = (new OutboxPayloadDecoder(1_048_576))->decode(serialize(new \stdClass()));

        self::assertTrue($decoded->isCorrupt());
        self::assertNull($decoded->message);
        self::assertSame('is not a NormalizedHotelEvent', $decoded->problem);
    }

    public function testMalformedPayloadIsCorrupt(): void
    {
        $decoded = (new OutboxPayloadDecoder(1_048_576))->decode('not serialized data');

        self::assertTrue($decoded->isCorrupt());
        self::assertNull($decoded->message);
        self::assertSame('is not a NormalizedHotelEvent', $decoded->problem);
    }

    public function testWronglyTypedEventIsCorrupt(): void
    {
        // a crafted NormalizedHotelEvent with a wrong-typed property — PHP's
        // unserialize refuses it, and the decode must classify it as corrupt
        $payload = sprintf(
            'O:%d:"%s":1:{s:10:"starRating";s:1:"x";}',
            strlen(NormalizedHotelEvent::class),
            NormalizedHotelEvent::class,
        );

        $decoded = (new OutboxPayloadDecoder(1_048_576))->decode($payload);

        self::assertTrue($decoded->isCorrupt());
        self::assertNotNull($decoded->problem);
    }

    private function event(): NormalizedHotelEvent
    {
        return new NormalizedHotelEvent(
            messageId: '01a00000-0000-7000-8000-000000000000',
            schemaVersion: NormalizedHotelEvent::SCHEMA_VERSION,
            supplierCode: 's1',
            supplierHotelId: 'S1-H-000042',
            updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
            name: 'Hotel',
            city: 'Moscow',
            address: null,
            latitude: '55.7',
            longitude: '37.6',
            starRating: 4,
            description: null,
            checkInTime: null,
            checkOutTime: null,
            photos: [],
        );
    }
}
