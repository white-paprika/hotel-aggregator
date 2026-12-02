<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Domain port for the supplier↔canonical provenance bridge. Written in two
 * stages: the pull (raw snapshot) and the canonical writer (FK + match data).
 */
interface SupplierHotelLinkRepositoryInterface
{
    public function find(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState;

    /**
     * Read for the write path: locks the link row (SELECT ... FOR UPDATE) so
     * concurrent writers of the same supplier hotel serialize on it — the
     * second worker then sees the committed canonical_hotel_id and merges via
     * LWW instead of onboarding a duplicate golden record.
     */
    public function findForUpdate(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState;

    /**
     * Stage A (pull): upsert the raw snapshot, never touching the FK/match columns.
     * Exactly one of $rawPayload / $rawPayloadRef is non-null.
     *
     * @param array<string, mixed>|null $rawPayload
     */
    public function upsertRaw(string $supplierCode, string $supplierHotelId, ?array $rawPayload, ?RawPayloadRef $rawPayloadRef = null): void;

    /**
     * Batch variant of upsertRaw — one multi-VALUES INSERT … ON CONFLICT for a
     * whole page of pulled hotels.
     *
     * @param list<SupplierHotelLinkSnapshot> $rows
     */
    public function upsertRawMany(array $rows): void;

    /**
     * Stage B (writer): attach a canonical hotel to the link (auto-onboard),
     * preserving the raw snapshot written by the pull. The INSERT proposes
     * the CURRENT tier shape ($rawPayload / $rawPayloadRef, read under the
     * row lock) so the proposed tuple satisfies the tier CHECK even though
     * the ON CONFLICT path never writes raw fields — the writer stays inert
     * to whatever the pull stored.
     *
     * @param array<string, mixed>|null $rawPayload
     */
    public function attachCanonical(
        string $supplierCode,
        string $supplierHotelId,
        int $canonicalHotelId,
        ?array $rawPayload,
        ?RawPayloadRef $rawPayloadRef = null,
    ): void;
}
