<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Domain\NormalizedHotel;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Response\StreamableInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S4 adapter: jsonl dump with legitimately HUGE records (5-10 MiB media).
 * The transport is deliberately CHUNKED STREAMING (no Content-Length) — the
 * opposite of S1's buffered dump — and the adapter absorbs it:
 *
 * - reads the response line-by-line from the stream (buffer => false,
 *   toStream), never via getContent(): a whole page is up to ~64 MiB of media
 *   and buffering it would double the peak memory;
 * - enforces a byte-budget guard: a page that exceeds it is a supplier bug
 *   (or a misbehaving sim) and fails the pull LOUDLY instead of OOM-ing;
 * - detects a truncated stream (connection cut mid-line): an incomplete
 *   record must never look like a successful pull — the jsonl counterpart of
 *   S2's libxml-error rule. A cut exactly at a line boundary is
 *   indistinguishable from a complete page and is not detected (documented
 *   limitation — the sim cuts mid-record on purpose).
 *
 * Pagination mirrors S1: `since`/`limit` keyset with the X-Next-Since header
 * and the -1s overlap (rows sharing the cutoff second are re-seen; the
 * downstream LWW/upsert makes that idempotent).
 */
final class Supplier4JsonlAdapter extends AbstractPullAdapter implements CatalogSourceInterface
{
    private const SUPPLIER = 's4';

    private const PAGE_LIMIT = 1000;

    /**
     * Safety ceiling per fetched page. The sim byte-caps its pages at ~64 MiB
     * of media, so a well-behaved page stays far below this; exceeding it
     * means the supplier broke its own contract.
     */
    private const MAX_PAGE_BYTES = 128 * 1024 * 1024;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly LoggerInterface $integrationLogger,
        private readonly int $maxPageBytes = self::MAX_PAGE_BYTES,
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

            $response = $this->client->request('GET', '/dump/hotels.jsonl', ['query' => $query, 'buffer' => false]);
            $this->guardResponse($response, self::SUPPLIER, '/dump/hotels.jsonl');

            if (!$response instanceof StreamableInterface) {
                throw new SupplierPullFailedException(self::SUPPLIER, 'HTTP client does not support streamed responses');
            }

            $nextSince = $this->firstHeader($response, 'x-next-since');

            $page = $this->readPage($response->toStream(false));

            if ($page !== []) {
                yield new PullPage($page, $nextSince);
            }

            if ($nextSince === null) {
                break; // short page: done
            }

            $overlap = self::nextOverlap($nextSince);

            if ($overlap === null || $overlap === $since) {
                $this->integrationLogger->error('S4 cursor is not advancing; stopping the pull', [
                    'supplier_id' => self::SUPPLIER,
                    'since' => $since,
                ]);
                break; // mutate_dump guard (§3.4): reconcile the tail via point-lookup
            }

            $since = $overlap;
        }
    }

    /**
     * Line-by-line read of one streamed page. Enforces the byte budget and
     * fails loudly on a truncated stream.
     *
     * @param resource $stream
     *
     * @return list<NormalizedHotel>
     */
    private function readPage($stream): array
    {
        $page = [];
        $pageBytes = 0;

        while (($line = fgets($stream)) !== false) {
            $pageBytes += strlen($line);

            if ($pageBytes > $this->maxPageBytes) {
                throw new SupplierPullFailedException(
                    self::SUPPLIER,
                    sprintf('dump page exceeded the %d-byte budget; the supplier broke its own page contract', $this->maxPageBytes),
                );
            }

            if (str_ends_with($line, "\n")) {
                $line = substr($line, 0, -1);
            } else {
                // fgets stops at the buffer end, not the line end — only an
                // EOF without a newline means the stream was cut mid-record
                if (feof($stream)) {
                    throw new SupplierPullFailedException(
                        self::SUPPLIER,
                        'truncated dump stream: the connection was cut mid-record; the page is incomplete and must not be accepted',
                    );
                }
            }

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

        return $page;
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
