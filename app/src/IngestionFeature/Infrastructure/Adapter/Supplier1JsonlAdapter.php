<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\Domain\Exception\InvalidRecordException;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\RejectedRecord;
use App\IngestionFeature\Domain\SupplierContract;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S1 adapter: incremental jsonl dump (`since`/`limit`, `X-Next-Since` cursor).
 * The cursor is a single-column keyset — the `−1s` overlap re-fetches the
 * shared-cutoff second (deduped downstream); a non-advancing cursor is the
 * guard against `mutate_dump`'s same-second flood.
 *
 * Rejection standard: a record the adapter cannot normalize is NOT skipped —
 * it is classified into the page's `rejected` list (reason + verbatim body)
 * and the pull quarantines it. The cursor may safely advance past it: every
 * record behind the frontier is either canonicalized or quarantined.
 * Oversized lines are classified BEFORE decoding (no decode inflation); only
 * InvalidRecordException is converted — a TypeError still fails the pull.
 */
final class Supplier1JsonlAdapter extends AbstractPullAdapter implements CatalogSourceInterface
{
    private const SUPPLIER = 's1';
    private const PAGE_LIMIT = 1000;

    /**
     * The legit page ceiling: PAGE_LIMIT records of the S1 contract max
     * (256 KiB) each. Injectable so tests can exercise the tripwire cheaply.
     */
    private const MAX_PAGE_BYTES = 1000 * 262_144;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly LoggerInterface $integrationLogger,
        private readonly int $maxPageBytes = self::MAX_PAGE_BYTES,
    ) {
    }

    public function pull(?string $cursor = null): \Generator
    {
        $since = $cursor;
        $contract = SupplierContract::for(self::SUPPLIER);

        while (true) {
            $query = ['limit' => self::PAGE_LIMIT];
            if ($since !== null) {
                $query['since'] = $since;
            }

            $response = $this->client->request('GET', '/dump/hotels.jsonl', ['query' => $query]);
            $this->guardResponse($response, self::SUPPLIER, '/dump/hotels.jsonl');

            $nextSince = $this->firstHeader($response, 'x-next-since');

            // Response-level tripwire: the body is buffered by design
            // (explode over getContent), so the only meaningful page guard is
            // the declared size — a page beyond the legit ceiling (PAGE_LIMIT
            // records of max contract size) means the supplier broke its
            // contract and must fail loudly, not be buffered.
            $contentLength = $this->firstHeader($response, 'content-length');
            if ($contentLength !== null && (int) $contentLength > $this->maxPageBytes) {
                throw new SupplierPullFailedException(
                    self::SUPPLIER,
                    sprintf(
                        'dump page declares %d bytes; the page ceiling is %d',
                        (int) $contentLength,
                        $this->maxPageBytes,
                    ),
                );
            }

            $page = [];
            $rejected = [];
            foreach (explode("\n", $response->getContent()) as $line) {
                if (trim($line) === '') {
                    continue;
                }

                $tooLarge = self::rejectIfTooLarge(self::SUPPLIER, $line, $contract);
                if ($tooLarge !== null) {
                    $rejected[] = $tooLarge;
                    continue;
                }

                try {
                    $data = self::jsonRecord($line, 'jsonl line');
                } catch (InvalidRecordException $e) {
                    $rejected[] = new RejectedRecord(self::SUPPLIER, null, $e->reason, $e->getMessage(), $line);
                    continue;
                }

                try {
                    $page[] = $this->normalize($data, $line);
                } catch (InvalidRecordException $e) {
                    $id = is_string($data['supplier_hotel_id'] ?? null) ? $data['supplier_hotel_id'] : null;
                    $rejected[] = new RejectedRecord(self::SUPPLIER, $id, $e->reason, $e->getMessage(), $line);
                }
            }

            if ($page !== [] || $rejected !== []) {
                yield new PullPage($page, $nextSince, $rejected);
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
                break; // non-advancing-cursor guard (sim mutate_dump): reconcile the tail via point-lookup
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
            description: $this->optionalString($data, 'description'),
            checkInTime: $this->optionalString($data, 'check_in_time'),
            checkOutTime: $this->optionalString($data, 'check_out_time'),
            photos: $this->listOfStrings($data, 'photos'),
            amenities: $this->listOfStrings($data, 'amenities'),
            rooms: $this->requireListOfObjects($data, 'rooms'),
            updatedAt: $this->parseUpdatedAt($this->requireString($data, 'updated_at')),
            rawPayload: $data,
            rawBody: $rawBody,
        );
    }
}
