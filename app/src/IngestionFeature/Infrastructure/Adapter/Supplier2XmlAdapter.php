<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\API\Service\PullShape;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Domain\NormalizedHotel;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Response\StreamableInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S2 adapter: full XML snapshot with prices in the room types — one streamed
 * HTTP request per pull (PullShape::PerPull), parsed record by record,
 * yielded in bounded pages of PAGE_SIZE.
 *
 * Streaming shape (memory-bounded, no DOM): request with 'buffer' => false →
 * toStream() → XMLReader::fromStream() pull-parses the response stream
 * directly, one <hotel> subtree at a time via readOuterXml(). PHP 8.5 —
 * no spool, no staging.
 *
 * Failure semantics: a malformed/truncated document ends the parse with a
 * libxml error → the pull throws. Pages yielded BEFORE the malformed tail
 * were already processed by the consumer (generator laziness) — that is
 * honest partial ingestion, not silent truncation: the next run re-fetches
 * the whole dump (idempotent, cursorless).
 */
final class Supplier2XmlAdapter extends AbstractPullAdapter implements CatalogSourceInterface
{
    private const SUPPLIER = 's2';
    private const PAGE_SIZE = 1000;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    /**
     * The dump is one streamed response: the whole catalog costs one request,
     * charged to the first page; pages are client-side slices.
     */
    public function pullShape(): PullShape
    {
        return PullShape::PerPull;
    }

    public function pull(?string $cursor = null): \Generator
    {
        $response = $this->client->request('GET', '/dump/hotels.xml', ['buffer' => false]);
        $this->guardResponse($response, self::SUPPLIER, '/dump/hotels.xml');

        if (!$response instanceof StreamableInterface) {
            throw new SupplierPullFailedException(self::SUPPLIER, 'HTTP client does not support streamed responses');
        }

        // PHP 8.4+ signature: fromStream(): static — it returns an XMLReader
        // for any stream (a non-stream raises TypeError); parse failures
        // surface during read() and are caught by the libxml error check.
        $reader = \XMLReader::fromStream($response->toStream(false));

        $previous = libxml_use_internal_errors(true);

        try {
            $page = [];
            while ($reader->read()) {
                if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->name !== 'hotel') {
                    continue;
                }

                $element = $reader->readOuterXml();
                $node = simplexml_load_string($element);

                if ($node === false) {
                    continue; // readOuterXml yields well-formed subtrees; defensive only
                }

                try {
                    $page[] = $this->normalize($this->hotelToArray($node), $element);
                } catch (\Throwable $e) {
                    $this->integrationLogger->warning('invalid hotel record skipped', [
                        'supplier_id' => self::SUPPLIER,
                        'reason' => $e->getMessage(),
                    ]);
                }

                if (count($page) >= self::PAGE_SIZE) {
                    yield new PullPage($page, null);
                    $page = [];
                }
            }

            // A stream that ends with a libxml error is malformed or was
            // cut off mid-document — never report partial success silently.
            if (libxml_get_last_error() !== false) {
                throw new SupplierPullFailedException(self::SUPPLIER, 'malformed XML document');
            }

            if ($page !== []) {
                yield new PullPage($page, null);
            }
        } finally {
            $reader->close();
            libxml_use_internal_errors($previous);
            libxml_clear_errors();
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
    private function normalize(array $data, string $rawBody): NormalizedHotel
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
            updatedAt: $this->parseUpdatedAt($this->requireString($data, 'updated_at', self::SUPPLIER), self::SUPPLIER),
            rawPayload: $data,
            rawBody: $rawBody,
        );
    }
}
