# Decision log

> Timestamped, dated decisions with rationale. Newest first. Each entry names: what was decided,
> why, and **what would change it**. Consult this before reopening a settled question.

## 2026-12-08 — Pull aborts when the cursor cannot be persisted (P2-2)

**Decided.** `IngestSupplier::persistCursor()` no longer swallows Redis failures: it logs an
error and throws `SupplierPullFailedException`, so the pull command exits non-zero and the next
window retries from the old cursor.

**Why.** Log-and-continue meant the entire catalog was re-pulled, re-written and re-queued on
every run for zero frontier progress while burning supplier rate-limit tokens — an outage made
the pipeline do maximal work for minimal signal. Fail-fast is honest and the retry is free
(idempotent pages).

**What would change it.** A cursor store with degraded-but-working semantics (e.g. eventual
persistence where a warning is acceptable) — not the case for Redis.

## 2026-12-08 — Ops hardening batch: ~2 min retry window, 7-day outbox retention, relay claim memory invariant

**Decided.** (1) Messenger retries: 6 retries, 2 s start, ×2, 60 s cap ≈ **2 min total window**
before the `failed` DLQ. (2) `ingestion:outbox-purge` with a **7-day** default retention for
published rows, deleted in **keyset batches** (default 5000, auto-committed per batch) over the
partial composite index `idx_outbox_published_at (published_at, id)`. (3) A relay startup
guard: `RELAY_BATCH_SIZE × RELAY_MAX_PAYLOAD_BYTES` must stay under a **192 MiB** claim budget
(75% of the PHP tripwire); batch size lowered 200 → 100.

**Why.** (1) The handler is idempotent, so long retries are free — a short DB blip must not dump
the whole backlog into `failed` (the old ~7 s window did exactly that). (2) The outbox is a
transport staging area, not an audit store; published rows grow unboundedly otherwise — and a
single multi-million-row DELETE was rejected (one giant transaction: WAL/lock churn, vacuum
spike, contention with the relay's claims); the batched keyset sweep is linear and each
transaction stays short. (3) The claim materializes every payload at once and the recycle check
runs only BETWEEN drains — the footprint must fit memory by construction, and the guard reads
the same env vars as the payload decoder, so it cannot drift.

**What would change it.** (1) A broker whose redelivery costs real supplier side-effects
(retries would no longer be free). (2) An audit requirement for published rows. (3) Streamed
claiming (per-row fetch) — then the batch-size invariant becomes a throughput knob, not a memory
contract.

## 2026-12-08 — Failure resolution compares supplier time, and Duplicate deliveries retry it

**Decided.** `ingestion_failures` stores the FAILING event's supplier timestamp
(`event_updated_at`); `markResolved()` resolves only rows with
`event_updated_at < :updatedAt` of the successful event. The handler now runs the resolution on
**both** `Succeeded` and `Duplicate` outcomes (Duplicate = redelivery of a success whose
resolution step may have failed on the first delivery).

**Why.** (1) The old guard-free resolution raced concurrent messages of the same hotel: an
older success could clear a failure about NEWER data. Comparing `occurred_at` (wall clock) with
the event's supplier timestamp was unreliable — supplier clocks lag. Storing the failing
event's own timestamp makes the comparison supplier-time-to-supplier-time. (2) Skipping
resolution on Duplicate meant a failed resolution was deferred until the hotel's *next* update
— possibly never; redeliveries now retry it.

**What would change it.** Suppliers whose `updated_at` is not monotonic (a success with a lower
timestamp can never auto-resolve; manual resolution needed).

## 2026-12-08 — Contract vocabulary: SupplierContractViolation / EventContractViolation; unknown supplier throws; S1 page ceiling

**Decided.** (1) The two same-named classes were renamed: IngestionFeature's →
`SupplierContractViolation` (found at the normalization point), CatalogFeature's →
`EventContractViolation` (found by `EventContractValidator`). (2) `SupplierContract::for()`
throws for unknown supplier codes (`'s1'|'s2'|'s3'` are listed explicitly — s3 previously rode
the silent default). (3) S1's pull now fails loudly when the dump page's declared
`Content-Length` exceeds the page ceiling (`PAGE_LIMIT × 256 KiB`, injectable for tests) — the
buffered-by-design body must not be buffered when the supplier already declared it absurd.

**Why.** The collision was a comprehension tax; the silent default was fail-fast-by-accident
(the locator guarded it) instead of fail-fast-by-design; the ceiling is the only meaningful
memory guard for a buffered page (per-line guards run after the buffer exists).

**What would change it.** S1 streaming (deferred per `docs/tmp/supplier-adapters-review.md` O1) — then
the response-level ceiling becomes redundant with per-line guards.

## 2026-12-08 — One rejection standard: adapters classify, they never skip (P0-2)

**Decided.** The three rejection paths collapsed into one rule: **a record the adapter cannot
normalize is CLASSIFIED into the page's `rejected` list (reason + verbatim body) and quarantined
by the pull — never skipped, never lost.** Page/transport-level corruption (no record identity)
still fails the pull loudly. `catch (\Throwable)` per record is gone: only the typed
`InvalidRecordException` converts into a `RejectedRecord`; a TypeError still crashes the pull.

Mechanics: `PullPage` carries `rejected: list<RejectedRecord>` alongside `hotels`;
`RecordReason` is the single string-backed taxonomy (`malformed_json`, `malformed_record`,
`non_object_record`, `missing_field`, `invalid_timestamp`, `invalid_star_rating`,
`invalid_coordinates`, `invalid_time`, plus the C4 codes) used by BOTH the adapters and
`ContractValidator`; `IngestSupplier` quarantines `page->rejected` and C4 violations through one
sink with one log line/counter. Unparseable ids derive a deterministic placeholder
(`unparseable:<sha256 16-hex>`) so the widened quarantine key (P0-1) holds without a schema
change. Oversized lines are classified BEFORE `json_decode` (S1/S4) — quarantine needs only the
raw bytes. C4 also gained the canonical field invariants (stars 1-5, coordinate pattern, HH:MM
times) so those supplier bugs quarantine at the source instead of surfacing as terminal Stage B
failures. The S4 hard line guard (128 MiB) stays a loud tripwire.

**Why.** The skip-and-log path let S1/S3 cursors advance past rejected records — permanent,
unquarantined loss, contradicting the "nothing vanishes silently" policy. Classification makes
"every record behind the frontier is either canonicalized or quarantined" structurally true,
gives ops one reconciliation surface, and stops `catch (\Throwable)` from masking our own bugs
as supplier data problems.

**What would change it.** A supplier whose malformed-record volume makes per-record quarantine
economically untenable (millions of junk rows) — then a pre-quarantine sampling/bulk-rollup
policy would precede this sink, not replace it.

## 2026-12-08 — Quarantine unique key widened to (supplier_code, supplier_hotel_id, sha256); record() is idempotent

**Decided.** `raw_quarantine`'s unique key changed from `sha256` to
`(supplier_code, supplier_hotel_id, sha256)` (`uniq_raw_quarantine_record`), and
`MinioQuarantineStore::record()` inserts with `ON CONFLICT DO NOTHING`. The redundant plain
`idx_raw_quarantine_supplier` index was dropped (the unique index's prefix serves those queries).

**Why.** The pull quarantines BEFORE the page transaction (durability-first), so any page-tx
retry re-encounters the same violating record and re-quarantined it — with the old key that was
a unique violation that crashed the pull at the same record on every retry: the supplier became
permanently un-pullable (P0-1 of `docs/tmp/ingestion-deep-review.md`). The widened key keeps
re-quarantine a no-op, lets a changed-but-still-violating body record a new row (history per
record version), and lets a byte-identical body from ANOTHER supplier keep its own row instead of
colliding cross-supplier.

**What would change it.** A need to dedupe quarantine globally by content (cross-supplier
dedupe) — flip the key back, but then `record()` must still be conflict-tolerant.

## 2026-12-08 — Test env: Doctrine metadata cache pinned to a per-process ArrayAdapter (stale-metadata trap fixed)

**Decided.** `when@test` sets `doctrine.orm.metadata_cache_driver` to a SERVICE driver
(`doctrine.metadata_cache.array`, a plain `ArrayAdapter` defined in services.yaml).

**Why.** The container image sets `APP_DEBUG=0`, so `KernelTestCase::bootKernel()` boots
NON-debug — where DoctrineBundle warms a `PhpArrayAdapter` metadata cache at compile time
(`var/cache/test/doctrine/orm/default_metadata.php`) and never refreshes it at runtime: entity
edits then never reach the functional suite's schema rebuild (the widened quarantine key was
invisible to the tests until the stale file was deleted). The service driver bypasses the
debug-dependent warmable adapter entirely — metadata is per-process and always fresh.
(Correction: a first attempt used `type: array`, which this DoctrineBundle version rejects at
compile time — only `pool`/`service` driver types are supported.)

**What would change it.** A test run whose metadata-loading cost matters (it does not at this
scale), or a DoctrineBundle version that refreshes the warmable adapter on source changes.

## 2026-12-08 — `linkToCanonical` is UPDATE-only: the pull is the only inserter of `supplier_hotel_links`

**Decided.** `attachCanonical` (INSERT … ON CONFLICT, carrying `raw_payload`/`raw_payload_ref`
for the insert arm) was replaced by `linkToCanonical(supplierCode, supplierHotelId,
canonicalHotelId)` — a plain UPDATE of `canonical_hotel_id`/`match_method`/`linked_at`. The
writer (`onboard()`) no longer proposes raw columns; column-group ownership is now method-level:
the pull owns every INSERT (row + raw tier snapshot), the canonical writer owns only the linkage.

**Why.** The insert arm was unreachable dead code in production — `prepare()` throws
`MissingSupplierLink` when the row is absent and `FOR UPDATE` prevents it vanishing mid-write — so
the raw params existed solely to keep a never-executed INSERT tuple CHECK-valid (the Phase B fix
after the tier CHECK caught the null tuple). Carrying raw data through the writer blurred the
two-stage provenance-bridge ownership and invited questions it shouldn't have had to answer.
UPDATE-only makes the invariant structural: the tier CHECK holds by construction because the pull
is the only writer that proposes raw columns.

**What would change it.** Any future path that must create a link without a preceding pull (none
exists today; `upsertRaw`/`upsertRawMany` remain the seeding API). If such a path appears, an
explicit `insertLinked` (separate method, pull-side semantics) is preferable to resurrecting a
symmetric insert-or-attach.

## 2026-12-08 — rawBody is universal AND verbatim: S3 slices the page, never re-encodes

**Decided.** `NormalizedHotel::$rawBody` became **non-nullable and truly verbatim** for
every supplier. S1/S2/S4 keep the stream text they already had; **S3 scroll** now reads the
raw page body (`getContent()` — S3 pages are contractually small, buffered by design) and
slices the `hotels` array into per-record source texts with a small
string/escape/depth-aware `JsonArraySlicer` (json_decode cannot give the original bytes
back). Each record's `rawPayload` is decoded **FROM its slice** — wire text first, decoded
payload second, never the other way around. The `rawBody ?? json_encode(rawPayload)`
fallback and the S3 re-encode are both gone; `ContractValidator` and `IngestSupplier` read
`rawBody` directly.

**Why.** The re-encode was a workaround for "the text is already gone" (`toArray()` discards
it) — semantically backwards for a field documented as the wire form, and it made S3's
quarantine bodies/size checks depend on a reconstruction. The slicer restores the correct
data direction: body → decode → payload, uniformly across all four adapters. A slice-count
mismatch against the decoded page is a loud `SupplierPullFailedException` (truncated or
unparseable pages can never silently mispair records).

**What would change it.** A future delivery mode whose records genuinely have no wire text
would need a real "canonical serialization" contract for rawBody — but no current supplier
has that shape.

## 2026-12-02 — `isSingleRequest()` → `PullShape` enum (readability refactor)

**Decided.** `CatalogSourceInterface::isSingleRequest(): bool` is replaced by
`pullShape(): PullShape` — the port now declares how a supplier's pages map to
HTTP requests instead of answering with a bool or a cost code. `PullShape`
(`PerPage` | `PerPull`) lives next to `PullPage` in `API/Service` and carries the
one piece of knowledge the decorator needs — `requestsForNextPage(bool
$isFirstPage): int`: the first page always makes one request (that is what gates
every pull); a `PerPage` source makes one per page; a `PerPull` source reuses the
first page's request for every later page. The decorator keeps a single policy
line — "one token per HTTP request" — and its reserve logic was extracted into a
private `reserveForNextPage()` returning a `ReserveOutcome` enum (`Granted` |
`NotNeeded` | `Stop`) instead of a bare bool return-code: `NotNeeded` keeps the
zero-cost page (S2 beyond the first) distinct from an actual grant; mid-pull
throttling is a `Stop` + log, never an exception (it is expected operation, not a
failure). Behavior is unchanged; only the naming and the loop shape changed.

**Why.** The original decorator read `$reservePerPage = !$this->inner->isSingleRequest()`
— a double negative — and the real policy ("first page always pays; later pages
pay iff per-request") was split between the port flag and a `|| $pages === 0`
patch. The first rename (`tokensPerPage(): int`) fixed the decorator but left the
adapter site cryptic: `return 0` read as "pages are free" when the truth is "the
one request was already charged to the first page". A shape enum lets the adapter
say what the supplier *does* (`PullShape::PerPull` — self-documenting) while all
cost math stays in exactly one place (`PullShape::requestsForNextPage`).

**What would change it.** A third delivery mode (one request per N pages, a
websocket stream, …) becomes a new enum case + one line in `requestsForNextPage()`
— the decorator and the pull loop stay untouched.

## 2026-12-02 — S1 dump becomes buffered by design; S4 streams — ingestion absorbs the transport divergence

**Decided.** In Phase B, supplier1-sim's jsonl dump changes from streaming
(`Response::stream` + per-row echo) to **buffered**: the sim builds the full
page body server-side and sends `Content-Length` (the `X-Next-Since` logic is
unchanged — it already computes from the materialized page). S4 keeps
**chunked streaming** with no `Content-Length`. The aggregator must absorb both
transport modes for the same jsonl protocol: the S1 adapter buffers
(`getContent()` — bounded because the contract caps records small and the body
size is known up front), the S4 adapter streams line-by-line with a byte budget
and treats a **truncated stream as a loud failure** (a partial page must never
look like a successful pull).

**Why.** The project's point is defeating supplier divergences, not converging
the sims. Today the divergence is accidental (S1 streams, the adapter buffers
anyway); making it deliberate turns it into a code-visible lesson: two
strategies justified per contract, partial-response semantics, and memory
budgeting with vs without a known size. Transport encoding stays
adapter-internal — `PullShape` remains `PerPage` for both (it answers *how many
requests a page costs*, not how the body is encoded), so the C4 gate, page
transactions and the rate limiter are untouched.

**What would change it.** A supplier that buffers but serves huge records would
need the byte-budget discipline on the buffered path too; a supplier that
streams but serves small records could buffer defensibly. The reusable rule is
"buffer where bounded and known, stream otherwise" — the sims stay deliberately
not ideal.

## 2026-12-02 — S4 adapter sub-pages one streamed response by a raw-byte budget

**Decided.** `Supplier4JsonlAdapter` no longer materializes a whole sim page
(~64 MiB of media, costing ~2× in memory: raw line + decoded array per
record). It splits one streamed response into sub-pages of its own ~32 MiB
raw-byte budget: an intermediate sub-page's cursor is its last row's
`updated_at` (the same value the sim emits), the final sub-page uses the
response's `X-Next-Since`. A single line above 128 MiB still fails the pull
loudly (supplier contract break); a truncated stream after some sub-pages
leaves those committed and the pull fails — the next run resumes after the
last good cursor (honest partial ingestion, the S2 malformed-tail rule for
jsonl).

**Why.** The 512M memory limit absorbed the 2×64 MiB peak, but the peak was
unnecessarily tied to the sim's page size. Sub-paging makes the aggregator's
memory bound independent of the supplier (~2×32 MiB + transients; measured
peak ≈ 206 MiB — the app limit is now 256M, the sim stays at 512M), and
shrinks page transactions/rollbacks. Live: the full 200-hotel catalog now
ingests in ONE pull run (~8s of 1-token-per-sub-page waits) instead of a dozen
single-page runs.

**What would change it.** A supplier streaming enormous SINGLE records would
push the per-line guard first; a much higher sub-page budget would trade
memory for fewer transactions.

## 2026-12-02 — Phase B implemented: Supplier 4 + tiered blob storage

**Shipped.** S4 sim (ingestion-only jsonl: chunked-streamed, byte-bounded pages,
`truncate_dump_after_lines` failure injection, ~10% 5–10 MiB media records);
S1's dump changed to buffered + `Content-Length` (the divergence the ingestion
absorbs). App side: `pullShape`-registered S4 adapter (line-by-line stream read,
byte-budget guard, truncation ⇒ loud failure), tiered write path in
`IngestSupplier` (write-ahead blob PUT before the page transaction,
content-addressed `{sha256}.zst`, zstd — ext added to the image), `raw_payload`
nullable + `raw_payload_ref` + a DB CHECK enforcing exactly-one-of, an inert
hot path (`attachCanonical` proposes the current tier shape but never writes
raw fields), `RawSnapshotReader` + `ingestion:raw-snapshot`, and
`ingestion:blob-gc` (grace + dry-run) built on `BlobStoreInterface`.

**The CHECK caught a real bug.** The first `attachCanonical` shape proposed a
row with both raw columns null, which PostgreSQL rejects even on the conflict
path — the proposed tuple must satisfy the tier invariant, so the writer now
passes the link's current `rawPayloadRef` through (read under the row lock).

**Deviations from the plan.** (1) `install-php-extensions zstd` was needed (the
image had zlib only) — done. (2) A shared `MinioClientFactory` now serves both
buckets (A2's "one HTTP client" claim, finally true). (3) The S4 sim pages by
bytes server-side (~64 MiB) because `X-Next-Since` must precede the body; the
adapter's own budget is a safety guard, not a pagination tool. (4) `memory_limit`
set to 256M in the app and 512M in the S4 sim — the measured pull peak with
sub-paging is ≈ 206 MiB (128M OOMs; the sim materializes a 64 MiB page and
its tests buffer one).

**Follow-ups (documented, not implemented):** S4 booking/offers/cancellation
endpoints (needed before S4 joins the booking saga); the quarantine
reconciliation job (`markResolved` still absent from `QuarantineStoreInterface`).

**Verified.** phpstan clean; app unit 118/118, functional 25/25 (tiered flow,
CHECK invariant, reader round-trip, GC); supplier4-sim 21/21, supplier1-sim
42/42; live s4 pull: 200/200 linked (20 tiered, 180 inline), blobs round-trip,
truncation fails loudly, GC sees the orphan from the crashed write.

## 2026-12-01 — PHP 8.3 → 8.5: security window closed; spool retired

**Decided.** All four Dockerfiles move to `dunglas/frankenphp:1-php8.5` (host PHP stays
8.3 — Ubuntu 24.04 has no 8.5 packages without a PPA, so phpstan/unit run inside the 8.5
image, documented in AGENTS §8; CI runs on 8.5). The S2 temp-file spool is **removed**:
`Supplier2XmlAdapter` now feeds `XMLReader::fromStream($response->toStream(false))`
directly — the response stream is pull-parsed with no intermediate file.

**Why.** PHP 8.3's security window ended 2026-11 — staying on it weakens the
production-ready story; 8.5 is the mature n-1 choice (security until 2029). The A7
"spool exists because PHP < 8.4 has no XMLReader::fromStream()" trigger is now consumed.

**Verified on 8.5:** phpstan level 9 clean, unit 105/294, functional 21/126 (Postgres +
Redis + minio), sim unit suites (20/27/21), live S2 streamed pull green, all containers
healthy. `XMLReader::fromStream(): static` never returns null — parse failures surface
during `read()` and are caught by the libxml error check (the old `=== false` guard was
dead code on 8.5).

**What would change it.** Evaluate 8.6 after its first few patch releases (extension
builds + FrankenPHP tag maturity); the sims and CI follow the same image bump.

## 2026-11-30 — Phase A implemented: contract + quarantine + S2 streaming (plan §A1–A7)

**Decided / shipped.** The no-silent-truncation policy is now code:

- **A1/A2**: minio (`bitnamilegacy/minio` — the official images are not publicly
  pullable from this environment: `minio/minio` on Docker Hub is auth-gated and quay
  returns 401) + `QuarantineStoreInterface`/`MinioQuarantineStore` + `raw_quarantine`
  index table (migration `Version20261130120001`). Buckets are created lazily by the
  app (`ensureBucket`, idempotent) — no init service. The S3 client uses
  **path-style** addressing (`pathStyleEndpoint => 'true'`); the AWS default
  virtual-host style resolves `bucket.minio` and fails in compose.
- **A3/A4**: `SupplierContract` (256 KiB record / 10k description / 20 photos /
  2048 photo-url / 500 rooms) + `ContractValidator`; `IngestSupplier` rejects
  violating records WHOLE before the page transaction — quarantine object (sha256
  content-addressed, `s{n}/{Ymd}/{sha}.json`) + index row + `ingestion.quarantined`
  metric + `raw_rejected` log. The `_truncated` marker and `capDescription`/
  `capPhotos` are gone. `NormalizedHotel` gained `rawBody` (S1 line / S2 hotel
  element XML) — the size check and the quarantine body prefer the wire format.
- **A7**: `CatalogSourceInterface::pullShape()` (S2 returns `PullShape::PerPull`:
  its pages are slices of one request charged to the first page; the decorator
  charges one token per request, so every pull is gated). S2 parses streamed:
  `buffer =>
  false` + `toStream()` spooled to a temp file, then `XMLReader` pull-parses it
  (`readOuterXml` per hotel, libxml error ⇒ pull fails loudly), pages chunked at
  1000 (binds stay far below the 65535-param ceiling).

**Deviation from the plan**: the plan said "parse directly from the HTTP stream" —
PHP 8.3 has no `XMLReader::fromStream()` (that is PHP 8.4+), so the response is
spooled to a local temp file (incremental, memory-bounded, deleted after the pull)
and streamed from disk. NOT minio staging — the "no staging" decision stands; the
spool is a local parse artifact.

**Verified**: phpstan level 9 clean; unit 105/294; functional 21/126 (real minio +
Postgres — quarantine object round-trip asserted); live pulls s1/s2/s3 green.

**What would change it.** PHP 8.4 in the image → drop the spool, use
`XMLReader::fromStream($response->toStream())` (done 2026-12-01: image is 8.5, spool
removed). A third delivery mode → the port now declares `PullShape` (renamed
2026-12-02), so a new mode is a new enum case + one line in
`PullShape::requestsForNextPage()`, not a new flag.

## 2026-11-30 — S2 dump: direct HTTP streaming, no minio staging; sim needs no changes

**Decided.** A7 parses the S2 XML dump **directly from the HTTP stream**
(`buffer => false` + `toStream()` + `XMLReader::fromStream()`) — the dump is
never staged in minio first. Staging would reintroduce full-document buffering
and add a pointless hop; minio's roles stay quarantine (Phase A) and S4
snapshots (Phase B).

**Verified sim-side:** supplier2-sim already streams — `Response::send()`
runs the streamer callback directly (the `ob_start` buffering in `body()` is
only hit by the outcome logger for status ≥ 400), `DumpHotelsXml` echoes per
hotel, `HotelRepository::each()` is keyset-paginated DB reads (1000/batch),
and there is no `Content-Length` → chunked transfer. No sim changes are part
of A7; optional load-test hardening (per-batch `flush()`, an `ob_get_level()`
assertion in `send()`) is noted but not scheduled.

**What would change it.** An immutable point-in-time audit copy of a
historical catalog (reprocessing requirement) — then staged dated dump objects
become worthwhile as an audit-trail feature, separate from ingestion.

## 2026-11-30 — S2 streaming is not deferred: A7 covers streamed parse + chunked pages

**Decided.** The "streamed-parse upgrade, deliberate follow-up" for S2 is retired: load
tests are coming and the result must be production-shaped. Plan §A7 now includes:

- **XMLReader pull-parse** over `'buffer' => false` + `toStream()`; one hotel element at a
  time via `readOuterXml()` — no DOM, no full-body string; libxml error detection so a
  truncated/malformed document fails the pull instead of silently yielding a partial parse.
- **Chunked pages**: one `PullPage` per 1000 records — bounded page transactions, under the
  Postgres 65535-parameter ceiling (~8.2k hotels would exceed it today).
- **New port capability `CatalogSourceInterface::pullShape(): PullShape`** (default
  `PerPage`, S2 `PerPull`): S2 pages are slices of one HTTP request charged to the
  first page, so the rate-limiter decorator's one-token-per-page assumption would
  otherwise stall the pull at S2's 1-req/10-min cadence. Per-request sources pay
  one token per page.

**Why.** S2 is the only supplier whose pages don't map to HTTP requests; the decorator
assumption "page ⇒ request" had to become an explicit, documented port capability.

**What would change it.** A third delivery mode (e.g. a websocket/event-stream supplier)
is a new `PullShape` case + one line in `requestsForNextPage()` (the port capability
was renamed from the bool `isSingleRequest()` to the `PullShape` enum on 2026-12-02).
S1 jsonl line streaming remains deferred (bounded already).

## 2026-11-30 — Policy: no silent truncation; contract + quarantine + S4 tiered storage

**Decided.** Supersedes the 256 KiB stopgap below. From now on nothing is silently
truncated — neither the raw snapshot nor the normalized event fields. Two mechanisms:

1. **Contract + loud rejection (S1–S3):** per-supplier hard limits (record/line bytes,
   field lengths, collection counts); a violation is a supplier bug → the record is
   rejected **before** the page transaction, the full raw body is written to a
   quarantine store (minio object + slim `raw_quarantine` index row), counted
   (`ingestion.quarantined`) and logged (`raw_rejected` + reason_code + sha256).
   The `_truncated` marker and `capDescription`/`capPhotos` are removed.
2. **Tiered storage (new S4 supplier):** S4 legitimately allows huge raw snapshots;
   snapshots ≤ 256 KiB stay inline in `raw_payload`, larger ones are stored as
   content-addressed zstd blobs (sha256 key) with `raw_payload_ref {object_key,
   size_bytes, sha256}` on the link row. Write-ahead (blob PUT first — idempotent by
   hash), orphan GC job, lazy read — the hot path never touches blobs.

Full step-by-step plan: `docs/tmp/raw-payload-policy-and-tiering-plan.md`.

**Why.** The stopgap was honest about losing data but silent truncation (or its marker
equivalent) is never acceptable in production: plausible-but-corrupt data is worse than
missing data. Quarantine makes rejection actionable; tiering keeps large-but-legitimate
payloads out of Postgres WAL/backups while retaining them fully.

**What would change it.** A real S1–S3 supplier whose contract must allow large records
would move it to the tiered path (like S4) instead of raising the reject limit.

## 2026-11-30 — rawPayload cap: 256 KiB marker, not a broken string (stopgap — SUPERSEDED)

**Decided.** `IngestSupplier::toSnapshot` caps the raw supplier snapshot at 256 KiB
(`MAX_RAW_PAYLOAD_BYTES`). An oversized snapshot is replaced by a **valid JSON marker**
(`{_truncated: true, _original_bytes, _preview}` — preview bounded at 4 KiB), and a
`raw_truncated` warning is logged. The link row, outbox event and canonical record all
survive — only the verbatim snapshot shrinks.

**Why.** `raw_payload` was the one unbounded supplier field (C4 caps description/photos but
not the snapshot), and jsonb has no practical limit. A truncated *string* would be corrupt
JSON — useless to every consumer — so the marker keeps the column valid and detectable.

**What would change it / open trigger.** The cap loses the original snapshot; pick a
no-data-loss policy before any real supplier connects: (a) tiered storage (full snapshot
into a separate table/object store for oversized rows), (b) reject-and-refetch semantics
with a reconciliation path, or (c) per-supplier field allowlists so snapshots never exceed
the cap. See `docs/tmp/supplier-adapters-review.md` §Open question.
→ **Superseded by the 2026-11-30 policy entry above** (contract + quarantine + tiering).

## 2026-11-30 — Supplier adapters review applied (R1–R4, S1 stopgap)

**Decided.** Applied the readability findings from `docs/tmp/supplier-adapters-review.md`:
`CatalogSourceInterface` imported (all adapters), `parseUpdatedAt` hoisted to
`AbstractPullAdapter`, S1's `nextOverlap()` extracted, `firstHeader()` helper added.
S1's rawPayload cap landed as the stopgap above; S2 (line-length guard) and O1 (streamed
reading) remain pending.

**Why.** The review found no correctness bug — these were hygiene fixes plus the one real
gap (unbounded raw_payload).

**What would change it.** S2/O1 depend on the S1 follow-up policy; revisit together.

## 2026-11-30 — SQL safety policy: bound values, guarded identifiers, explicit types

**Decided.** Raw SQL in the repositories stays, but under three executable rules (not discipline):

1. **Values are only ever bound parameters** (`executeStatement`/`executeQuery` with `$params`);
   interpolating a value into the statement text is forbidden.
2. **Identifiers are guarded**: every column-name render path goes through
   `Shared/Infrastructure/Persistence/Doctrine/SqlIdentifier` (`^[a-z_][a-z0-9_]*$`, throws
   `\LogicException`), wired into `DoctrineCanonicalHotelRepository`, `BatchInsertBuilder`
   (→ outbox + link batch inserts) and the link-repo render site.
3. **Every bound value carries an explicit DBAL type** — no default string coercion anywhere
   (audited all 16 raw-SQL call sites; gaps closed in outbox/link/failure/quarantine repos and
   the canonical `types()` map).

**Proof tests**: `SqlIdentifierTest` (unit, accepts/rejects matrix) and
`SqlInjectionResistanceTest` (functional — hostile payloads in name/city/address/description/
raw_payload stored verbatim; schema survives; `'; DROP TABLE ... --` stays data).

**Why.** The audit showed values were already always bound, but identifier interpolation and
untyped params rested on review discipline alone. The guard converts the one non-parameterizable
surface (identifiers) into a loud failure; explicit types remove coercion ambiguity; the
functional test proves inertness end-to-end instead of by inspection.

**What would change it.** A legitimate need to interpolate a non-constant identifier (Phase 3
search sorting/filtering) — allowed only via a whitelist map in code, still through
`SqlIdentifier`. See also the two deferred triggers below.

## 2026-11-30 — PHPStan level 9 + disallowed DBAL calls (L2, done)

**Decided.** PHPStan (level 9) is now the static gate: `composer phpstan` analyses `src/`
with zero errors, and `composer test` runs it before the unit suite. The
`spaze/phpstan-disallowed-calls` extension bans `Connection::prepare()` and
`Connection::quote()` (DBAL 4 already removed `exec()`/`query()`, so parameter
binding can't even be bypassed through those). A GitHub Actions workflow
(`static-analysis.yml`) runs phpstan + the unit suite on every push.

**What level 9 changed (real fixes, not suppressions):**
- Found a real bug: `Supplier1JsonlAdapter` threw `SupplierPullFailedException`
  without importing it — the class resolved to a nonexistent Adapter-namespace
  FQCN, so an invalid `updated_at` produced a fatal that the `catch (\Throwable)`
  silently swallowed as "invalid record skipped".
- `UnitOfWorkInterface::transactional()` is now generic (`@template T`), so the
  writer/handler/relay/ingest callers get their real return types.
- JSON/HTTP decode is narrowed at the boundary (`asObject`, `requireListOfObjects`)
  instead of casting `mixed` downstream; DBAL result rows are shape-guarded
  before use; `CanonicalWriteResult::terminalKind()` makes the kind-non-null
  invariant explicit; the serializer trusts the transport contract it decorates.
- One scoped, commented `ignoreErrors` for `property.unusedType` on Doctrine
  entities (generated ids + timestamps written by raw SQL) — framework
  hydration is outside the analysed code; everything else is level-9 clean.

**What would change it.** Any new raw-SQL module or a DI-bootstrap change that
needs a `bootstrapFiles` hook — the gate must stay green in CI.

## 2026-11-30 — Deferred trigger: split DB roles (migration owner vs runtime DML) (L4)

**Decided.** NOT splitting Postgres roles yet. When done: `app` = owner used **only** for
migrations; `app_runtime` = DML-only (no DDL, `USAGE` on sequences) for the aggregator, worker
and relay runtimes; migrations move out of the worker/ingestion entrypoints into a dedicated
one-shot step. Then even a hypothetical successful injection has no DDL surface.

**Why deferred.** All credentials are dev-only and the app never sees real user data; the
entrypoint restructure is the largest cost for a defense-in-depth layer whose threat model does
not exist yet.

**Reopen when.** The app handles real user data, deploys beyond local dev, or any supplier token
becomes non-fake.

## 2026-11-29T20:18Z — Pull cursor persistence: slow-cadence paginated pulls now make real progress

**Problem (owner-driven).** Without a persisted frontier, a throttled paginated pull silently
froze at page 1: every run starts at `since=null`/`cursor=null`, fetches page 1, and the
decorator's trailing token (`wait > MAX_WAIT`) stops the pull — the second page's token is a full
cadence window away. Page 2 would never be ingested, and the silent break made it look like
completion.

**Decided:**

- **`PullPage`** (`API/Service`): the yielded unit is now `hotels + ?string nextCursor` — the
  adapters knew the cursor at the yield point, the consumer needed it.
- **Port**: `pull(?string $cursor = null)` — the supplier-defined resume point (S1 keyset
  `since`, S3 scroll offset, S2 ignores). Still `: \Generator` (laziness is language-enforced).
- **`SupplierPullCursorStoreInterface`** + `RedisSupplierPullCursorStore`
  (`cache.pull_cursors` pool, keys `pull_cursor_<supplier>`, no TTL — the frontier must survive
  between scheduled runs).
- **Persistence semantics**: `IngestSupplier` sets the cursor **after the page transaction
  commits** (a crash keeps the old cursor → idempotent re-walk); `nextCursor = null` is never
  persisted (the stored frontier stays at the last real value, so the next run fetches rows
  updated after it); Redis failures warn and fall back to the idempotent re-fetch.
- **Decorator**: forwards the resume cursor to the inner source; logs a warning on the throttled
  trailing stop (`pull_throttled`, page count) so partial pulls stop looking like completion.

**Verified live** (S1, 2500 fixtures, 3 pages): run 1 ingested 2502 (2500 + the known −1s cursor
overlap), the frontier landed in Redis, run 2 ingested only the 501-row tail — true incremental
pulls.

**What would change it.** A DB-backed cursor table if Redis resets become unacceptable (Redis is
already the system's ephemeral-but-recoverable state home); per-run persistence if per-page
granularity proves too chatty (it isn't — one SET per page).

---

## 2026-11-29T12:07Z — Pull batching (Phase A+B): page-level transactions + multi-row statements

**Problem (owner-driven, highload).** The pull ran one DB transaction per hotel (link upsert +
outbox append) — M transactions / 2M statements / M commits for M hotels; the dominant DB cost
of the pipeline. Full rationale/tradeoffs: `docs/tmp/pull-optimization-plan.md`.

**Decided (owner answers baked in).** Page-level transactions + multi-row statements:

- **Phase A**: one transaction per PAGE (S1 = 1000 rows/page) — commits drop ~1000×; a failed
  page rolls back whole and re-pulls from the cursor (upsertRaw idempotent, LWW absorbs the
  regenerated events).
- **Phase B**: `OutboxRepositoryInterface::appendMany` (multi-VALUES INSERT, UUIDs in one
  statement) + `SupplierHotelLinkRepositoryInterface::upsertRawMany` (multi-VALUES
  INSERT … ON CONFLICT) — statements drop to 2 per page.
- Chunk = the adapter's page (cursor-aligned, no partial-page bookkeeping); no statement row
  cap (page sizes are adapter-bounded). C4 caps stay in `toEvent()` — the normalization point
  is unchanged.
- Benchmark targets agreed: backfill 1M hotels on S1; consumer throughput at worker scale
  N = 1/3/5 via the existing metrics.

**What would change it.** Async page prefetch (Lever 2) if supplier network latency dominates;
S2 streamed XML parse if the full-dump buffering shows memory pressure; a statement row cap if
pages ever outgrow Postgres's comfortable statement size.

---

## 2026-11-29T10:27Z — Relay second-pass hardening: self-recycling memory limit, payload size cap, reclaimed metric

**Problem (second deep review — see `docs/tmp/relay-critical-review.md` "Second pass").** Three gaps
survived the earlier fixes: the relay process had no leak-recycling limit (the consumer had
`--memory-limit`, the relay would crash at the 128M ini instead of recycling); one fat outbox
row could OOM the relay (DB data is trusted, not just pull-capped data); lease-expiry duplicate
sends were unmeasurable.

**Decided:**

- **N1** `RELAY_MAX_MEMORY_BYTES=67108864` (64M, below the ini): the command checks
  `memory_get_usage(true)` after each drain and exits **0** with a signal line — the restart
  policy recycles a fresh relay; a leak ends as a clean recycle, not a mid-batch crash.
- **N2** `RELAY_MAX_PAYLOAD_BYTES=1048576` (1MB): `OutboxPayloadDecoder` rejects oversized
  payloads as `corrupt('payload exceeds size limit')` before unserialize; the publisher drops
  them with the signal log.
- **N3** `claimLocked` returns `ClaimedBatch` (items + `reclaimed` count via the
  `claimed_at IS NOT NULL` select flag); the count flows through `DrainBatchResult` into the
  `ingestion.relay.reclaimed` metric — lease-expiry double-sends are now measurable.

**What would change them.** Memory cap: raise only alongside the ini (the invariant is
`RELAY_MAX_MEMORY_BYTES < memory_limit`). Payload cap: raise only if legitimate payloads grow
past 1MB (the pull caps at 10k description/20 photos — 1MB has 50× headroom). `message_type`
integrity check and idle-wake notification remain documented follow-ups.

---

## 2026-11-28T09:40Z — Relay review closure: counters (F2) + cooperative stop (F4); F5 applied; F6 elaborated

**Decided (closing the findings of `docs/tmp/relay-critical-review.md`):**

- **F2 counters**: `OutboxRelay` injects the existing `CounterInterface` and emits
  `ingestion.relay.published` (delta = sent), `.dropped`, `.failed` per drain — zero-delta
  metrics are not emitted, so idle drains stay silent. The relay's throughput/failure rate is
  now measurable like the write path's.
- **F4 cooperative stop**: `drain(int $limit, ?\Closure $shouldStop)` asks the caller between
  sends; the command passes `fn () => $this->shouldStop`, so SIGTERM breaks the batch gracefully
  mid-send — what was sent gets marked, the rest stays leased (reclaimed after expiry). The
  graceful shutdown contract no longer degrades under a slow-but-healthy broker.
- **F5**: already applied earlier (expiry 30s with renewal kept) — recorded as done.
- **F6 elaborated** (no code): unguarded `markPublished` is idempotent-by-design in the overlap
  scenario; the catch-all is the "never die" contract with logs+healthcheck as the signal; the
  second-precision lease is comfortable against the 14s-vs-30s guard margin.

**What would change it.** F6.2 (log-spam loop under a persistent DB outage) remains the deferred
Option A from the DB-outage discussion — backoff + transition logging in the command, reopen if
the spam ever becomes a real ops cost.

---

## 2026-11-27T21:31Z — AMQP timeouts become env vars: the lease guard can no longer drift from the DSNs

**Problem (F3 from the relay review).** The guard's per-send worst case hardcoded `4s`
(connect 2s + write 2s), mirroring the literal `?connect_timeout=2&write_timeout=2` in the
compose DSN strings — two copies of one fact, driftable silently.

**Decided.** `MESSENGER_CONNECT_TIMEOUT` / `MESSENGER_WRITE_TIMEOUT` are the single source:
the compose DSNs interpolate them (`${MESSENGER_CONNECT_TIMEOUT:-2}`, default 2), the app
services receive them as env vars, and the guard injects them through `services.yaml` env
processors and computes the worst case as their sum. Changing the timeouts now changes the
DSNs and the guard together.

**What would change it.** Nothing — the single-source rule applies to any future transport
option the guard depends on.

---

## 2026-11-27T21:20Z — Lease renewal is time-only; the message-count trigger removed

**Problem (owner-driven).** The renewal cadence had two triggers (every N successful sends OR
every T seconds). Critical analysis showed the message trigger is redundant: the correctness
bound is "between renewals a stamp ages at most `renewal_interval + one slow send` < expiry" —
only the wall-clock tick tightens that. The message trigger's entire activity concentrates in
**fast batches** (its only regime, since slow batches are already covered by the time tick),
where the lease stamps are fractions of a second old and every firing is a pure-waste multi-row
`renewClaim` UPDATE on the hot table — ~3 UPDATEs per 200-batch, ~15k per million messages,
× N relays.

**Decided.** Removed: `renewEveryMessages`/`recordSuccessfulSend()` from `BatchLease`,
`RELAY_RENEWAL_EVERY_MESSAGES` env knob, the relay's counter call, and the message-threshold
test. Kept: time threshold (`RELAY_RENEWAL_INTERVAL_SECONDS=10`), the guard (14s worst gap < 30s
expiry). Result: identical correctness, zero renewal UPDATEs in healthy batches, one less knob.

**What would change it.** Re-add a work-based trigger only if a future consumer's duplicate cost
makes renewing mid-fast-batch worthwhile — no such consumer exists (the inbox gate keeps
duplicates cheap).

---

## 2026-11-27T20:59Z — Relay scaling: BitmapOr claim indexes + 30s lease expiry; renewal kept

**Problem (owner-driven).** The relay will run as N processes (`--scale supplier-ingestion=N`).
Two review verdicts changed: (1) the claim query walked the whole leased backlog row-by-row
(`claimed_at` was not in the pending index) — with N relays polling every second the cost is
N × O(leased backlog)/s after any crash or broker outage; (2) lease renewal — previously judged
"dead insurance" because a single relay cannot overlap itself — becomes the mechanism that lets
crash recovery and mutual exclusion want opposite expiries.

**Decided:**

- **F1 fixed**: migration with a BitmapOr pair of partial indexes — one per OR branch:
  `(created_at) WHERE published_at IS NULL AND claimed_at IS NULL` (FIFO, never-claimed) and
  `(claimed_at) WHERE published_at IS NULL AND claimed_at IS NOT NULL` (oldest leases first).
  The old `idx_outbox_pending` was dropped (superseded; its only consumer was the claim).
  Interview-grade mechanics documented in `docs/tmp/relay-critical-review.md` (scaling section).
- **Expiry 60s → 30s**: safe because renewal prevents mid-batch overlap; the shorter expiry is
  pure crash-recovery speed (peers reclaim a dead relay's backlog within 30s). Guard still
  passes: worst gap 14s < 30s.
- **Renewal kept** (was: candidate for removal): under N relays a degraded-but-alive broker
  (~300ms/send × 200 batch ≈ 60s) opens exactly the overlap window; renewal closes it while the
  expiry stays short. Reopen the removal only if the relay stays single-instance forever.

**What would change it.** A single-relay-only deployment would let renewal be dropped; a
non-idempotent consumer (booking saga) would make duplicate prevention load-bearing, and the
same renewal primitive transfers there.

---

## 2026-11-27T02:33Z — Outbox relay: Option B with lease renewal implemented (publish outside the transaction)

**Problem (owner-driven).** The relay ran claim → broker sends → mark inside ONE DB transaction:
duration = batch × broker RTT, a hung broker held outbox row locks, and the "atomicity" was fake
(the publish can't roll back). Analysis + options live in
`docs/tmp/outbox-relay-publish-ordering.md`.

**Decided — Option B + lease renewal:**

- **Three phases**: tx1 claims (unclaimed OR lease-expired, SQL-side `now()`, `FOR UPDATE SKIP
  LOCKED`) + stamps `claimed_at` → publishes OUTSIDE any transaction with per-message success
  tracking → tx2 marks **only the proven ids** (sent or dropped-as-corrupt). Blind batch marking
  was rejected explicitly: it would mark never-sent rows published (message loss).
- **Lease renewal**: `claimed_at` re-stamped every N messages / T seconds so a slow-but-healthy
  broker can't outlive its own lease; in healthy operation it never fires. The claim timestamp
  serves two masters (mutex during active work vs crash recovery) — renewal resolves the
  tension: expiry stays short (60s → fast crash recovery) while batch size is a free knob
  (`RELAY_BATCH_SIZE=200`).
- **Client timeouts**: AMQP DSNs gained `connect_timeout=2&write_timeout=2` (no `read_timeout` —
  no broker reads without confirms; no `confirm_timeout` — loss-detection, not dedupe; the
  local-broker silent-loss window is negligible → documented reopen trigger). Fail-fast on the
  first send error leaves rows leased for the expiry reclaim; a hung broker throws in ≤2s so
  SIGTERM drains complete again.
- **Startup guard** (pcntl-guard style): warns when `renewal_interval + send worst case ≥
  claim_expiry` — the lease-gap invariant can't drift silently. Timestamps are second-precision
  (`TIMESTAMP(0)`) — tests wait >1s across lease boundaries.
- **Highload levers documented, not implemented** (§7 of the ordering doc): the pull-side
  backfill INSERT loop is the real write bottleneck and the consumers are the process
  bottleneck (`--scale aggregator-worker=N`); the relay itself publishes thousands/sec locally.

**What would change it.** Remote broker → revisit confirms + lease tuning; relay scaling →
`--scale supplier-ingestion=N` (already safe).

---

## 2026-11-27T00:31Z — Relay keeps publishing inside its transaction (Option A), with documented reopen triggers

**Problem (owner discussion).** `OutboxRelay::drain()` runs claim → N broker sends → mark inside
one DB transaction: transaction duration = batch × broker RTT, a hung broker holds outbox row
locks, and the transaction is only DB-atomic (the publish can't be rolled back).

**Decided — keep A, document the alternatives.** Full analysis in
`docs/tmp/outbox-relay-publish-ordering.md`: A (current) vs B (publish outside, mark inside, with a
claimed_at reclaim sweep) vs C (batch in-tx) vs D (broker-side dedupe). A wins on
complexity-for-value: one relay, moderate load, and the at-least-once duplicates it produces are
already absorbed by the inbox gate; B adds real machinery (visibility timeout + sweep) for a
lock-hygiene problem we don't currently have. Invariants restated: **no loss** (send before
mark), **duplicates allowed** (inbox dedupes), **poison never blocks** (drop path).

**Reopen triggers (from the doc):** scaling to multiple relay instances with row contention;
broker RTT becoming the majority of drain time; observed `idle in transaction` connections or a
broker hang demonstrably holding outbox locks; measured throughput shortfall traced to the
transaction. The B pattern is documented so the switch is a bounded piece of work.

---

## 2026-11-26T22:17Z — Graceful shutdown hardened: build-time pcntl guard + relay-only behavioral test

**Problem (owner-driven).** Symmetric guards were missing: pcntl presence was only enforced by
the Dockerfile extension list (a dev edit could silently degrade `docker stop` back to instant
kills), and nothing tested the relay's graceful stop.

**Decided — three layers, with a deliberate vendor/ours split:**

1. **Dockerfile build-time guard**: `php -m | grep -q pcntl || (echo … && exit 1)` — the image
   build fails if pcntl is ever removed from the extension list. `ext-pcntl` in composer.json
   was considered and rejected (would block native-Windows devs; the build guard covers the
   image, which is the only place it matters).
2. **`IngestionRelayCommand::STARTED_MARKER`** — a readiness line printed at -v AFTER the
   pcntl handlers are registered, before the loop. Two consumers: ops (visible "Relay started."
   in startup logs) and the test (a synchronization point so a signal never arrives before the
   handler exists).
3. **`GracefulShutdownTest` (relay only)** — spawns `ingestion:relay` as a Process, waits for
   STARTED_MARKER via `waitUntil()`, sends SIGTERM, asserts **exit 0** (0 = handler ran and the
   loop ended by cooperation; 143 would mean the default action killed it). The marker-before-
   signal ordering removes the classic boot-vs-signal race instead of relying on sleeps.

**Why no consumer behavioral test.** `messenger:consume`'s signal handling is Symfony vendor
code — re-testing it in our suite would test upstream, and the parts we own (pcntl in the image,
exec/PID-1 in the entrypoint) are covered by the build guard and the container-level live
verification respectively (PID-1 wiring cannot be exercised from a PHPUnit subprocess anyway).

**What would change it.** A consumer test becomes worth it if we ever wrap/replace the consumer
loop with our own code; the marker/waitUntil pattern transfers unchanged.

---

## 2026-11-26T21:56Z — pcntl added to the app image: graceful SIGTERM shutdown became real

**Problem (found while explaining signal handling).** Symfony guards all signal registration with
`function_exists('pcntl_…')` — and our image never installed `pcntl`. So the documented graceful
stop (finish in-flight message → ack → exit 0) was dead code: SIGTERM took its default action
(instant kill), every `docker stop`/deploy killed work mid-message. Data stayed safe (owned
transactions roll back, inbox gate dedupes redeliveries) — but the tidy shutdown didn't exist.

**Decided.** `pcntl` added to the Dockerfile (`install-php-extensions … pcntl`). Verified live:
SIGTERM to the consumer logs "Stopping worker." and both consumer and relay exit **0**.

**What would change it.** Nothing — pcntl is a tiny CLI-only extension; the invariant going
forward is "the app image must include pcntl" (any Dockerfile/extension-list change must keep it).

---

## 2026-11-26T19:56Z — Worker memory limit lowered to 96M (must stay under the PHP ini ceiling)

**Problem.** The image's PHP `memory_limit` ini is 128M, but the consumer ran
`--memory-limit=256M` — the messenger limit could never trigger; PHP would fatal at 128M first,
making the "graceful" recycling dead code (the exit still happened, but ungracefully).

**Decided.** `--memory-limit=96M` on the worker (both compose files). Invariant to remember:
**the messenger memory limit must always sit below the PHP ini `memory_limit`**, otherwise the
graceful path never fires. Verified: `docker compose exec aggregator-worker php -i | grep memory_limit` = 128M.

**What would change it.** Raise the ini in a shipped `php.ini` (then the messenger limit can rise
proportionally); or remove the messenger limit and rely on the ini fatal + restart policy if
graceful recycling is ever unwanted.

---

## 2026-11-26T17:18Z — Healthcheck redesign: system aggregation + feature-owned probes, no HealthFeature module

**Problem (owner-driven).** The `/health` probe chain ran through the CatalogFeature public API
(`HotelCatalogInterface::ping → Service → Manager → CatalogHealthInteractor → repo ping`) — an
ops concern polluting the feature's port surface, with nowhere honest for Phase 3/5 probes
(Redis, RabbitMQ) to live. A full standalone HealthFeature module was rejected: health has no
domain logic (hollow DDD module) and a centralized module would become a coupling hub depending
on every feature's infrastructure.

**Decided (registry pattern).** System-level aggregation + feature-owned probes:

- `HealthCheckInterface` (Shared port): `roles()`, `isCritical()`, `check(): HealthCheckResult`
  (DTO with `name/healthy/detail`); checks are tagged `health.check` services.
- **Per-runtime registration via `APP_ROLE`** (`web|worker|relay`, set in both compose files):
  a `HealthCheckRegistry` filters checks by the current role — e.g. a future broker check belongs
  only to worker/relay because the web runtime never touches RabbitMQ. Env-presence filtering was
  rejected: all three runtimes have `MESSENGER_TRANSPORT_DSN` set, so presence signals
  configuration, not usage.
- **Severity**: critical failure → 503 `degraded`; non-critical (suppliers) → 200 `degraded`;
  `HealthCheckRunner` computes the overall status.
- **Payload restructured** to a stable array — `{"status","checks":[{"name","status","detail"}]}`.
- `CanonicalDbHealthCheck` owns the raw `SELECT 1` (try/catch, detail = exception message);
  `ping()` deleted from the canonical repository port and the whole CatalogFeature health slice
  (`CatalogHealthInteractor`, service/manager methods) removed — the port stays pure domain.
- `docker/healthcheck.sh` now checks the **HTTP 200 status line** (`ignore_errors` +
  `$http_response_header`), payload-agnostic — the old `"db":"ok"` grep broke on the restructure
  and would break on every future one.

**What would change it.** A full `HealthFeature` module if health ever grows real logic (schedules,
history, remediation); liveness-vs-readiness split if k8s orchestration arrives; per-check
`detail` is already in the payload, so no schema change is needed to add diagnostics.

---

## 2026-11-25T07:32Z — Option B chosen: explicit UnitOfWork transactions replace the doctrine_transaction middleware

**Problem.** Second critical review of the write path found the strongest remaining blind spot:
the writer's whole contract (gate atomicity, the A1 FOR UPDATE lock) silently depended on an
ambient `doctrine_transaction` middleware that the code could not see. Any future caller of
`write()` outside the bus would degrade silently — raw SQL auto-commits, the lock holds nothing.

**Decided (closes the A/B fork).** Option B: `UnitOfWorkInterface` moved to `App\Shared\Domain\Repository`,
the middleware removed from `messenger.yaml`, and each atomic unit owns its transaction explicitly —
the writer wraps gate + canonical writes, the handler wraps gate + failure record as one pair.
Atomicity is now part of the code; the FOR UPDATE lock is always inside a real transaction.

**Implementation bug found and fixed on the way.** `DoctrineUnitOfWork` used
`EntityManager::wrapInTransaction()`, which closes the EntityManager on ANY exception (it assumes
a failed flush corrupted the unit of work). A domain exception inside the write unit (the normal
terminal path) left the manager closed, so the handler's failure-record transaction crashed with
`EntityManagerClosed`. The unit now manages the DBAL connection transaction directly — our repos
are raw SQL and never flush. Side-effect fix: the relay had the same latent bug (one DB error
mid-drain would have closed the EM for the whole long-running process).

**Also decided this session:**
- **`messageIdGate`**: malformed UUID message ids are terminal (`TerminalReason::InvalidMessageId`)
  instead of "invalid UUID" DB errors retrying forever. New kind persisted in `failure_kind`.
- **`WriteOutcome::Duplicate`**: the writer distinguishes duplicate deliveries; the handler's
  exhaustive `match` does zero follow-up work for them — no resolved-marking UPDATE on the hot
  path during redelivery storms (highload decision).
- **Serializer boundary clarified** (no code): the poison boundary is
  `PoisonTolerantSerializer::decode` (undecodable bodies → `poisoned_messages` → `PoisonMessage`
  no-op ack); the version gate is the writer's FIRST check — the version-skew defense that only
  works if shape changes bump `SCHEMA_VERSION` (now a documented contract on the event class).

**What would change them.** Reopen explicit transactions if a future framework upgrade provides a
cleaner ambient transaction that the domain can introspect; keep the Duplicate outcome unless the
writer gains outcomes the handler must act on for duplicates too.

---

## 2026-11-25T04:51Z — Critical review of the write path: fixes A1/A2/B1/B2/B3/B4/C1/C2/C4/D1/D2

Owner asked for a critical review of `NormalizedHotelEventHandler` + `CanonicalHotelWriter`. Full
table in `docs/tmp/phase2-review.md` §16. Decisions, newest first:

- **D2 — strict missing link**: a `NormalizedHotelEvent` without a preceding pull (no link row) is
  now **terminal** (`MissingLink`) instead of silently onboarding a link with an empty
  `raw_payload`. The pull guarantees the row exists, so this path is an anomaly. Cost accepted:
  every dispatching test seeds a link row first.
- **B1 — marker removed**: `TerminalIngestionFailureInterface` deleted (supersedes the 03:01Z
  entry). R1 catches `\DomainException` — the PHP hierarchy IS the terminal taxonomy; a new domain
  failure can no longer escape classification by forgetting a marker.
- **B3 — `TerminalReason` enum**: terminal outcomes carry a machine-readable kind
  (`invalid_data`, `missing_link`, `unsupported_schema`, `unknown_room_type`), persisted in
  `ingestion_failures.failure_kind`, so ops group/alert on kinds instead of grepping reasons.
  Kinds map from exception classes in the writer (instanceof) and from direct terminal returns.
- **C1 — failure lifecycle**: `resolved_at` + `markResolved()` on every successful write (same
  transaction). Scope decision: auto-resolve only — no console command (SQL listing documented).
- **C2 — `failed` may hold terminal messages**: accepted as deliberate (the message is not done
  until its failure record is durable); runbook in `docs/tmp/phase2-review.md` §8.1 — replay is safe and
  idempotent. Rejected: Envelope/RedeliveryStamp logging (churn not worth it yet).
- **C4 — payload caps at the pull**: `IngestSupplier` caps description (10k) and photos (20, URL
  ≤ 2048) with `payload_capped` warnings — the outbox/AMQP never carries oversized messages.
  Writer-side guard unnecessary (TEXT/JSONB have no tight bounds).
- **D1 — event slimming**: `rooms`/`amenities` removed from `NormalizedHotelEvent`; they stay in
  the pull-side `NormalizedHotel` for the room-type phase.
- **A1 — concurrent onboarding race fixed** with `findForUpdate()` (`SELECT … FOR UPDATE`); the
  second worker serializes on the link row and merges via LWW. Known residual (accepted): FOR
  UPDATE cannot lock a *missing* row — unreachable because the pull always writes the link first.
- **A2 — schema bounds validated**: VOs + factory + writer identity guards turn "value too long"
  DB errors into terminal data failures.
- **B2 — schemaVersion gate**: unsupported versions are terminal (`UnsupportedSchema`).
- **B4 — tripwire log** on the terminal-path gate skip (`terminal_already_recorded`).

**What would change them.** Reopen D2 if a future feature dispatches events without a pull
legitimately (then: synthesize a raw payload or relax to warn-and-onboard). Reopen C1's scope if
ops demand a listing command. Reopen C2's logging if `failed`-queue forensics become a need.

---

## 2026-11-25T03:14Z — Terminal outcomes as values: CanonicalWriteResult replaces handler try/catch

**Problem (owner-driven).** The marker-exception design still used exceptions as control flow for
*expected* outcomes: the handler had to `catch (TerminalIngestionFailureInterface)` and relied on
the R1 "throw before any write" convention to stay correct. That convention was documentation, not
type enforcement.

**Decided.** The writer now **returns** a `CanonicalWriteResult` (enum `WriteOutcome::Succeeded|Terminal`
+ optional `reason`) instead of throwing terminal exceptions. The terminal/transient classification
is part of the return type (R4), and the boundary is the writer's try/catch shape — it only converts
terminal failures inside its R1 transform phase, before any write. The handler has **no try/catch at
all**: it consumes the result and records terminal outcomes (gate-guarded, exactly-once). Transient
failures still throw and propagate to the retry strategy.

- `TerminalIngestionFailureInterface` stays as the **Domain-internal** taxonomy: the factory/matchers
  throw it, the writer converts it to a value in R1. Domain throws, Application converts — exceptions
  for unexpected/construction failures, values for expected operation outcomes.
- The "throw before any write" convention is now structural: the writer's only `catch` wraps the
  read+construct block, so a terminal outcome is impossible after the first write by code shape.

**Why it's stronger (rationale).** The handler can no longer forget to classify; a new terminal kind
is a new `terminal()` production site in the writer or a new enum case, not a handler edit; future
structured terminal data (error codes) drops into the result naturally; `write()` is now testable as
pure "returns a value" without exception assertions.

**Costs accepted.** Two idioms coexist (factory throws, writer returns); the writer call site (today
only the handler) must handle the result.

**What would change it.** If terminal outcomes ever need to carry *structured* payloads, add a
`TerminalReason` enum to `CanonicalWriteResult` rather than returning to exceptions. Keep the marker
unless the Domain stops throwing construction failures.

---

## 2026-11-25T03:01Z — Terminal-failure taxonomy: catch a marker interface, not each concrete exception

**Problem (owner-flagged).** The handler caught `InvalidCanonicalHotelDataException` directly —
every future terminal failure type (unknown room type, bad coordinates, supplier unknown) would
require a new catch in the handler, or silently fall through to the retry path and land in
`failed` as a "transient-looking" message that can never succeed.

**Decided.** Introduce `TerminalIngestionFailureInterface` (Domain/Exception) — a taxonomy marker
that `InvalidCanonicalHotelDataException` and `UnknownRoomTypeException` implement. The handler
catches the marker only (R4: classify before catching — the taxonomy extends by implementing, not
by touching the handler). The marker's docblock encodes the R1 structural contract: **terminal
failures MUST be thrown before any write** — the handler swallows them and the middleware commits,
so a post-write terminal throw would commit partial state silently.

**Critical review of "what if the catch throws"** (also this entry): the two catch writes
(gate + failure record) are inside the middleware transaction — a throw rolls both back, the
transport retries the whole handler, and the terminal recording is idempotent via the gate.
Consequence: a message whose failure-record write kept failing during an outage lands in `failed`
after retries; a later replay records it once. Safe, and consistent with R3.

**Regression found and fixed in the same change:** validation-first made the terminal path
redeliverable (validation re-throws on every delivery) — `ingestion_failures` had no dedupe, so a
redelivery after a committed terminal outcome would have INSERTED A DUPLICATE failure row. Fix:
the catch now gate-guards the record — `if (!tryConsume(messageId)) return;` — the gate dedupes
the failure record too, making terminal recording exactly-once. Proven by unit test
(`testRedeliveryAfterCommittedTerminalOutcomeDoesNotDuplicateFailureRecord`) and by the
functional `IngestionFailureTest` (double delivery → `ingestion_failures` stays 1).

**What would change it.** A result-object design (writer returns `WriteResult` instead of throwing
terminal exceptions) is the stronger alternative — revisit if terminal outcomes ever need to carry
structured data or if post-write terminal checks become real; the marker survives until then.

---

## 2026-11-24T18:05Z — Domain-write discipline: four named rules replace phase-specific comments

**Problem (owner-flagged).** The writer's "Phase 1 / Phase 2" comments were reactive descriptions
of one method, not reusable knowledge; the two write branches sat at different abstraction levels
(`upsertLww` vs raw `insert`+`attachCanonical`), hiding their symmetry.

**Decided.** Two moves:

1. **Extract the general rules** the code demonstrates and cite them by name:
   - **R1 transform before you mutate** — terminal-failing work (parse/validate/map) before the
     first write;
   - **R2 one transaction = one atomic write unit** — only the writes inside the middleware;
   - **R3 the dedupe gate commits only together with a final outcome** — success: gate+writes;
     terminal: gate+failure-record; transient: gate rolls back;
   - **R4 classify before catching** — terminal vs transient decided by the class thrown.
   Documented with their production names (Bernhardt's functional core/imperative shell, Alexis
   King's parse-don't-validate, Khorikov, Fowler's Unit of Work, outbox/inbox) in
   `docs/tmp/phase2-review.md` §15 "Domain-write discipline". The code cites R1–R4 instead of phase prose.
2. **Symmetry for the write branches:** the onboard path became a private domain-named
   `onboard()` operation (insert + attachCanonical composed in Application), so both branches read
   as one operation each — `upsertLww` (existing) vs `onboard` (new). The invariant "a new golden
   record is always created together with its supplier link" is now stated by the name, not left
   implicit    in two raw calls. Cross-repository merge was rejected: the two writes belong to
   different repository ports (hotels vs links); composition belongs in Application.
   *(Refined 2026-11-24T18:30Z — owner follow-up): the branch is now an if/else on a domain
   predicate `SupplierHotelLinkState::hasCanonical()` instead of an early return on a raw null
   check; the mutual exclusivity of "apply" vs "onboard" is visible in the code shape, and the
   predicate reads as domain language rather than persistence detail.*

**What would change it.** A different DDD taste could prefer the matcher returning a `MatchResult`
VO instead of the private method; revisit only if the matching logic itself moves into the writer's
decision path (fuzzy v2).

---

## 2026-11-24T17:41Z — Validation-first: terminal-failure contract made structural, not order-dependent

**Problem (owner-flagged).** The "what survives a terminal failure" contract was an accident of
statement order inside `CanonicalHotelWriter`: the dedupe gate ran *before* the factory could throw
`InvalidCanonicalHotelDataException`, so the inbox row happened to survive while nothing else had
been written yet. Inserting any write between the gate and the validation would silently change
the contract.

**Decided.** Split the writer into two phases:
- **Phase 1 — reads + pure construction** (`links.find` + `toHotel`): no writes, so a terminal
  data failure throws before anything exists — nothing to half-commit by construction.
- **Phase 2 — writes only** (gate + LWW upsert / onboard + link FK): runs inside the
  `doctrine_transaction` middleware; any failure here is transient/DB and rolls the *whole*
  transaction back (gate included), so a retry re-consumes.

The handler's terminal-failure catch now writes the only two rows that must survive a terminal
failure — the **dedupe gate + the failure record** — atomically with the middleware's transaction.
The contract is now expressed by *which phase the code is in*, never by line order. Tests updated:
`IngestionFailureTest` asserts `canonical=0, links=0, inbox=1, failures=1` (exactly the gate and
the record survive).

**Explicit transactions (Option B) remain tabled** — the owner will decide A vs B after reviewing
this change. Under B this same split maps 1:1 onto an explicit `UnitOfWorkInterface` in the writer
(+ the port moves to Shared), and the middleware is removed.

**What would change it.** Nothing — terminal position for the ordering concern; A vs B is the only
open fork.

---

## 2026-11-22T22:19Z — Owner validated differences #1 and #2; Q&A and command triggers recorded

**Decided.** Owner confirmed "keep as is" for: (1) the event carrying normalized fields (not
id-only) — the id-only alternative would leak supplier vocabulary into the consumer; (2)
unrecoverable domain errors going to `ingestion_failures` (not the Messenger `failed` queue).
The full Q&A (all 8 questions, incl. jitter/graceful-shutdown/dedupe/inbox) and a table of the
three ingestion processes (`ingestion:pull` one-shot vs `ingestion:relay` resident vs
`messenger:consume` resident — who triggers whom) were recorded in the owner-plan doc, deleted in
the 2026-12-10 docs/ reorganization (its validation verdict lives in the two entries below); the
three-process table is now covered by `AGENTS.md` §6 and the runtime guide §6.

**What would change it.** Nothing this session — terminal positions for #1/#2. The id-only-event
alternative and full-jitter remain open only as future production options.

---

## 2026-11-22T21:58Z — Owner's own plan (from the Symfony docs) validated against the implementation

**Outcome.** The owner derived a plan from the Symfony Messenger docs; it matched the
implementation ~90 % (pull lock, raw+outbox atomicity, DTO payload, 3 error classes, schema
version, supervised consumers). Three deliberate differences were validated and explained:
1. **Event carries normalized fields, not just ids** — `supplier_hotel_links` stores *raw*
   supplier JSON, so an id-only event would force the consumer to re-parse supplier vocabulary,
   breaking the single normalization point. (Alternative tabled: normalized columns on the link
   table + id-only event — not chosen.)
2. **Unrecoverable domain errors → `ingestion_failures`, not the failure transport** — the docs'
   `UnrecoverableExceptionInterface` route mixes them with exhausted transients in `failed`
   (unreplayable vs replayable becomes indistinguishable). Queue separation is the classification.
3. **Inbox kept** — not load-bearing for the LWW hotel handler, but observable, cheap, and
   non-negotiable for Phase 5 booking ("don't charge twice").

**Decided this session.** Added worker hardening per the docs' production guidance:
`--time-limit=3600 --memory-limit=256M` on the consumer (stateless worker + supervisor restart).
Jitter stays at Symfony's default 0.1 (±10 %, *not* full jitter) — a custom full-jitter retry
strategy is deferred until multi-consumer production.

**What would change it.** Choosing the id-only-event alternative (normalized columns on
`supplier_hotel_links`) would change §1 above; enabling full jitter changes Q5.

---

## 2026-11-22T15:27Z — Cleanup after Variant B + correctness fix

**Fixed a real bug found during cleanup.** The `doctrine_transaction` middleware existed as an
abstract service but was **never wired into the bus** — the canonical handler ran without a
transaction and each raw-SQL statement auto-committed individually, so a crash between the inbox
gate and the canonical write could diverge them. Fix: `messenger.bus.default.middleware:
[doctrine_transaction]` + `CanonicalWriteAtomicityTest` (a mid-handler DB failure proves the full
rollback; the test fails without the middleware).

**Cleanup applied.** Removed `symfony/doctrine-messenger` (its transport is retired; the
transaction middleware lives in `doctrine-bridge` and stays). Migration 006 drops the unused
`messenger_messages` table. Verified live: pull → outbox → relay → RabbitMQ → worker → canonical
(100/100), queue drained, `/health` 200.

**What would change it.** Nothing — terminal position. (Revisit only if the Doctrine transport
ever returns, e.g. the test env choosing it for broker-free runs.)

---

## 2026-11-22T15:16Z — Variant B implemented: RabbitMQ on the shared DB (broker swap)

**Decided.** Implemented `docs/tmp/rabbitmq-and-db-split-plan.md` §9 (Variant B): RabbitMQ transport on the
**shared** `app-db`. Verified live end-to-end (pull → raw+outbox atomic → relay → `canonical` queue
→ worker → canonical; 100/100 published; poison body → `poisoned_messages`, worker stays up).

**What changed.** `symfony/amqp-messenger` + `ext-amqp` in the image; `rabbitmq:3-management`
service; `outbox_messages` table (migration 005) + `OutboxRelay` + `ingestion:relay`; `IngestSupplier`
appends to the outbox instead of dispatching (raw-at-pull + outbox in one transaction — the raw-at-
pull decision **survives** because the DB is shared); AMQP transports (`canonical` work queue,
`failed` DLQ) with `PoisonTolerantSerializer` unchanged; **new `aggregator-worker` container** runs
the consumer (the relay occupies the ingestion container's resident slot — so containers became
three, correcting §9's "stays two"); `when@test` uses `sync://` so tests need no broker/ext-amqp
(the real AMQP path is verified live); `messenger_messages` is now unused (kept; drop later).

**Why.** The user chose the middle path: broker features (queues/DLX, TTL delays, ops UI,
throughput) without the DB split's reversals. All application machinery (inbox, LWW, quarantines,
failures, limiter, locks) survived unchanged — that was the de-risking claim, and it held.

**What would change it (triggers).** The DB-split triggers remain open (see 14:40Z entry): separate
DBs / independent scaling → then §1–§7 of the plan apply on top (raw-in-event reversal, second EM,
consumer move is already done).

---

## 2026-11-22T14:50Z — Broker swap and DB split are orthogonal; Variant B (RabbitMQ on the shared DB) tabled as the cheaper first step

**Context.** Clarifying `docs/tmp/rabbitmq-and-db-split-plan.md`: the broker change (Doctrine→RabbitMQ) and
the storage change (shared→separate DBs) are independent axes. The full plan = both; **Variant B**
= broker swap alone.

**Key facts recorded.** Variant B costs ~2 days and requires only the outbox+relay + AMQP config
(everything else — small event/raw-at-pull, writer, consumer container, one DB — survives). It
buys broker features (queues/DLX, TTL delays, ops UI, throughput) but **not** independent
runtime scaling — the shared DB remains the coupling point. The only cost unavoidable in either
variant is the outbox+relay, because RabbitMQ is outside the DB transaction.

**State.** Both variants tabled (§1–§7 full, §9 broker-only). The 14:40Z "keep Doctrine" decision
stands until a variant is validated and a dated "decided: migrate" entry is written.

**What would change it.** Validation of §5/§6/§9 → decide each axis separately (broker: features
needed? storage: independent scaling needed?) → dated decision entry.

---

## 2026-11-22T14:45Z — RabbitMQ + DB split: plan drafted, decision pending validation

**Context.** Re-evaluating the 14:40Z "keep Doctrine" decision by drafting the full migration plan
(`docs/tmp/rabbitmq-and-db-split-plan.md`): RabbitMQ transport + separate aggregator/ingestion databases.

**State.** The plan exists, the tradeoffs are tabled (§5), five open decisions are named (§6).
Nothing implemented. The 14:40Z decision stands until the tradeoffs are validated and the go is
given.

**What would change it.** Validation of §5/§6 → a dated "decided: migrate" entry, and the migration
sequence (§4) becomes the task list.

---

## 2026-11-22T14:40Z — Keep the Doctrine queue; RabbitMQ deferred until a documented trigger fires

**Context.** Frustration-driven re-evaluation after building the full ingestion pipeline (retries,
poison quarantine, terminal-failure records): "do we need RabbitMQ for the future async jobs
(payments, notifications, per-API rate limits)?"

**Decided.** Stay on the Postgres Doctrine queue. Do **not** migrate to RabbitMQ now.

**Why.**

- Everything the future jobs need is already satisfiable on the Doctrine transport:
  per-API isolation = `queue_name` per API + separate `messenger:consume` processes (bulkhead);
  per-API retry backoff = per-transport `retry_strategy`; delays = `available_at`; dead-letter =
  `failed` queue_name; per-API rate limits = pull-side/outbound limiter decorators (queue is not
  involved in rate limiting at all).
- RabbitMQ sits **outside the DB transaction**: it would force an outbox table + a relay process +
  broker ops + a new failure mode (broker down), while removing *none* of the existing complexity —
  inbox, last-write-wins, poison quarantine, and terminal-failure tables are transport-agnostic
  application logic and would survive the swap unchanged.
- Our scale (tens of thousands of hotels, demo booking volume) is far below the throughput where a
  Postgres queue becomes the bottleneck.
- Messenger abstracts the transport: the swap is config + a relay when the trigger fires, not a
  rewrite.

**What would change it (triggers).** Reopen if any of these becomes true:

1. The runtimes get **separate databases** (the shared `app-db` assumption that makes
   Postgres-as-queue viable breaks — see the build-plan transport note).
2. **Throughput**: sustained queue throughput that outruns a single Postgres instance (millions of
   messages/hour), or queue polling visibly loads the DB.
3. **Independent scaling** of producers/consumers with per-service ownership.
4. A broker feature we genuinely need and cannot fake: per-message TTL delay queues without
   polling, priorities, routing keys, or federation. (None needed through Phase 5.)

---

## 2026-11-22 — Terminal failures: two durable tables, never the Messenger `failed` queue

**Decided.** Domain/data failures (`InvalidCanonicalHotelDataException`) → `ingestion_failures` (reason + ids);
undecodable bodies → `poisoned_messages` (raw body + headers + reason). The Messenger `failed`
queue receives **only** transient failures that exhausted retries.

**Why.** The queue separation *is* the recoverable/unrecoverable classification: everything in
`failed` is transient by construction, so `messenger:failed:retry` can never touch a terminal
failure — no `UnrecoverableExceptionInterface` markers, no error stamps, no replay guards needed.
(That heavier machinery would only be needed if terminal failures had to share the `failed` queue.)

**What would change it.** A requirement that terminal failures be *replayable* from the same queue
as transient ones.

## 2026-11-22 — Poison bodies: decode failures are quarantined, never crash the worker

**Decided.** `PoisonTolerantSerializer` (decorating the signing serializer) catches
`MessageDecodingFailedException`, records the raw body in `poisoned_messages`, logs, and substitutes
a no-op `PoisonMessage` so the worker acks and keeps looping.

**Why.** The default Symfony behavior (reject + re-throw) crashes `messenger:consume` once per
poisoned row — 1000 bad rows = 1000 restarts. A decode failure is terminal: you can't replay a body
you can't decode, so a durable quarantine (not the retry machinery) is the right fate.

**What would change it.** A need to *automatically* recover poisoned rows (impossible — the body is
undecodable by definition).

## 2026-11-22 — `supplier_room_type_links`: permanent, declarative, never fuzzy

**Decided.** Room types are **declared by the supplier before integration** and persisted in
`supplier_room_type_links` (permanent table). `RoomTypeMatcher` is a deterministic lookup over that
vocabulary. No fuzzy matching for room types, ever; fuzzy remains scoped to hotel identity (v2).

**Why.** Room types are a fixed vocabulary agreed upfront — a classification problem that needs a
lookup table, not a matching pipeline. Contrast with `supplier_hotel_links` (the permanent
provenance bridge: raw snapshots + `is_locked` + fuzzy-ready seams).

**What would change it.** A supplier that cannot provide a vocabulary upfront (would require an
offline mapping/classification job — a different subsystem).

## 2026-11-22 — Rate limiter and pull lock: shared Redis from day one

**Decided.** `symfony/rate-limiter` + `symfony/lock` with `RedisStore` for the per-supplier pull
throttle (`rate_limit:s1|s2|s3`) and the per-supplier pull lock (`pull:{code}`). Not "local until we
scale".

**Why.** Shared state is the default answer (notes 03-step 5); it removes the "local is fine as long
as…" conditional entirely. Costs one Redis round-trip per page; Redis is core infra here anyway
(Phase 3 cache, Phase 5 idempotency). Future breakers use the same pattern.

**What would change it.** Nothing — this is the terminal position.

## 2026-11-22 — Raw snapshot at pull time; small signed event on the queue

**Decided.** Stage A writes `supplier_hotel_links.raw_payload` **and** dispatches a small
`NormalizedHotelEvent` in one transaction (Doctrine transport = the outbox). The event carries
normalized fields only, never raw JSON, never secrets.

**Why.** Small messages (notes 04-step 10); raw stored once; `raw_payload` doubles as the
re-ingestion diff source; matches the build-plan transport note.

**What would change it.** Nothing — this is the terminal position.

## 2026-11-22 — Single `ingestion` queue (bulkhead justified, not violated)

**Decided.** All three suppliers share one `ingestion` transport and one consumer pool.

**Why.** The bulkhead rule exists because consumers that make partner HTTP block each other. Our
Stage B is DB-only — no partner calls at consume time — so one homogeneous queue is correct;
partner isolation lives entirely on the pull side. If Stage B ever calls a supplier, split transports
per supplier (shape documented in `docs/tmp/phase2-review-findings.md` §7.1).

**What would change it.** Stage B gaining outbound HTTP (should not happen — canonical write is
local).

## 2026-11-21 — Symfony 7.4 (not 7.2), one codebase, two runtimes, in-process gateway

**Decided.** Symfony **7.4 LTS** (7.2 was EOL/blocked by Composer security advisories); one Symfony
modular monolith in `app/` with two runtimes (FrankenPHP web + `messenger:consume` worker); the
gateway folded in as in-process ports (`SupplierClient`/`CancellationClient`, narrow per-operation
ports defined in Phase 4/5); DDD + Hexagonal + Clean layering (API/Application/Domain/Infrastructure,
API-inside-feature variant).

**Why.** 7.2 is not an LTS and was capped at an advisory-flagged version; two runtimes share
`app-db` so Postgres-as-queue is viable; in-process gateway avoids a needless hop and stays
extractable behind ports.

**What would change it.** Independent scaling of the gateway (extract it behind the ports), or a
requirement that the two runtimes own separate DBs.
