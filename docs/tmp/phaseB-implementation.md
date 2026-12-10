# Phase B — Implementation Notes (Supplier 4, tiered blobs, transport divergence)

> The authoritative "dive-in" record of everything built from Phase B onward:
> what, why, and every problem hit along the way. Cross-references the
> decision log (`docs/decision-log.md`) and the plan
> (`docs/tmp/raw-payload-policy-and-tiering-plan.md`), which carry the formal
> decisions; this file is the narrative + troubleshooting record for a reader
> who must understand today's code.
>
> Commits: `ef866c3` (recheck + divergence decision, docs),
> `233985c` (Phase B implementation), plus the sub-paging follow-up.

---

## 1. Scope

Phase B = **Supplier 4 (legitimately huge records) + tiered blob storage**,
per `docs/tmp/raw-payload-policy-and-tiering-plan.md` B1–B7, plus two deliberate
decisions that shaped it:

1. **Transport divergence** (decision 2026-12-02): S1's dump became *buffered*
   (`Content-Length`), S4's stayed *chunked-streamed* — the aggregator must
   absorb two transport modes for the same jsonl protocol.
2. **Sub-paging** (follow-up): the S4 adapter splits one streamed response
   into byte-bounded sub-pages instead of materializing the whole page.

**Explicitly NOT built** (documented follow-ups): S4 booking/offers endpoints;
the quarantine-reconciliation job.

---

## 2. The supplier side

### 2.1 `supplier4-sim` (new)

Copied from the S1 skeleton, stripped of booking machinery (Kernel routes,
`BookingRepository`, `OfferStore`, `IdempotencyStore`, `Penalty`, `Money`,
`Dates`), namespaced `Supplier4Sim`, DB `supplier4`, port **8085**.

Key design points:

- **`media` field**: every 10th hotel (`index % 10 === 0`, index-based so the
  ratio is exact at any seed size) carries a deterministic pseudo-random
  5–10 MiB text payload — a repeated seed block derived from the hotel id
  (`Determinism::media`), unique per hotel so content-addressed blobs never
  collide across hotels. Normal hotels **omit the key entirely** — a
  `"media":null` on every record would have broken the tiering signal.
- **Byte-bounded pages, server-side** (`HotelRepository::page` + `DumpHotelsJsonl`):
  a page stops at `limit` rows OR ~64 MiB of accumulated media. Two reasons:
  (a) a 1000-row page of rich records would be ~10 GiB in memory; (b)
  **`X-Next-Since` must precede the body**, so the sim cannot stream
  DB → network in one pass — it must know "is this page full, and what is the
  last row's timestamp" before writing the header. The fetch itself uses a
  **server-side cursor** (`PDO::ATTR_CURSOR => CURSOR_SCROLL` inside an
  explicit transaction) so libpq never materializes the whole result.
- **Truncation failure injection** (`truncate_dump_after_lines=N`): the
  streamer echoes N−1 complete lines, then cuts the Nth line in half
  mid-JSON and stops — a genuine truncated chunked response (HTTP 200, no
  error). A cut exactly at a line boundary would be indistinguishable from a
  complete page; the sim deliberately cuts mid-record.
- `FixtureGenerator` batches by **bytes** (~32 MiB), not rows — a 2000-row
  batch of rich records would be ~20 GiB in one INSERT.
- `memory_limit=512M` via a php.ini in the Dockerfile (the sim legitimately
  materializes a 64 MiB page and its E2E tests buffer one — 128M OOMs). The
  APP image uses **256M**: measured pull peak ≈ 206 MiB (sub-paged), 128M
  OOMs, 256M ≈ 25% headroom.

### 2.2 `supplier1-sim` change (the divergence)

`DumpHotelsJsonl` now builds the whole page body server-side and returns a
plain `Response` with **`Content-Length`** instead of `Response::stream`.
The `X-Next-Since` logic is unchanged. The S1 adapter (which buffers via
`getContent()`) is now *deliberately correct*: the contract caps records
small AND the sim buffers, so the page is bounded and its size known up
front. S4 is the opposite on both axes — that contrast is the exercise.

---

## 3. The app side, layer by layer

### 3.1 Domain (no framework deps)

| Piece | What it is |
|---|---|
| `RawPayloadRef` (`CatalogFeature\Domain\Repository`) | The blob pointer VO: `object_key, size_bytes, sha256, compressed`; `fromArray/toArray` for the jsonb column. `sha256` hashes the UNCOMPRESSED content; the key (`{sha256}.zst`) encodes the compression. |
| `SupplierHotelLinkSnapshot` | Now carries `?array rawPayload` + `?RawPayloadRef rawPayloadRef` — exactly one non-null. |
| `SupplierHotelLinkState` | Read projection: `rawPayload` became `?array`, gained `rawPayloadRef`. |
| `SupplierContract` | `for('s4')` → 16 MiB `maxRecordBytes`; others stay 256 KiB. |
| `SnapshotTierPolicy` | The **storage** policy (inline ≤ 256 KiB), deliberately separate from the contract (legality). Any record surviving the contract gate and exceeding the threshold is tiered, whichever supplier sent it — today only S4's contract leaves room between the two. |
| `BlobStoreInterface` + `BlobObject` | Object-store port: `put/get/list/delete`. Dumb byte transport — compression/hashing are the caller's concern. |
| `CompressorInterface` | `compress/decompress` port (zstd today). |
| `BlobNotFoundException` | "referenced blob missing" — distinct from a store outage. |

### 3.2 Infrastructure

- `Shared\Infrastructure\Storage\MinioClientFactory`: **one** `SimpleS3Client`
  configuration (endpoint/creds/path-style) + a per-bucket `ensureBucket` —
  A2's "one HTTP client class, both buckets" finally realized. Both stores
  take the factory + a bucket name.
- `MinioBlobStore`: `put/get/list/delete` on `supplier-blobs`; `get` maps
  `NoSuchKeyException` → `BlobNotFoundException`; `list` walks pagination via
  `ContinuationToken`.
- `ZstdCompressor`: ext-zstd (added to the image), level 3 — the media
  fixtures are near-incompressible, so higher levels cost CPU for nothing
  (repetitive content still collapses ~100×; asserted in tests).
- `MinioQuarantineStore` refactored onto the shared factory (constructor
  changed → the prod container cache needed clearing, see §5).

### 3.3 Write path — `IngestSupplier::toSnapshot`

The tier branch, verbatim in spirit:

```php
$body = $hotel->rawBody ?? $this->encodePayload($hotel->rawPayload);
if (!$this->tierPolicy->isTiered(strlen($body))) {
    return new SupplierHotelLinkSnapshot($code, $id, $hotel->rawPayload);
}
$sha256 = hash('sha256', $body);
$this->blobStore->put($sha256 . '.zst', $this->compressor->compress($body)); // WRITE-AHEAD
return new SupplierHotelLinkSnapshot($code, $id, null, new RawPayloadRef(...));
```

- **Write-ahead**: the PUT happens *before* `unitOfWork->transactional(...)` —
  the same pre-transaction spot quarantine already uses. A crash leaves an
  **orphan blob** (GC's problem), never a row referencing a missing blob.
- Content-addressed ⇒ idempotent (re-pulls overwrite the same key).
- Wire bytes (`rawBody`) preferred for measurement — same preference as the
  C4 gate.

### 3.4 Schema (migration `Version20261202120001`)

`raw_payload` → nullable; new `raw_payload_ref jsonb`; and the invariant
enforced in-DB:

```sql
CHECK ((raw_payload IS NULL) <> (raw_payload_ref IS NULL))
```

### 3.5 Read path & GC

- `RawSnapshotReader` (slow path only): inline rows re-encode the jsonb;
  tiered rows `get` + decompress + **verify sha256 against the pointer**
  (integrity mismatch throws). CLI: `ingestion:raw-snapshot <supplier> <id> [--info]`.
- `BlobGarbageCollector` + `ingestion:blob-gc [--grace-days=7] [--dry-run]`:
  lists the bucket, keeps referenced keys (one `SELECT DISTINCT` over the ref
  column) and objects within the grace period, deletes the rest.

### 3.6 S4 adapter — `Supplier4JsonlAdapter`

Streaming jsonl: `buffer => false` → `toStream(false)` → `fgets` per line.
Three guards, one splitting rule:

1. **Per-line contract guard** (128 MiB): a single record above it is a
   supplier contract break → loud failure.
2. **Truncation detection**: EOF without a trailing newline ⇒ the stream was
   cut mid-record → `SupplierPullFailedException`.
3. **Sub-paging** (`SUBPAGE_BYTE_BUDGET` = 32 MiB of raw line bytes): the
   stream is split into sub-pages; an intermediate sub-page's cursor is its
   last row's `updated_at` (the value the sim itself would emit), the final
   sub-page uses the response's `X-Next-Since` (the same value — the header is
   the sim page's last row) or `null`. **One HTTP response, several pages.**

Semantics worth knowing: a truncated response *after* some sub-pages leaves
those committed (their cursors persisted); the pull fails loudly; the next
run resumes after the last good cursor. That is the S2 "honest partial
ingestion, never silent truncation" rule applied to jsonl — documented in the
class docblock and pinned by a test.

---

## 4. The bug the CHECK caught (worth reading twice)

The writer's `attachCanonical` was designed "inert" — its `ON CONFLICT SET`
never touches raw columns. But its INSERT didn't list `raw_payload_ref` at
all, so for a tiered hotel the **proposed tuple** was
`(raw_payload = NULL, raw_payload_ref = NULL)` — a shape the CHECK forbids.
PostgreSQL rejected the statement (`SQLSTATE 23514`) even though the merged
row would have kept the pull's ref and been valid. Lesson: **the proposed
tuple must satisfy table constraints, not just the final row.**

Fix: the writer already reads the link row under a row lock (`prepare()`);
`SupplierHotelLinkState` now carries `rawPayloadRef`, and `attachCanonical`
gains a `?RawPayloadRef` parameter — the INSERT *mirrors the current tier
shape* (a valid carrier) while the ON CONFLICT SET stays inert. The invariant
caught the mismatch on the first tiered onboarding test, before any invalid
shape could persist.

---

## 5. Problems encountered (chronological troubleshooting log)

| # | Symptom | Cause | Fix |
|---|---|---|---|
| 1 | S4 sim booted with `Supplier1Sim\Support\Env not found` | the namespace `sed` covered `src/`+`tests/` but not `bin/` | sed the bin scripts too |
| 2 | Sim E2E: `Allowed memory size of 134217728 bytes` in the byte-cap test | `Response::body()` buffers the whole ~64 MiB page under PHP's 128M CLI default | `memory_limit=512M` in the sim's `phpunit.xml.dist` + Dockerfile ini |
| 3 | Sim E2E: several tests 429'd | the frozen clock is shared per test but the 1-rps dump bucket persisted across dump calls in one test | advance the harness clock between dumps in multi-request tests |
| 4 | Sim E2E: "expected 3 rich, got 30" | the dump emitted `"media":null` for normal hotels (`hydrate` included the key unconditionally) | omit the key when null — presence, not null-ness, is the tiering signal |
| 5 | Sim E2E: truncation counter expected 3, got 1 | miscounted: one truncated *dump*, not one per line | assert 1 |
| 6 | Sim E2E: `Class "…E2E\DateTimeImmutable" not found` | missing import in the test | added |
| 7 | Byte-cap walk lost rows | the test walked `since = X-Next-Since` verbatim; rows sharing the cutoff second are skipped | replicate the adapter's −1s overlap in the test walk |
| 8 | phpstan: `RawPayloadRef::fromArray expects array<string,mixed>` | `json_decode` yields `array<mixed,mixed>` | relax the `@param` (the VO validates fields itself) |
| 9 | phpstan: `AsyncAws ResultStream::getContent/getBody` undefined | `SimpleS3Client::download` returns a `ResultStream`; the wrapper method names differ from the docs I assumed | `->getContentAsString()` directly |
| 10 | phpstan: `cast.int` on `getOption('grace-days')` | disallowed-calls rule; mixed → int | validate the option (int or digit string) before casting |
| 11 | phpstan: `SupplierHotelLink::$rawPayloadRef is never read` | entity had no getter | added getter/setter pair |
| 12 | phpstan: missing `SupplierHotelLinkState` import in `CanonicalHotelWriter` | name collision: the Application namespace has a different `SupplierHotelLinkState` than the Domain one | imported the Domain one explicitly |
| 13 | Functional: `CheckConstraintViolationException does not exist` | DBAL 4 has no dedicated class for SQLSTATE 23514 | expect `DriverException` |
| 14 | **Functional: the CHECK rejected `attachCanonical` on the first tiered onboarding** | the proposed INSERT tuple had both raw columns null (see §4) | pass the link's `rawPayloadRef` through; INSERT carries the current tier shape |
| 15 | Prod pull: `MinioQuarantineStore::__construct(): string given` | the compiled prod container cache predated the constructor change | `rm -rf var/cache/prod` + `cache:warmup` + restart |
| 16 | Pull: `A pull for s4 is already running` forever | a killed `exec` (container restart mid-pull) left the 1h-TTL Symfony lock in Redis | deleted the key; noted the TTL-vs-cadence mismatch as a future scheduler concern |
| 17 | Live pull: OOM at 128M inside `fgets` | a 64 MiB media page costs ~2× (raw line + decoded array) + JSON overhead | `memory_limit=512M` in the app image — bounded pages legitimately need the headroom; after sub-paging, re-measured: peak ≈ 206 MiB, so the app limit was tightened to **256M** (128M still OOMs; 256M ≈ 25% headroom) |
| 18 | Unit test flake: "PUT must precede the transaction" via `microtime` | sub-microsecond timing races | replaced with a deterministic shared event log (`['blob-put', 'tx-begin']`) |
| 19 | Live pull stopped after one response, "Ingested 30", no cursor | the sim E2E suite had re-seeded the live `supplier4` DB down to 30 hotels → a genuinely short page; behavior was correct | re-seeded 200; the run then ingested 202 in 8.4s across all responses |
| 20 | Sub-paging tests hit "No more response left" | a full response (header present) correctly makes the walk continue — tests supplied only one MockResponse | append the terminating short page to each test's response list |
| 21 | First sub-paging truncation test expected a yielded page that was never flushed | a partial sub-page is only flushed when the *next* line arrives — truncation drops it un-yielded (correct: next run re-fetches) | test now uses two complete lines before the cut, asserting the flushed prefix |

---

## 6. Decisions (summary — full rationale in `docs/decision-log.md`)

1. **S1 buffered / S4 streamed** — the sims stay "different and not ideal";
   the ingestion absorbs it ("buffer where bounded and known, stream
   otherwise").
2. **`PullShape` enum** (from the earlier refactor) answers *requests per
   page*; transport encoding stayed adapter-internal — no new port capability.
3. **Tier threshold = storage policy** (`SnapshotTierPolicy`), contract =
   legality (`SupplierContract`) — the tier branch is supplier-agnostic and
   confined to S4 only by arithmetic (S1–S3 reject above 256 KiB).
4. **Write-ahead + content-addressed + GC** = crash safety (orphans over
   dangling refs); **inert hot path** = performance/availability.
5. **zstd** (ext added) over gzip; level 3.
6. **Memory limits**: app **256M**, S4 sim **512M** — measured pull peak
   ≈ 206 MiB (bounded by the sub-page budget, not the catalog size); the
   limits are tripwires, the byte guards are the budgets.
7. **Sub-paging** (32 MiB raw-byte budget) — memory bound independent of the
   sim's page size; honest partial ingestion on truncation.

---

## 7. Follow-ups (deliberately not implemented)

1. **S4 booking/offers/cancellation endpoints** — decide later whether S4
   mirrors S1's synchronous model or adds a fourth async variant (Phase 5
   work).
2. **Quarantine reconciliation job** — needs `markResolved`/read surface on
   `QuarantineStoreInterface` (A2 promised it; Phase A shipped only `record()`).
3. **Pull-lock TTL vs cadence** — the 1h `PULL_LOCK_TTL_SECONDS` vs ~1s–1min
   cadences: a killed pull delays the next window by up to an hour; revisit
   with the scheduler story.

---

## 8. How to verify / demo

```bash
# seed + pull (one run ingests the whole catalog via sub-pages)
docker compose exec supplier4-sim php bin/generate-fixtures supplier4 --hotels=200
docker compose exec aggregator-worker php bin/console ingestion:pull s4

# the split: 20 tiered / 180 inline
docker compose exec app-db psql -U app -d app -c \
  "SELECT COUNT(*) FILTER (WHERE raw_payload_ref IS NOT NULL) tiered, COUNT(*) FILTER (WHERE raw_payload IS NOT NULL) inline FROM supplier_hotel_links WHERE supplier_code='s4';"

# read a tiered snapshot back (fetch + decompress + sha256 verify)
docker compose exec aggregator-worker php bin/console ingestion:raw-snapshot s4 S4-H-000010 --info
docker compose exec aggregator-worker php bin/console ingestion:raw-snapshot s4 S4-H-000010 | wc -c   # == size_bytes + 1 (the newline)

# truncation fails loudly
curl -s -X POST localhost:8085/admin/simulate -H 'Content-Type: application/json' -d '{"truncate_dump_after_lines":2}'
docker compose exec aggregator-worker php bin/console ingestion:pull s4   # → "truncated dump stream ..."
curl -s -X POST localhost:8085/admin/simulate -H 'Content-Type: application/json' -d '{"truncate_dump_after_lines":0}'

# GC
docker compose exec aggregator-worker php bin/console ingestion:blob-gc --dry-run
```

Tests: app phpstan + unit (120) + functional (25); supplier4-sim (21);
supplier1-sim (42) — all green at the time of writing.

---

## 9. File map (dive-in index)

**App — new**
- `src/IngestionFeature/API/Service/PullShape.php` (refactor, prior commit)
- `src/CatalogFeature/Domain/Repository/RawPayloadRef.php`
- `src/IngestionFeature/Domain/{SnapshotTierPolicy,SupplierContract}.php`
- `src/IngestionFeature/Domain/Repository/{BlobStoreInterface,BlobObject,CompressorInterface}.php`
- `src/IngestionFeature/Domain/Exception/BlobNotFoundException.php`
- `src/Shared/Infrastructure/Storage/MinioClientFactory.php`
- `src/IngestionFeature/Infrastructure/Repository/MinioBlobStore.php`
- `src/IngestionFeature/Infrastructure/Compression/ZstdCompressor.php`
- `src/IngestionFeature/Infrastructure/Adapter/Supplier4JsonlAdapter.php` (sub-paging)
- `src/IngestionFeature/Application/{RawSnapshotReader,GcReport,BlobGarbageCollector}.php`
- `src/IngestionFeature/Application/Command/{RawSnapshotCommand,BlobGcCommand}.php`
- `migrations/Version20261202120001.php` (nullable + ref + CHECK)
- `tests/Functional/Ingestion/TieredStorageTest.php`
- `tests/Unit/IngestionFeature/Adapter/Supplier4JsonlAdapterTest.php`
- `tests/Unit/IngestionFeature/{Domain/TierPolicyAndContractTest,Infrastructure/ZstdCompressorTest}.php`

**App — changed**
- `IngestSupplier` (tier branch), `DoctrineSupplierHotelLinkRepository`
  (raw columns + proposed-tuple fix), `CanonicalHotelWriter` (+`onboard`),
  `SupplierHotelLink` entity, `SupplierHotelLink{Snapshot,State,RepositoryInterface}`,
  `MinioQuarantineStore` (shared factory), config (`services.yaml`,
  `rate_limiter.yaml`, `http_client.yaml`, `.env*`, Dockerfile zstd+memory)

**Sims**
- `supplier4-sim/` (whole tree — 45 files incl. tests)
- `supplier1-sim/src/Endpoints/DumpHotelsJsonl.php` (buffered)

**Infra/docs**
- `compose.yaml`, `compose.prod.yaml`, `postgres/init/01-create-databases.sql`,
  `postman/suppliers.postman_collection.json`
- `docs/suppliers.md` (§6 S4 + §7 glance table + §9 gotchas + cheat sheet),
  `docs/decision-log.md` (three entries), `docs/tmp/raw-payload-policy-and-tiering-plan.md`
  (B1–B7 adjustments + follow-ups), `AGENTS.md`
