<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\EventContractValidator;
use App\CatalogFeature\Domain\Exception\TerminalReason;
use PHPUnit\Framework\TestCase;

final class EventContractValidatorTest extends TestCase
{
    public function testValidEventPassesWithoutViolation(): void
    {
        self::assertNull($this->validator()->violation($this->event()));
    }

    public function testMalformedMessageIdIsInvalidMessageId(): void
    {
        $violation = $this->validator()->violation($this->event(messageId: 'not-a-uuid'));

        self::assertNotNull($violation);
        self::assertSame(TerminalReason::InvalidMessageId, $violation->kind);
        self::assertStringContainsString('not a valid UUID', $violation->reason);
    }

    public function testUnsupportedSchemaIsUnsupportedSchema(): void
    {
        $violation = $this->validator()->violation($this->event(schemaVersion: 99));

        self::assertNotNull($violation);
        self::assertSame(TerminalReason::UnsupportedSchema, $violation->kind);
        self::assertStringContainsString('schema version', $violation->reason);
    }

    public function testOverlongSupplierHotelIdIsInvalidData(): void
    {
        $violation = $this->validator()->violation($this->event(supplierHotelId: str_repeat('x', 100)));

        self::assertNotNull($violation);
        self::assertSame(TerminalReason::InvalidData, $violation->kind);
        self::assertStringContainsString('supplier_hotel_id', $violation->reason);
    }

    public function testFirstViolationWinsInGateOrder(): void
    {
        // both the message id and the schema are broken: the earlier gate decides
        $violation = $this->validator()->violation($this->event(messageId: 'not-a-uuid', schemaVersion: 99));

        self::assertNotNull($violation);
        self::assertSame(TerminalReason::InvalidMessageId, $violation->kind);
    }

    private function validator(): EventContractValidator
    {
        return new EventContractValidator();
    }

    private function event(
        int $schemaVersion = NormalizedHotelEvent::SCHEMA_VERSION,
        string $supplierHotelId = 'S1-H-000042',
        string $messageId = '01a00000-0000-7000-8000-000000000000',
    ): NormalizedHotelEvent {
        return new NormalizedHotelEvent(
            messageId: $messageId,
            schemaVersion: $schemaVersion,
            supplierCode: 's1',
            supplierHotelId: $supplierHotelId,
            updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
            name: 'Hotel',
            city: 'Moscow',
            address: null,
            latitude: '55.7',
            longitude: '37.6',
            starRating: 5,
            description: null,
            checkInTime: null,
            checkOutTime: null,
            photos: [],
        );
    }
}
