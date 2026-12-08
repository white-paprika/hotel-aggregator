<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Domain;

use App\IngestionFeature\Domain\ContractValidator;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\RejectionReason;
use App\IngestionFeature\Domain\SupplierContract;
use PHPUnit\Framework\TestCase;

final class ContractValidatorTest extends TestCase
{
    private ContractValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new ContractValidator();
    }

    public function testCompliantRecordPasses(): void
    {
        self::assertNull($this->validator->violation(SupplierContract::for('s1'), $this->hotel()));
    }

    public function testRecordSizeIsMeasuredOnTheWireBodyWhenKept(): void
    {
        $hotel = $this->hotel(rawBody: str_repeat('x', 262_145)); // 1 byte over the limit

        $violation = $this->validator->violation(SupplierContract::for('s1'), $hotel);

        self::assertNotNull($violation);
        self::assertSame(RejectionReason::RecordTooLarge, $violation->rejectionReason);
    }

    public function testRecordSizeFallsBackToTheEncodedSnapshot(): void
    {
        $hotel = $this->hotel(rawPayload: ['blob' => str_repeat('x', 262_145)]);

        $violation = $this->validator->violation(SupplierContract::for('s1'), $hotel);

        self::assertNotNull($violation);
        self::assertSame(RejectionReason::RecordTooLarge, $violation->rejectionReason);
    }

    public function testDescriptionAtTheBoundaryPasses(): void
    {
        self::assertNull($this->validator->violation(
            SupplierContract::for('s1'),
            $this->hotel(description: str_repeat('d', 10_000)),
        ));
        self::assertNotNull($this->validator->violation(
            SupplierContract::for('s1'),
            $this->hotel(description: str_repeat('d', 10_001)),
        ));
    }

    public function testPhotoCountViolation(): void
    {
        $violation = $this->validator->violation(
            SupplierContract::for('s1'),
            $this->hotel(photos: array_fill(0, 21, 'https://cdn.example/p.jpg')),
        );

        self::assertNotNull($violation);
        self::assertSame(RejectionReason::TooManyPhotos, $violation->rejectionReason);
    }

    public function testPhotoUrlLengthViolation(): void
    {
        $violation = $this->validator->violation(
            SupplierContract::for('s1'),
            $this->hotel(photos: [str_repeat('u', 2_049)]),
        );

        self::assertNotNull($violation);
        self::assertSame(RejectionReason::PhotoUrlTooLong, $violation->rejectionReason);
    }

    public function testRoomCountViolation(): void
    {
        $rooms = array_fill(0, 501, ['room_type_name' => 'Standard Twin']);

        $violation = $this->validator->violation(SupplierContract::for('s1'), $this->hotel(rooms: $rooms));

        self::assertNotNull($violation);
        self::assertSame(RejectionReason::TooManyRooms, $violation->rejectionReason);
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @param list<string> $photos
     * @param list<array<string, mixed>> $rooms
     */
    private function hotel(
        ?string $description = null,
        array $photos = [],
        array $rooms = [],
        array $rawPayload = ['name' => 'Hotel'],
        ?string $rawBody = null,
    ): NormalizedHotel {
        return new NormalizedHotel(
            supplierCode: 's1',
            supplierHotelId: 'S1-H-000001',
            name: 'Hotel',
            city: 'Moscow',
            address: null,
            latitude: '55.7',
            longitude: '37.6',
            starRating: 4,
            description: $description,
            checkInTime: null,
            checkOutTime: null,
            photos: $photos,
            amenities: [],
            rooms: $rooms,
            updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
            rawPayload: $rawPayload,
            rawBody: $rawBody ?? json_encode($rawPayload, JSON_THROW_ON_ERROR),
        );
    }
}
