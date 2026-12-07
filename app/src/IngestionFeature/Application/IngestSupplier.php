<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\RawPayloadRef;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkSnapshot;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\ContractValidator;
use App\IngestionFeature\Domain\ContractViolation;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\QuarantinedRecord;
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
 * Stage A use case: per PAGE of pulled hotels, in ONE transaction — upsert
 * the raw snapshots into the provenance bridge (multi-row) and append the
 * normalized events to the transactional outbox (multi-row). The relay
 * publishes the outbox to RabbitMQ (at-least-once; the consumer's inbox
 * dedupes). A failed page transaction rolls the whole page back and the
 * next pull re-fetches it from the supplier cursor — idempotent by design.
 *
 * This is the contract enforcement point (C4): a record violating the
 * supplier contract is REJECTED WHOLE — written to quarantine before the
 * page transaction, so no link row, outbox event or canonical record ever
 * exists for it. Nothing is silently truncated (policy: no silent
 * truncation).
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
     * Contract gate (C4): rejects violating records WHOLE into quarantine.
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

            $this->quarantine($hotel, $violation);
        }

        return $accepted;
    }

    private function quarantine(NormalizedHotel $hotel, ContractViolation $violation): void
    {
        $body = $this->wireBody($hotel);

        $this->quarantineStore->record(new QuarantinedRecord(
            supplierCode: $hotel->supplierCode,
            supplierHotelId: $hotel->supplierHotelId,
            reasonCode: $violation->reasonCode,
            body: $body,
            sizeBytes: strlen($body),
            sha256: hash('sha256', $body),
        ));

        $this->counter->increment('ingestion.quarantined');

        $this->integrationLogger->warning('Supplier record rejected into quarantine (contract violation)', [
            'supplier_id' => $hotel->supplierCode,
            'supplier_hotel_id' => $hotel->supplierHotelId,
            'outcome' => 'raw_rejected',
            'reason_code' => $violation->reasonCode,
            'reason' => $violation->message,
        ]);
    }

    /**
     * The record's body as the supplier sent it: the verbatim wire bytes when
     * the adapter kept them (S1/S2/S4), otherwise the re-encoded snapshot.
     * Every size decision (contract check, tier threshold, quarantine body)
     * measures THIS, never a reconstruction.
     */
    private function wireBody(NormalizedHotel $hotel): string
    {
        return $hotel->rawBody ?? json_encode($hotel->rawPayload, JSON_THROW_ON_ERROR);
    }

    /**
     * The frontier advances only AFTER the page is durably written — a crash
     * or a Redis failure keeps the old cursor and the next run re-fetches the
     * page (idempotent). A null nextCursor (final page / S2) is never
     * persisted: the stored cursor stays at the last real frontier, so the
     * next run fetches rows updated after it.
     */
    private function persistCursor(string $supplierCode, ?string $nextCursor): void
    {
        if ($nextCursor === null) {
            return;
        }

        try {
            $this->cursorStore->set($supplierCode, $nextCursor);
        } catch (\Throwable $e) {
            $this->integrationLogger->warning('Pull cursor could not be persisted; next run re-fetches the page', [
                'supplier_id' => $supplierCode,
                'outcome' => 'cursor_not_persisted',
                'reason' => $e->getMessage(),
            ]);
        }
    }

    private function toSnapshot(NormalizedHotel $hotel): SupplierHotelLinkSnapshot
    {
        $body = $this->wireBody($hotel);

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
     * The C4 normalization point: the contract already validated the fields,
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
