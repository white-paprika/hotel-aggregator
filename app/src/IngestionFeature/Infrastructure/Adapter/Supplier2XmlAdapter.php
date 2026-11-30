<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\Domain\NormalizedHotel;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S2 adapter: full XML snapshot with prices in the room types. Buffers the
 * document (fine at the sim's scale); the streamed-parse upgrade is a
 * deliberate follow-up, not a Phase 2 blocker.
 */
final class Supplier2XmlAdapter extends AbstractPullAdapter implements \App\IngestionFeature\API\Service\CatalogSourceInterface
{
    private const SUPPLIER = 's2';

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function pull(?string $cursor = null): \Generator
    {
        $response = $this->client->request('GET', '/dump/hotels.xml');
        $this->guardResponse($response, self::SUPPLIER, '/dump/hotels.xml');

        $root = simplexml_load_string($response->getContent());
        if ($root === false || !isset($root->hotel)) {
            throw new SupplierPullFailedException(self::SUPPLIER, 'malformed XML document');
        }

        $page = [];
        foreach ($root->hotel as $hotelNode) {
            try {
                $page[] = $this->normalize($this->hotelToArray($hotelNode));
            } catch (\Throwable $e) {
                $this->integrationLogger->warning('invalid hotel record skipped', [
                    'supplier_id' => self::SUPPLIER,
                    'reason' => $e->getMessage(),
                ]);
            }
        }

        if ($page !== []) {
            yield new PullPage($page, null);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function hotelToArray(\SimpleXMLElement $hotel): array
    {
        $rooms = [];
        foreach ($hotel->rooms->room ?? [] as $room) {
            $rooms[] = [
                'room_type_name' => (string) $room->type,
                'capacity' => (int) $room->capacity,
                'rooms_count' => (int) $room->rooms_count,
                'price_per_night' => (string) $room->price_per_night,
                'currency' => (string) ($room->price_per_night['currency'] ?? 'RUB'),
                'cancellation_policy' => [
                    'type' => (string) ($room->cancellation_policy->type ?? 'free_until'),
                    'free_until' => (string) $room->cancellation_policy->free_until ?: null,
                    'penalty_percent' => (int) ($room->cancellation_policy->penalty_percent ?? 0),
                ],
            ];
        }

        return [
            'supplier_hotel_id' => (string) $hotel['id'],
            'name' => (string) $hotel->name,
            'city' => (string) $hotel->city,
            'address' => (string) $hotel->address,
            'coordinates' => [
                'lat' => (string) $hotel->coordinates['lat'],
                'lng' => (string) $hotel->coordinates['lng'],
            ],
            'stars' => (int) $hotel['stars'],
            'rooms' => $rooms,
            'updated_at' => (string) $hotel['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function normalize(array $data): NormalizedHotel
    {
        $coordinates = $this->requireArray($data, 'coordinates', self::SUPPLIER);

        return new NormalizedHotel(
            supplierCode: self::SUPPLIER,
            supplierHotelId: $this->requireString($data, 'supplier_hotel_id', self::SUPPLIER),
            name: $this->requireString($data, 'name', self::SUPPLIER),
            city: $this->requireString($data, 'city', self::SUPPLIER),
            address: $this->optionalString($data, 'address'),
            latitude: $this->requireString($coordinates, 'lat', self::SUPPLIER),
            longitude: $this->requireString($coordinates, 'lng', self::SUPPLIER),
            starRating: $this->requireInt($data, 'stars', self::SUPPLIER),
            description: null,
            checkInTime: null,
            checkOutTime: null,
            photos: [],
            amenities: [],
            rooms: $this->requireListOfObjects($data, 'rooms', self::SUPPLIER),
            updatedAt: $this->parseUpdatedAt($this->requireString($data, 'updated_at', self::SUPPLIER)),
            rawPayload: $data,
        );
    }

    private function parseUpdatedAt(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));

        if ($date === false) {
            throw new SupplierPullFailedException(self::SUPPLIER, 'invalid updated_at');
        }

        return $date;
    }
}
