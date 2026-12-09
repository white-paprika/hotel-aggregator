# Ingestion pipeline — deep architecture review (2026-12-08)

Scope: the whole ingestion path — **pull** (`IngestSupplier`, the four adapters, rate-limiter
decorator, contract/tier policy, quarantine, blob GC), **relay** (`OutboxRelay`, `DoctrineOutboxRepository`,
lease machinery, poison machinery), and **handle** (`NormalizedHotelEventHandler`, `CanonicalHotelWriter`,
LWW/inbox/failure repositories) — plus their configs and migrations.

Read together with the earlier reviews: `relay-critical-review.md` (relay internals),
`supplier-adapters-review.md` (adapter internals), `load-test-readiness-plan.md` (R1-R4, still
unapplied). Findings that those docs already fixed or recorded are marked as such; everything
else is new.

Verdict up front: **the write path is excellent — the rejection path has two genuine design
breaks (P0-1, P0-2), both in the one feature whose whole purpose is "nothing vanishes
silently".** They contradict the system's own stated contract and would bite the moment a
supplier misbehaves in the way the contract machinery was built to survive.

---

## Findings, ranked by severity

### P0-1 — Quarantine re-entry crashes the pull (unique index + plain INSERT) — **FIXED 2026-12-08**

- `raw_quarantine` had `UNIQUE (sha256)` (`migrations/Version20261130120001.php:33`) and
  `MinioQuarantineStore::record()` did a plain `INSERT`.
- `IngestSupplier::filterPage()` quarantines **before** the page transaction
  (`src/IngestionFeature/Application/IngestSupplier.php:100-116`). A page-transaction retry
  re-pulled the same page and re-quarantined the same body → unique violation → pull aborted at
  the same record on every retry: the supplier became permanently un-pullable. The S1/S4 `−1s`
  overlap could trigger the same within one run.

**Applied (decision: widen the key).** Unique key is now
`(supplier_code, supplier_hotel_id, sha256)` (`uniq_raw_quarantine_record`,
`migrations/Version20261208120000.php`); `record()` uses `ON CONFLICT ... DO NOTHING`. Semantics:
re-quarantining the same body for the same supplier hotel is a no-op; a changed-but-still-violating
body records a new row; a byte-identical body from ANOTHER supplier keeps its own row. The
redundant `idx_raw_quarantine_supplier` was dropped (the unique index prefix serves those
queries). Functional test added: re-ingest same violating record (dedupes) + cross-supplier
identical body (keeps its own row). While fixing this, a stale-metadata trap in the test env was
found and fixed (metadata cache pinned to `array` in `when@test`, see decision-log 2026-12-08).

---

### P0-2 — Adapter-level rejects bypass C4 entirely — **FIXED 2026-12-08 (unified rejection standard)**

- (Was:) S1/S3 skipped malformed/invalid records with a log warning while the supplier cursor
  advanced past them — the record was never quarantined and never re-fetched. S2/S4 re-fetched
  but deterministically-bad records were skipped forever. `catch (\Throwable)` per record
  masked our own bugs as supplier data problems.

**Applied (decision: one rejection path — "identify and preserve, or fail loud").**

- `PullPage` carries `rejected: list<RejectedRecord>`; adapters classify per-record failures
  into it (never skip): malformed jsonl → `malformed_json`, non-object records →
  `non_object_record`, missing fields → `missing_field`, unparseable timestamps →
  `invalid_timestamp`, S2 XML elements → `malformed_record`. Oversized S1/S4 lines are
  classified BEFORE decoding. Only `InvalidRecordException` is converted — other exceptions
  still fail the pull.
- `RecordReason` — one string-backed taxonomy shared by adapters and C4; `IngestSupplier`
  quarantines `page->rejected` + C4 violations through ONE sink (same log line, counter,
  reason-code dimension). Unparseable ids derive `unparseable:<sha256 16-hex>` (deterministic,
  no schema change).
- C4 extended with the canonical field invariants (stars 1-5, coordinate format, HH:MM times)
  so those supplier bugs quarantine at the source instead of becoming terminal Stage-B
  failures.
- Page-level corruption (S2 malformed document, S3 page JSON, S4 truncation, HTTP/429, the
  128 MiB memory tripwire) still fails the pull loudly — no record identity exists to preserve.

---

### P1-1 — `PullShape`/rate-limiter model is now wrong for S4; trailing token waste

- The decorator's contract is "one token per HTTP request"
  (`src/IngestionFeature/Infrastructure/RateLimiter/SupplierRateLimitDecorator.php:90-97`,
  `PullShape.php` docblock). S4 sub-pages one response into byte-bounded pages
  (`Supplier4JsonlAdapter.php:157-190`) but inherited `PullShape::PerPage` — so **each 32 MiB
  slice costs a token; one 64 MiB response costs 2-3**. The enum's semantics ("PerPage: each
  page is its own request") no longer describe reality for S4.
- Separately, the final loop iteration reserves a token *before* discovering the generator is
  exhausted — in the **non-throttled** case that token is consumed for a page that doesn't
  exist (only the throttled path avoids consumption). The docblock (lines 22-28) overstates
  the protection. Minor rate loss per run, but the claim is inaccurate.

**Fix directions (see decision below):**

> **DECISION NEEDED — how to charge S4:**
> - (a) A third `PullShape` case (e.g. `SubPaged`) with a per-page token cost the decorator
>   can compute (e.g. charge only the first sub-page of each response; adapter reports
>   "response boundary" pages).
> - (b) Move S4's sub-paging out of the adapter into a decorator that owns the byte budget —
>   the shape model stays accurate because the decorator sees real pages.
> - (c) Accept over-charging (document it): S4 is rate-limited 1 token/s anyway, so
>   sub-page charging just slows S4 slightly. Cheapest, least clean.

---

### P1-2 — Relay claim materializes the whole batch's payloads in memory — **FIXED 2026-12-08**

- (Was:) batch × payload = 200 × 1 MiB = 200 MiB worst-case claim peak, while the recycle
  check only runs BETWEEN drains — the config coupling was latent, not enforced.

**Applied.** A startup `guardMemoryInvariant` in `IngestionRelayCommand` (mirroring the lease
guard) fails loudly when `RELAY_BATCH_SIZE × RELAY_MAX_PAYLOAD_BYTES` exceeds the 192 MiB claim
budget (75% of the 256 MiB tripwire) — the same env vars feed the payload decoder, so the check
cannot drift. `RELAY_BATCH_SIZE` lowered 200 → 100 in compose/.env/.env.test so the current
config satisfies the invariant. (A byte-bounded SQL claim was considered and rejected — the
window-function approach fights `SKIP LOCKED`; the invariant + tuning is the honest fix at this
scale.)

---

### P1-3 — Outbox has no retention: `published_at` rows are never purged — **FIXED 2026-12-08**

**Applied.** `OutboxPurge` (application service) + `ingestion:outbox-purge` command
(`--older-than-days` default 7, `--batch-size` default 5000, `--dry-run`): deletes published
rows older than the window, never touches pending/leased rows. Decision: 7-day retention.
Deletion is KEYSET-BATCHED (a single DELETE of millions of rows was rejected: one giant
transaction = WAL/lock churn + vacuum spike + contention with the relay's claims): each batch
selects a bounded slice of the `(published_at, id)` order — supported by the partial composite
index `idx_outbox_published_at` (migration Version20261208150000) — deletes it auto-committed,
and resumes AFTER the last deleted tuple, so the sweep is linear in the eligible rows.
Functional tests cover the old/fresh/pending split and a multi-batch walk (injectable batch
size). Schedule it externally (cron).

---

### P1-4 — The `failed` DLQ is a dead end: 3 retries ≈ 7 s, unconsumed, unmonitored — **FIXED 2026-12-08** (retry window; observability documented)

**Applied.** Retry strategy now 6 retries, 2 s start, ×2 multiplier, 60 s cap ≈ **2 min total
window** (decision: ~2 min — the handler is idempotent, so long retries are free; a short DB
blip must not dump the backlog into `failed`). The `failed` queue remains manual
(`messenger:failed:*`) — documented in `docs/healthchecks.md` as an ops check; no consumer is
added (a DLQ consumer that auto-replays would turn poison into a loop).

---

### P2-1 — S1 jsonl has no line-length guard; S4's 16→128 MiB window decodes-then-rejects — **FIXED 2026-12-08**

- (Was:) S1 buffered + decoded an unbounded line before the 256 KiB contract reject fired; S4
  decoded the 16→128 MiB window before rejecting it.

**Applied.** Both halves closed by the unified-rejection work plus one guard: S1/S4 classify
oversized lines BEFORE decoding (`AbstractPullAdapter::rejectIfTooLarge` — P0-2); S1 gained a
response-level page ceiling (declared `Content-Length` > `PAGE_LIMIT × 256 KiB` → loud failure,
injectable for tests) — the only meaningful guard for a buffered-by-design page, since per-line
guards run after the buffer exists. S4's 128 MiB memory tripwire stays loud by design.

---

### P2-2 — Cursor-persist failure → infinite rework with no fail-fast — **FIXED 2026-12-08**

- (Was:) `persistCursor()` swallowed Redis failures with a warning and the pull kept
  committing every page — infinite rework under an outage.

**Applied (decision: abort).** A cursor-persist failure now logs an error and throws
`SupplierPullFailedException` — the pull aborts, the command exits non-zero, the next window
retries from the old cursor. Unit test: a throwing cursor store aborts the pull.

---

### P2-3 — `markResolved` is more eventual than documented; Duplicate skips it — **FIXED 2026-12-08**

- (Was:) resolution ran only on Succeeded; a failed resolution was deferred until the hotel's
  next update — possibly never.

**Applied.** Resolution now runs on Succeeded AND Duplicate (Duplicate = redelivery retry of the
resolution). Correctness under concurrent messages of the same hotel: the failure row stores the
FAILING event's supplier timestamp (`event_updated_at`, migration Version20261208140000) and
`markResolved` only clears rows with `event_updated_at < :updatedAt` — supplier time compared to
supplier time (wall-clock `occurred_at` is not comparable). Functional test: an older success
does NOT clear a newer failure.

---

### P2-4 — Contract/docs nits — **FIXED 2026-12-08** (except R1, listed separately)

- ~~`SupplierContract::for()` silent default~~ — now throws for unknown codes; `s1|s2|s3`
  listed explicitly (decision-log 2026-12-08).
- ~~help text `s1 | s2 | s3`~~ — now `s1 | s2 | s3 | s4`.
- ~~duplicate `ContractViolation` class names~~ — renamed: `SupplierContractViolation`
  (IngestionFeature) and `EventContractViolation` (CatalogFeature).
- Load-test readiness R1 (pull lock 3600 s TTL blocks a full hour after a crash —
  `IngestionPullCommand::PULL_LOCK_TTL_SECONDS`) — still open, tracked in
  `load-test-readiness-plan.md`.

---

### P3 — DRY / SRP / code consistency

1. **`normalize()` duplicated 4×** (S1/S2/S3/S4 adapters, ~35 lines each, ~80% identical).
   Hoist a shared assembler into `AbstractPullAdapter` taking an "extras" shape
   (`description, checkInTime, checkOutTime, photos, amenities, rooms`).
2. **`IngestSupplier` is a 10-dependency orchestrator** (validate → quarantine → tier →
   blob-store → compress → snapshot → event → outbox → cursor → counters → logging). SRP
   tension: extract a per-page `PagePipeline` (accepted records → snapshots + events) so the
   use case stays a transaction/cursor skeleton.
3. **Unit-test port fakes are re-implemented anonymous classes in 5+ files** (the
   `linkToCanonical` rename touched all of them). A shared fake library would DRY this and
   make port changes one-file diffs.
4. **Schema bounds duplicated 3×**: `EventContractValidator` (≤8/≤64),
   `CanonicalHotelFactory` (≤8), the link-table DDL — keep-in-sync hazard; a single
   `SupplierIdentity` VO or shared constants would collapse them.
5. **Dead code:** `HotelCatalogManager` imports `App\CatalogFeature\Domain\Entity\Hotel` — a
   class that does not exist (dead import, unexecuted); the whole
   `HotelCatalogManager/HotelCatalogService/HotelDtoMapper/ListHotelsByCityInteractor/HotelDto`
   chain is unused Phase 3 scaffolding. Fine as scaffolding, but the dead import means it's
   not even compile-checked.
6. **Three result layers for one write** (`WriteOutcome` enum + `CanonicalWriteResult` +
   `WriteExecution`) — justifiable only because of the post-commit LWW anomaly log;
   borderline over-modeling, readable enough to keep.
7. **Two gate-claim sites** (writer tx claims the inbox; handler tx claims gate+failure for
   terminals) — correct but the same "gate" concept is split across two classes; a tiny
   `IngestionGate` collaborator would make the invariant one place.
8. Minor: `@unserialize` suppression vs loud `json_decode` everywhere else — justified
   (corrupt bytes are expected), rationale is documented.

---

## By dimension (summary)

- **Reliability:** strongest area (LWW, row-lock onboarding, three-phase relay with lease
  renewal + fail-fast + cooperative stop, write-ahead blobs + GC, exactly-once inbox). Broken
  only where the rejection path was bolted on top of the adapters (P0-1, P0-2) and in the
  operational dead-ends (P1-3, P1-4, P2-2).
- **Consistency:** the model is coherent — every durable write is either inside an explicit
  `UnitOfWork` or idempotent by construction; logging only after commits resolve (writer,
  handler, relay all follow it); cursor-after-durable-write. The one systemic inconsistency is
  the **double rejection standard** (parse errors = skip+log vs contract errors = quarantine).
- **Responsibilities:** clean column-group→method-level ownership after `linkToCanonical`
  (pull inserts, writer links). The relay is a proper transport adapter (orchestrator +
  publisher + lease + metrics split). `IngestSupplier` is the SRP outlier (P3-2).
- **Security:** genuinely good — signing serializer + poison quarantine, `allowed_classes`
  whitelist on `unserialize`, `SqlIdentifier` executable guard on every identifier
  interpolation, bound values everywhere, `max_redirects: 0` on supplier clients. Residual
  risks: (a) the unserialize whitelist must be manually kept in sync with the event's object
  graph — a future nested object type silently mass-drops new payloads as corrupt; **pin it
  with a test**. (b) Outbox payloads are trusted DB data — the whitelist is the only barrier
  if any future feature writes there from an untrusted source; document that boundary.
  (c) Quarantine/poison bodies are stored verbatim — fine (never rendered).
- **SOLID:** S — `IngestSupplier` (P3-2). O — adapters + decorators open for extension,
  closed for mod (S4 was added without touching S1-S3). L — decorator/wrapper semantics
  honored (lazy generator contract). I — narrow ports are the best part of the design.
  D — everything depends on ports; infrastructure is wired via aliases. Solid overall.
- **DRY:** the two real offenders are `normalize()` ×4 and the test fakes ×5; the rest
  (`DbRow`, `BatchInsertBuilder`, guard helpers) is exemplary DRY.

## What must NOT change

- The pull tx shape (upserts + outbox atomically, cursor after commit).
- The relay's claim/publish/mark three phases with `SKIP LOCKED` + lease renewal.
- The writer's terminal-vs-transient classification (`DomainException` → value, `Throwable` →
  retry).
- `FOR UPDATE` onboarding serialization + LWW merge.
- `DbRow`/`SqlIdentifier`/`BatchInsertBuilder` hardening.
- The write-ahead blob + CHECK constraint + GC crash model.

---

## Remediation backlog

| # | Fix | Effort | Decision needed? |
|---|---|---|---|
| 1 | ~~P0-1 quarantine idempotent insert (+ functional retry test)~~ **DONE** | — | ~~yes~~ decided: widened key |
| 2 | ~~P0-2 rejection-path standard + narrow catches~~ **DONE** | — | ~~yes~~ decided: unified classification |
| 3 | P1-1 PullShape model for S4 + trailing-token accuracy | S-M | yes — (a)/(b)/(c) |
| 4 | ~~P1-2 relay claim memory invariant~~ **DONE** | — | — |
| 5 | ~~P1-3 outbox purge job~~ **DONE** | — | ~~yes~~ decided: 7 days |
| 6 | ~~P1-4 retry window + failed-queue observability~~ **DONE** | — | ~~yes~~ decided: ~2 min |
| 7 | ~~P2-1 S1 line guard + S4 pre-decode reject~~ **DONE** | — | — |
| 8 | ~~P2-2 cursor fail-fast~~ **DONE** | — | ~~yes~~ decided: abort |
| 9 | ~~P2-3 markResolved on Duplicate (+ supplier-time guard)~~ **DONE** | — | — |
| 10 | ~~P2-4 unknown-supplier throw, help text, ContractViolation rename~~ **DONE** | — | ~~yes~~ decided: rename both |
| 11 | P3-1 normalize() DRY, P3-3 fake library, P3-4 bounds unification | M | no |
| 12 | P3-5 dead import / Phase-3 scaffolding cleanup or intentional keep | S | yes — keep scaffolding? |

## Open decisions (for the owner)

1. ~~**P0-1**: quarantine unique key — `sha256` only, or `(supplier_code, supplier_hotel_id, sha256)`?~~
   **Decided & implemented: widened key.**
2. ~~**P0-2**: rejection standard for adapter-level parse failures — (a) quarantine raw lines,
   (b) fail the page loudly, (c) monitored skip?~~
   **Decided & implemented: unified classification — per-record rejects quarantine, page-level
   corruption fails loudly.**
3. **P1-1**: how to charge S4 sub-pages against the rate limiter — third PullShape case,
   decorator-owned sub-paging, or documented over-charging?
4. ~~**P1-4**: acceptable total retry window before DLQ?~~ **Decided & implemented: ~2 min
   (6 retries, exponential, 2 s start).**
5. ~~**P2-2**: abort the pull on first cursor-persist failure, or keep log-and-continue?~~
   **Decided & implemented: abort.**
6. **P3-5**: keep the Phase-3 scaffolding (HotelCatalog* chain) as-is, or remove until Phase 3
   actually starts?

Suggested order once decided: **1 → 2 → 7 → 8** (the rejection path + failure modes first),
then **3 → 4 → 5 → 6** (throughput/ops), then **9 → 10 → 11 → 12** (polish).
