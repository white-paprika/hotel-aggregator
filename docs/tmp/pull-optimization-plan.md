# Pull optimization plan — batching the ingestion write path

Status: **IMPLEMENTED** (Phase A + B + cursor persistence). Scope: Lever 1 of
`docs/tmp/outbox-relay-publish-ordering.md` §7 "Highload levers" — the pull-side write bottleneck.

---

## 1. Why the pull is the bottleneck (measured shape)

The pull runs **one database transaction per hotel**:

```php
// IngestSupplier::ingest — per hotel:
$this->unitOfWork->transactional(function () use ($hotel, $event): void {
    $this->supplierHotelLinkRepository->upsertRaw(...);        // 1 single-row upsert
    $this->outbox->append(NormalizedHotelEvent::class, ...);   // 1 single-row INSERT
});
```

For M hotels this costs **M transactions + 2M statements + M commits**, on top of the supplier
network pagination. At ~1M rows that is ~1M commit round-trips — the dominant DB cost of the
whole pipeline. The consumer and relay are already scaled-ready; this plan fixes the pull side
only.

## 2. Target shape

**Phase A — one transaction per page (commit amortization).**

```php
foreach ($source->pull() as $page) {                    // a page = what the adapter yields
    $events = array_map($this->toEvent(...), $page);

    $this->unitOfWork->transactional(function () use ($page, $events): void {
        foreach ($page as $i => $hotel) {
            $this->supplierHotelLinkRepository->upsertRaw(...);
            $this->outbox->append(NormalizedHotelEvent::class, serialize($events[$i]));
        }
    });
}
```

Page sizes today: S1 = 1000 rows/page, S3 = scroll pages, S2 = one page (full dump). A page-level
transaction reduces commits **~1000×** (M/1000 transactions for S1).

**Phase B — multi-row statements (statement amortization).**

Two new port methods, one statement each per page:

- `OutboxRepositoryInterface::appendMany(list<array{messageType, payload}>): void` — multi-VALUES
  `INSERT` (all `Uuid::v7()` ids generated in one statement).
- `SupplierHotelLinkRepositoryInterface::upsertRawMany(list<array{code, id, rawPayload}>): void` —
  multi-VALUES `INSERT … ON CONFLICT (supplier_code, supplier_hotel_id) DO UPDATE SET
  raw_payload = excluded.raw_payload, linked_at = excluded.linked_at`.

Statements drop from 2M to **2 × (M/1000)** per million rows.

## 3. Failure & retry semantics (why page-level is safe)

- **A page transaction that fails rolls back the WHOLE page** — no partial-page state, no
  bookkeeping. The pull command fails; the next run re-fetches from the supplier cursor, which
  advanced per *fetch* — i.e., the failed page starts over from the same cursor value.
- **Re-pulled rows are harmless twice over**:
  - `upsertRaw` is idempotent (ON CONFLICT DO UPDATE);
  - re-generated events get NEW `message_id`s, and the consumer's LWW upsert skips
    equal-`updated_at` re-writes — so a duplicate pull event costs one gate probe, nothing else.
- **Already-committed pages are not re-fetched** (the cursor advanced past them) — a failure
  near the end of a million-row pull loses only the last page of work.
- S2 (full dump, one page) has no cursor: a failure re-pulls the whole dump — its existing
  behavior, unchanged by this plan.

## 4. Tradeoffs (the honest cost column)

| Concern | Cost of batching | Verdict |
|---|---|---|
| **Transaction duration** | 1000 upserts + 1000 inserts per page tx — milliseconds of DB work, no network inside | fine; the per-hotel tx also had zero network (the expensive part was the *number* of commits) |
| **Lock hold time** | the link-row locks of a page are held for the page tx instead of per row | fine — sequential rows, no cross-page locks; SKIP LOCKED claimers on the same rows (relay?) don't touch these tables |
| **Failure blast radius** | a DB blip loses the whole page (≤1000 rows) instead of 1 row | acceptable — re-pull is automatic and idempotent (§3); the alternative (per-row) keeps M failure points anyway |
| **Memory** | one page of events buffered in memory (S1: 1000 × ~5–10KB ≈ 10MB worst) | fine — payloads are already capped (C4) |
| **Statement size** | multi-VALUES SQL of ~5MB per page | fine for Postgres; if pages ever grow, cap `appendMany` chunks at a fixed row count |
| **C4 normalization point** | unchanged — caps stay in `toEvent()` | no behavioral change |
| **Adapters** | untouched — the plan consumes pages exactly as today's adapters yield them | zero contract changes |

## 5. Explicitly rejected alternatives

- **Configurable `PULL_BATCH_SIZE` with per-N flushes**: adds partial-page bookkeeping for
  retries (which rows were flushed before the failure?) for no gain over page-level — the
  adapter's page IS the natural, cursor-aligned unit.
- **Async/concurrent page prefetch (Lever 2)**: valuable later, but it changes the request
  pattern against the suppliers' rate limits and needs its own measurement loop — kept out of
  this plan deliberately.
- **S2 streamed XML parse (Lever 2)**: a separate, self-contained task (the adapter's docblock
  already marks it a follow-up); not needed to ship Phase A+B.

## 6. Tests

- **Unit** (`IngestSupplierTest`): with a fake source yielding 2 pages of 3 hotels —
  assert `transactional()` is called once per page (not per hotel), `upsertRawMany`/`appendMany`
  receive the page's rows, and the C4 caps still apply per event.
- **Functional** (`IngestSupplierTest`): unchanged end-to-end behavior — link rows + outbox
  rows + relay + canonical write still green.
- **Failure path**: a fake repo throwing inside the page tx → assert the page rolled back and
  the pull surfaces the failure (existing command behavior).

## 7. Rollout order

1. Phase A (page-level transaction) + tests.
2. Phase B (multi-row port methods + Doctrine impls) + tests.
3. Benchmark (§8), then update `docs/tmp/outbox-relay-publish-ordering.md` §7 as implemented +
   decision-log entry with the numbers.

## 8. Benchmark targets (OPEN — to agree)

The §7 rewrite should quote measured numbers. Proposed acceptance targets:

- Backfill **1M hotels** (sim `generate-fixtures --hotels=1000000` on S1) — target total pull
  time and DB stats before/after (transactions/sec, commit count).
- Sustained consumer throughput at `--scale aggregator-worker=N` (N = 1, 3, 5) via the
  `ingestion.write.*` / `ingestion.relay.published` metrics.

## 9. Decisions (resolved with the owner)

1. **Chunk boundary**: page-level — the adapter's page IS the natural, cursor-aligned unit.
2. **Shipping**: Phase A + B together.
3. **`appendMany` row cap**: trust the page size (no statement cap) — page sizes are bounded by
   the adapter constants.
4. **Benchmark targets (agreed)**: backfill **1M hotels** on S1; sustained consumer throughput
   measured at `--scale aggregator-worker=N` for N = 1, 3, 5 via the `ingestion.write.*` /
   `ingestion.relay.published` metrics. Runbook: seed `generate-fixtures --hotels=1000000` on
   supplier1-sim, time `ingestion:pull s1`, compare before/after commit counts and drain time.

**Cursor persistence (added 2026-11-29):** the pull now persists the supplier frontier
(`pull_cursor_<supplier>` in Redis) AFTER each page transaction — the `PullPage` yield unit
carries `nextCursor`, `IngestSupplier` writes it post-commit, and the next run passes it back as
`pull(?string $cursor)`. This closes the slow-cadence pagination gap: without it, a throttled
paged pull re-fetches page 1 forever. Semantics: null cursor never persisted; Redis failure →
idempotent re-walk; verified live with 2500 S1 fixtures (run 1: 2502, run 2: 501-row tail).
