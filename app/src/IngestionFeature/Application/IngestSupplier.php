<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\RawPayloadRef;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkSnapshot;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\ContractValidator;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\QuarantinedRecord;
use App\IngestionFeature\Domain\RejectionReason;
use App\IngestionFeature\Domain\RejectedRecord;
use App\IngestionFeature\Domain\Repository\BlobStoreInterface;
use App\IngestionFeature\Domain\Repository\CompressorInterface;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\IngestionFeature\Domain\Repository\QuarantineStoreInterface;
use App\IngestionFeature\Domain\Repository\SupplierPullCursorStoreInterface;
use App\IngestionFeature\Domain\SnapshotTierPolicy;
use App\IngestionFeature\Domain\SupplierContract;
use App\Shared\Domain\Port\CounterInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Pull-side use case: per PAGE of pulled hotels, in ONE transaction — upsert
 * the raw snapshots into the provenance bridge (multi-row) and append the
 * normalized events to the transactional outbox (multi-row). The relay
 * publishes the outbox to RabbitMQ (at-least-once; the consumer's inbox
 * dedupes). A failed page transaction rolls the whole page back and the
 * next pull re-fetches it from the supplier cursor — idempotent by design.
 *
 * This is the contract enforcement point: a record violating the supplier
 * contract is REJECTED WHOLE — written to quarantine before the page
 * transaction, so no link row, outbox event or canonical record ever exists
 * for it. Nothing is silently truncated (no silent truncation).
 */
final class IngestSupplier
{
    /**
     * @param UnitOfWorkInterface<void> $unitOfWork
     */
    public function __construct(
        private readonly UnitOfWorkInterface $unitOfWork,
        private readonly SupplierHotelLinkRepositoryInterface $supplierHotelLinkRepository,
        private readonly OutboxRepositoryInterface $outbox,
        private readonly SupplierPullCursorStoreInterface $cursorStore,
        private readonly QuarantineStoreInterface $quarantineStore,
        private readonly ContractValidator $contractValidator,
        private readonly CounterInterface $counter,
        private readonly LoggerInterface $integrationLogger,
        private readonly BlobStoreInterface $blobStore,
        private readonly CompressorInterface $compressor,
        private readonly SnapshotTierPolicy $tierPolicy,
    ) {
    }

    public function ingest(string $supplierCode, CatalogSourceInterface $source, ?string $cursor = null): int
    {
        $ingested = 0;
        $contract = SupplierContract::for($supplierCode);

        foreach ($source->pull($cursor) as $page) {
            // Adapter-level rejects (unparseable records) and contract
            // violations share ONE sink: every uningestible record with an
            // identity is quarantined with a reason — nothing is ever skipped.
            $this->quarantineRejected($page->rejected);

            $accepted = $this->filterPage($contract, $page->hotels);

            $events = array_map($this->toEvent(...), $accepted);
            $snapshots = array_map($this->toSnapshot(...), $accepted);

            $this->unitOfWork->transactional(function () use ($snapshots, $events): void {
                $this->supplierHotelLinkRepository->upsertRawMany($snapshots);
                $this->outbox->appendMany(NormalizedHotelEvent::class, array_map(
                    static fn (NormalizedHotelEvent $event): string => serialize($event),
                    $events,
                ));
            });

            $this->persistCursor($supplierCode, $page->nextCursor);

            $ingested += count($accepted);
        }

        return $ingested;
    }

    /**
     * Contract gate: rejects violating records WHOLE into quarantine.
     * The quarantine write happens here, BEFORE the page transaction — a
     * rejected record leaves no half-written rows behind. A quarantine
     * failure propagates: a record we cannot preserve must stop the pull
     * (loud), never vanish silently.
     *
     * @param list<NormalizedHotel> $hotels
     *
     * @return list<NormalizedHotel>
     */
    private function filterPage(SupplierContract $contract, array $hotels): array
    {
        $accepted = [];

        foreach ($hotels as $hotel) {
            $violation = $this->contractValidator->violation($contract, $hotel);

            if ($violation === null) {
                $accepted[] = $hotel;
                continue;
            }

            $this->quarantine(
                supplierCode: $hotel->supplierCode,
                supplierHotelId: $hotel->supplierHotelId,
                reason: $violation->rejectionReason,
                message: $violation->message,
                body: $hotel->rawBody,
            );
        }

        return $accepted;
    }

    /**
     * The adapter-level rejects flow through the SAME sink as contract violations.
     * The hotel id is a best effort (the record failed to parse — the id
     * itself may be unparseable); an unknown id derives a deterministic
     * placeholder from the body hash so the row stays unique, stable and
     * traceable to its minio object.
     *
     * @param list<RejectedRecord> $rejected
     */
    private function quarantineRejected(array $rejected): void
    {
        foreach ($rejected as $record) {
            $this->quarantine(
                supplierCode: $record->supplierCode,
                supplierHotelId: $record->supplierHotelId,
                reason: $record->rejectionReason,
                message: $record->message,
                body: $record->rawBody,
            );
        }
    }

    private function quarantine(
        string $supplierCode,
        ?string $supplierHotelId,
        RejectionReason $reason,
        string $message,
        string $body,
    ): void {
        $supplierHotelId ??= 'unparseable:' . substr(hash('sha256', $body), 0, 16);

        $this->quarantineStore->record(new QuarantinedRecord(
            supplierCode: $supplierCode,
            supplierHotelId: $supplierHotelId,
            rejectionReason: $reason,
            body: $body,
            sizeBytes: strlen($body),
            sha256: hash('sha256', $body),
        ));

        $this->counter->increment('ingestion.quarantined');

        $this->integrationLogger->warning('Supplier record rejected into quarantine', [
            'supplier_id' => $supplierCode,
            'supplier_hotel_id' => $supplierHotelId,
            'outcome' => 'raw_rejected',
            'reason_code' => $reason->value,
            'reason' => $message,
        ]);
    }

    /**
     * The frontier advances only AFTER the page is durably written — a crash
     * keeps the old cursor and the next run re-fetches the page (idempotent).
     * A null nextCursor (final page / S2) is never persisted: the stored
     * cursor stays at the last real frontier, so the next run fetches rows
     * updated after it.
     *
     * A persist failure ABORTS the pull: continuing would re-pull and
     * re-commit every page on the next run for zero progress while burning
     * supplier rate-limit tokens — fail fast and let the next window retry.
     *
     * @throws SupplierPullFailedException
     */
    private function persistCursor(string $supplierCode, ?string $nextCursor): void
    {
        if ($nextCursor === null) {
            return;
        }

        try {
            $this->cursorStore->set($supplierCode, $nextCursor);
        } catch (\Throwable $e) {
            $this->integrationLogger->error('Pull cursor could not be persisted; aborting the pull', [
                'supplier_id' => $supplierCode,
                'outcome' => 'cursor_not_persisted',
                'reason' => $e->getMessage(),
            ]);

            throw new SupplierPullFailedException(
                $supplierCode,
                sprintf('the pull cursor could not be persisted (%s); aborting so the next window can retry', $e->getMessage()),
            );
        }
    }

    private function toSnapshot(NormalizedHotel $hotel): SupplierHotelLinkSnapshot
    {
        $body = $hotel->rawBody;

        if (!$this->tierPolicy->isTiered(strlen($body))) {
            // small snapshot: keep the decoded payload inline in the link row
            return new SupplierHotelLinkSnapshot(
                $hotel->supplierCode,
                $hotel->supplierHotelId,
                rawPayload: $hotel->rawPayload,
            );
        }

        // big snapshot: store the blob FIRST (write-ahead — the page
        // transaction may only ever reference a blob that already exists;
        // the reverse failure is an orphan for the GC), then reference it
        return new SupplierHotelLinkSnapshot(
            $hotel->supplierCode,
            $hotel->supplierHotelId,
            rawPayload: null,
            rawPayloadRef: $this->storeTieredBlob($hotel, $body),
        );
    }

    /**
     * Create + save the blob, and return the pointer the snapshot will
     * carry. Content-addressed ({sha256-of-uncompressed}.zst) so re-pulls
     * are idempotent: the same body overwrites the same object.
     */
    private function storeTieredBlob(NormalizedHotel $hotel, string $body): RawPayloadRef
    {
        $sizeBytes = strlen($body);
        $sha256 = hash('sha256', $body);
        $objectKey = $sha256 . '.zst';

        $this->blobStore->put($objectKey, $this->compressor->compress($body));

        $this->counter->increment('ingestion.tiered');

        $this->integrationLogger->info('Raw snapshot tiered into the blob store', [
            'supplier_id' => $hotel->supplierCode,
            'supplier_hotel_id' => $hotel->supplierHotelId,
            'outcome' => 'raw_tiered',
            'object_key' => $objectKey,
            'size_bytes' => $sizeBytes,
        ]);

        return new RawPayloadRef($objectKey, $sizeBytes, $sha256, true);
    }

    /**
     * The normalization point: the contract already validated the fields,
     * so the event carries them verbatim — no truncation anywhere.
     */
    private function toEvent(NormalizedHotel $hotel): NormalizedHotelEvent
    {
        return new NormalizedHotelEvent(
            messageId: (string) Uuid::v7(),
            schemaVersion: NormalizedHotelEvent::SCHEMA_VERSION,
            supplierCode: $hotel->supplierCode,
            supplierHotelId: $hotel->supplierHotelId,
            updatedAt: $hotel->updatedAt,
            name: $hotel->name,
            city: $hotel->city,
            address: $hotel->address,
            latitude: $hotel->latitude,
            longitude: $hotel->longitude,
            starRating: $hotel->starRating,
            description: $hotel->description,
            checkInTime: $hotel->checkInTime,
            checkOutTime: $hotel->checkOutTime,
            photos: $hotel->photos,
        );
    }
}
