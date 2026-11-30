<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Domain\NormalizedHotel;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S1 adapter: incremental jsonl dump (`since`/`limit`, `X-Next-Since` cursor).
 * The cursor is a single-column keyset — the `−1s` overlap re-fetches the
 * shared-cutoff second (deduped downstream); a non-advancing cursor is the
 * guard against `mutate_dump`'s same-second flood.
 */
final class Supplier1JsonlAdapter extends AbstractPullAdapter implements \App\IngestionFeature\API\Service\CatalogSourceInterface
{
    private const SUPPLIER = 's1';
    private const PAGE_LIMIT = 1000;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function pull(?string $cursor = null): \Generator
    {
        $since = $cursor;

        while (true) {
            $query = ['limit' => self::PAGE_LIMIT];
            if ($since !== null) {
                $query['since'] = $since;
            }

            $response = $this->client->request('GET', '/dump/hotels.jsonl', ['query' => $query]);
            $this->guardResponse($response, self::SUPPLIER, '/dump/hotels.jsonl');

            $nextSince = $response->getHeaders()['x-next-since'][0] ?? null;

            $page = [];
            foreach (explode("\n", $response->getContent()) as $line) {
                if (trim($line) === '') {
                    continue;
                }

                try {
                    $data = self::asObject(json_decode($line, true), self::SUPPLIER, 'jsonl line');
                } catch (SupplierPullFailedException $e) {
                    $this->integrationLogger->warning('malformed jsonl line skipped', [
                        'supplier_id' => self::SUPPLIER,
                        'reason' => $e->getMessage(),
                    ]);
                    continue;
                }

                try {
                    $page[] = $this->normalize($data);
                } catch (\Throwable $e) {
                    $this->integrationLogger->warning('invalid hotel record skipped', [
                        'supplier_id' => self::SUPPLIER,
                        'reason' => $e->getMessage(),
                    ]);
                }
            }

            if ($page !== []) {
                yield new PullPage($page, $nextSince);
            }

            if ($nextSince === null) {
                break; // short page: done
            }

            $next = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', (string) $nextSince, new \DateTimeZone('UTC'));
            $overlap = ($next === false ? null : $next->modify('-1 second')->format('Y-m-d\TH:i:s\Z'));

            if ($overlap === null || $overlap === $since) {
                $this->integrationLogger->error('S1 cursor is not advancing; stopping the pull', [
                    'supplier_id' => self::SUPPLIER,
                    'since' => $since,
                ]);
                break; // mutate_dump guard (§3.4): reconcile the tail via point-lookup
            }

            $since = $overlap;
        }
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
            description: $this->optionalString($data, 'description'),
            checkInTime: $this->optionalString($data, 'check_in_time'),
            checkOutTime: $this->optionalString($data, 'check_out_time'),
            photos: $this->listOfStrings($data, 'photos'),
            amenities: $this->listOfStrings($data, 'amenities'),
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
