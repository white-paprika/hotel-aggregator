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
use Symfony\Component\HttpClient\Response\StreamableInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S4 adapter: jsonl dump with legitimately HUGE records (5-10 MiB media).
 * The transport is deliberately CHUNKED STREAMING (no Content-Length) — the
 * opposite of S1's buffered dump — and the adapter absorbs it:
 *
 * - reads the response line-by-line from the stream (buffer => false,
 *   toStream), never via getContent();
 * - SPLITS one streamed response into byte-bounded sub-pages
 *   (SUBPAGE_BYTE_BUDGET of raw line bytes): the sim's page can carry ~64 MiB
 *   of media, and holding a whole page would mean ~2x that in memory (raw
 *   line string + decoded array per record). An intermediate sub-page's
 *   cursor is the last row's `updated_at` (the same value the sim would
 *   emit); the final sub-page uses the response's X-Next-Since (or null).
 *   The pull loop below therefore sees more, smaller pages — the
 *   transaction-per-page and cursor-overlap machinery upstream is unchanged;
 * - CLASSIFIES records it cannot normalize into the page's `rejected` list
 *   (reason + verbatim body) instead of skipping them — the pull quarantines
 *   them. Oversized lines are classified BEFORE decoding (a media line
 *   decodes 3-5x its wire size; quarantine needs only the raw bytes);
 * - enforces a per-LINE hard guard: one line above MAX_LINE_BYTES means the
 *   supplier broke its own contract at a scale the process cannot hold —
 *   that fails the pull LOUDLY (a memory tripwire, not a data decision);
 * - detects a truncated stream (connection cut mid-line): an incomplete
 *   record must never look like a successful pull. Sub-pages BEFORE the cut
 *   were already yielded and committed — honest partial ingestion, the jsonl
 *   counterpart of S2's malformed-tail rule: the pull still fails, the next
 *   run resumes after the last good cursor and re-fetches the tail. A cut
 *   exactly at a line boundary is indistinguishable from a complete page and
 *   is not detected (documented limitation — the sim cuts mid-record on
 *   purpose).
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
     * One yielded sub-page holds at most this many raw line bytes. 32 MiB
     * keeps the peak around ~2x the budget (raw line + decoded array per
     * record) while pages stay large enough to amortize transactions.
     */
    private const SUBPAGE_BYTE_BUDGET = 32 * 1024 * 1024;

    /**
     * Hard per-line guard: a single record above this is a supplier bug
     * (the S4 contract caps records at 16 MiB).
     */
    private const MAX_LINE_BYTES = 128 * 1024 * 1024;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly LoggerInterface $integrationLogger,
        private readonly int $subPageByteBudget = self::SUBPAGE_BYTE_BUDGET,
        private readonly int $maxLineBytes = self::MAX_LINE_BYTES,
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

            // ONE HTTP response may carry several byte-bounded sub-pages —
            // the cursor logic inside readSubPages keeps the keyset walk sound
            yield from $this->readSubPages($response->toStream(false), $nextSince);

            if ($nextSince === null) {
                break; // short page: done
            }

            $overlap = self::nextOverlap($nextSince);

            if ($overlap === null || $overlap === $since) {
                $this->integrationLogger->error('S4 cursor is not advancing; stopping the pull', [
                    'supplier_id' => self::SUPPLIER,
                    'since' => $since,
                ]);
                break; // non-advancing-cursor guard (sim mutate_dump): reconcile the tail via point-lookup
            }

            $since = $overlap;
        }
    }

    /**
     * Line-by-line read of one streamed response, split into byte-bounded
     * sub-pages. Intermediate sub-pages carry their last row's updated_at as
     * the cursor; the final one carries the response's X-Next-Since (the same
     * value — the header is the last row of the sim's full page) or null.
     * Rejected records ride along with the next sub-page (or a final
     * rejects-only page) — they are data, not skips.
     *
     * @param resource $stream
     *
     * @return \Generator<PullPage>
     */
    private function readSubPages($stream, ?string $responseNextSince): \Generator
    {
        $contract = SupplierContract::for(self::SUPPLIER);

        $rows = [];
        $rejected = [];
        $pageBytes = 0;
        $lastUpdatedAt = null;

        while (($line = fgets($stream)) !== false) {
            if (strlen($line) > $this->maxLineBytes) {
                throw new SupplierPullFailedException(
                    self::SUPPLIER,
                    sprintf('dump line exceeded the %d-byte contract guard; the supplier broke its own record contract', $this->maxLineBytes),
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

            $tooLarge = self::rejectIfTooLarge(self::SUPPLIER, $line, $contract);
            if ($tooLarge !== null) {
                // classify BEFORE decoding — a media line inflates 3-5x when
                // decoded and quarantine needs only the raw bytes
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
                $hotel = $this->normalize($data, $line);
            } catch (InvalidRecordException $e) {
                $id = is_string($data['supplier_hotel_id'] ?? null) ? $data['supplier_hotel_id'] : null;
                $rejected[] = new RejectedRecord(self::SUPPLIER, $id, $e->reason, $e->getMessage(), $line);
                continue;
            }

            // flush the sub-page BEFORE adding a line that would exceed the
            // budget — a single oversized (but legal) line still becomes a
            // one-record sub-page of its own
            if ($rows !== [] && $pageBytes + strlen($line) > $this->subPageByteBudget) {
                yield new PullPage($rows, $lastUpdatedAt, $rejected);
                $rows = [];
                $rejected = [];
                $pageBytes = 0;
            }

            $rows[] = $hotel;
            $pageBytes += strlen($line);
            $lastUpdatedAt = $hotel->updatedAt->format('Y-m-d\TH:i:s\Z');
        }

        if ($rows !== [] || $rejected !== []) {
            yield new PullPage($rows, $responseNextSince, $rejected);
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
