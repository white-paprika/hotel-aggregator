<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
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
final class Supplier1JsonlAdapter extends AbstractPullAdapter implements CatalogSourceInterface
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

            $nextSince = $this->firstHeader($response, 'x-next-since');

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
                    $page[] = $this->normalize($data, $line);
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

            $overlap = self::nextOverlap($nextSince);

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
     * The keyset overlap: X-Next-Since points past the last row of the page,
     * so the pull resumes from one second earlier and rows sharing the cutoff
     * second are re-seen (deduped downstream). Null means the header was
     * unparseable — the caller stops the pull.
     */
    private static function nextOverlap(string $nextSince): ?string
    {
        $next = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $nextSince, new \DateTimeZone('UTC'));

        if ($next === false) {
            return null;
        }

        return $next->modify('-1 second')->format('Y-m-d\TH:i:s\Z');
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
            description: $this->optionalString($data, 'description'),
            checkInTime: $this->optionalString($data, 'check_in_time'),
            checkOutTime: $this->optionalString($data, 'check_out_time'),
            photos: $this->listOfStrings($data, 'photos'),
            amenities: $this->listOfStrings($data, 'amenities'),
            rooms: $this->requireListOfObjects($data, 'rooms', self::SUPPLIER),
            updatedAt: $this->parseUpdatedAt($this->requireString($data, 'updated_at', self::SUPPLIER), self::SUPPLIER),
            rawPayload: $data,
            rawBody: $rawBody,
        );
    }
}
