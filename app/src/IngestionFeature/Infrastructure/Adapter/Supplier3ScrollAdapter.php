<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\Domain\Exception\InvalidRecordException;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\RejectedRecord;
use App\IngestionFeature\Infrastructure\Adapter\Support\JsonArraySlicer;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S3 adapter: scroll API (`cursor`/`limit`, `next_cursor`) — the live source.
 *
 * Buffered by design (contractually small pages, PAGE_LIMIT rows): the raw
 * page body is read as text, the `hotels` array is SLICED into per-record
 * source texts (JsonArraySlicer — json_decode cannot give the original bytes
 * back), and each record is decoded FROM its slice: rawBody is the verbatim
 * wire text, rawPayload derives from it — never the other way around.
 *
 * Rejection standard: a record the adapter cannot normalize is classified
 * into the page's `rejected` list (reason + verbatim slice) — never skipped.
 * The cursor may safely advance past it: every record behind the frontier is
 * either canonicalized or quarantined. Page-level corruption (the scroll
 * body is not JSON, hotels missing, slices mismatched) has no record
 * identity and still fails the pull loudly.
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

            $content = $response->getContent();

            try {
                $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new SupplierPullFailedException(self::SUPPLIER, 'malformed scroll page (not JSON)');
            }

            $body = self::asObject($decoded, self::SUPPLIER, 'scroll page');

            if (!isset($body['hotels']) || !is_array($body['hotels'])) {
                throw new SupplierPullFailedException(self::SUPPLIER, 'malformed scroll page (missing hotels)');
            }

            $slices = JsonArraySlicer::elements($content, 'hotels');
            if (count($slices) !== count($body['hotels'])) {
                throw new SupplierPullFailedException(self::SUPPLIER, 'malformed scroll page (hotels array could not be sliced)');
            }

            $page = [];
            $rejected = [];
            $hotels = array_values($body['hotels']);
            foreach ($hotels as $i => $hotel) {
                $slice = $slices[$i];

                try {
                    $data = self::asRecordObject($hotel, 'scroll hotel record');
                    $page[] = $this->normalize($data, $slice);
                } catch (InvalidRecordException $e) {
                    $id = null;
                    if (is_array($hotel) && isset($hotel['supplier_hotel_id']) && is_string($hotel['supplier_hotel_id'])) {
                        $id = $hotel['supplier_hotel_id'];
                    }
                    $rejected[] = new RejectedRecord(self::SUPPLIER, $id, $e->reason, $e->getMessage(), $slice);
                }
            }

            $next = $body['next_cursor'] ?? null;
            $next = is_string($next) && $next !== '' ? $next : null;

            if ($page !== [] || $rejected !== []) {
                yield new PullPage($page, $next, $rejected);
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
     * The record's wire text is the slice JsonArraySlicer cut from the page
     * body — rawPayload is decoded FROM it.
     *
     * @param array<string, mixed> $data
     */
    private function normalize(array $data, string $rawBody): NormalizedHotel
    {
        $coordinates = $this->requireArray($data, 'coordinates');

        return new NormalizedHotel(
            supplierCode: self::SUPPLIER,
            supplierHotelId: $this->requireString($data, 'supplier_hotel_id'),
            name: $this->requireString($data, 'name'),
            city: $this->requireString($data, 'city'),
            address: $this->optionalString($data, 'address'),
            latitude: $this->requireString($coordinates, 'lat'),
            longitude: $this->requireString($coordinates, 'lng'),
            starRating: $this->requireInt($data, 'stars'),
            description: null,
            checkInTime: null,
            checkOutTime: null,
            photos: [],
            amenities: [],
            rooms: $this->requireListOfObjects($data, 'rooms'),
            updatedAt: $this->parseUpdatedAt($this->requireString($data, 'updated_at')),
            rawPayload: $data,
            rawBody: $rawBody,
        );
    }

}
