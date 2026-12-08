<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Domain port for the supplier↔canonical provenance bridge. Column-group
 * ownership: the pull is the ONLY inserter (raw snapshot + row itself, via
 * upsertRaw/upsertRawMany); the canonical writer only links an existing row
 * to a golden record (linkToCanonical). An event for a supplier hotel whose
 * link row is missing is terminal (MissingSupplierLink) — the writer never
 * fabricates raw snapshots.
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
     * Stage B (writer): attach a canonical hotel to the link row created by
     * the pull (auto-onboard). UPDATE-only — the raw snapshot columns are
     * never proposed by the writer, so the tier CHECK holds by construction.
     * The caller must hold the row lock (findForUpdate) so a concurrent
     * onboarding serializes instead of duplicating the golden record.
     */
    public function linkToCanonical(
        string $supplierCode,
        string $supplierHotelId,
        int $canonicalHotelId,
    ): void;
}
