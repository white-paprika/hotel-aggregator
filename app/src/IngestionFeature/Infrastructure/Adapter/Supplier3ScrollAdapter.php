<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\Domain\NormalizedHotel;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S3 adapter: scroll API (`cursor`/`limit`, `next_cursor`) — the live source.
 */
final class Supplier3ScrollAdapter extends AbstractPullAdapter implements CatalogSourceInterface
{
    private const SUPPLIER = 's3';
    private const PAGE_LIMIT = 100;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function pull(?string $cursor = null): \Generator
    {

        while (true) {
            $query = ['limit' => self::PAGE_LIMIT];
            if ($cursor !== null) {
                $query['cursor'] = $cursor;
            }

            $response = $this->client->request('GET', '/api/hotels', ['query' => $query]);
            $this->guardResponse($response, self::SUPPLIER, '/api/hotels');

            try {
                $body = self::asObject($response->toArray(false), self::SUPPLIER, 'scroll page');
            } catch (\JsonException) {
                throw new SupplierPullFailedException(self::SUPPLIER, 'malformed scroll page (not JSON)');
            }

            if (!isset($body['hotels']) || !is_array($body['hotels'])) {
                throw new SupplierPullFailedException(self::SUPPLIER, 'malformed scroll page (missing hotels)');
            }

            $page = [];
            foreach ($body['hotels'] as $hotel) {
                if (!is_array($hotel)) {
                    continue;
                }

                try {
                    $data = self::asObject($hotel, self::SUPPLIER, 'scroll hotel record');
                    $page[] = $this->normalize($data, json_encode($data, JSON_THROW_ON_ERROR));
                } catch (\Throwable $e) {
                    $this->integrationLogger->warning('invalid hotel record skipped', [
                        'supplier_id' => self::SUPPLIER,
                        'reason' => $e->getMessage(),
                    ]);
                }
            }

            $next = $body['next_cursor'] ?? null;
            $next = is_string($next) && $next !== '' ? $next : null;

            if ($page !== []) {
                yield new PullPage($page, $next);
            }

            if ($next === null) {
                break;
            }

            if ($next === $cursor) {
                $this->integrationLogger->error('S3 cursor is not advancing; stopping the pull', [
                    'supplier_id' => self::SUPPLIER,
                    'cursor' => $cursor,
                ]);
                break;
            }

            $cursor = $next;
        }
    }

    /**
     * The scroll contract delivers decoded page objects, not raw text — the
     * canonical wire form of a record is its re-encoded JSON (deterministic
     * and complete: json_decode preserves the supplier's key order).
     *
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
