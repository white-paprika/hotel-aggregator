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

### P0-2 — Adapter-level rejects bypass C4 entirely: skip-with-log, cursor advances, data lost

- S1: malformed jsonl line → `continue` after a warning
  (`src/IngestionFeature/Infrastructure/Adapter/Supplier1JsonlAdapter.php:52-60`);
  `normalize()` failure → `catch (\Throwable)` + warning + skip (62-70). The page cursor comes
  from the supplier's `X-Next-Since` header (line 44), so the pull **advances past the skipped
  record — it is never quarantined, never re-fetched, gone forever**. S3 is identical
  (`next_cursor`, `Supplier3ScrollAdapter.php:66-103`). S2/S4 re-fetch next run (cursorless /
  sub-page cursor) but a deterministically-bad record is skipped forever and still never
  reaches quarantine.
- This directly contradicts the pipeline's own policy: "a record we cannot preserve must stop
  the pull, never vanish silently" (`IngestSupplier` docblock) and the C4 claim "nothing is
  silently truncated". The distinction parse-failure vs contract-violation is invisible to
  ops: both are warnings in a log.
- **Worse:** `catch (\Throwable)` around `normalize()` turns *programmer errors* (a TypeError
  from a future refactor) into "invalid hotel record skipped" — masking our own bugs as
  supplier data problems. S3 additionally has a silent `continue` (no log) for non-array
  hotels (line 69-71), inconsistent with its own catch block.
- `supplier-adapters-review.md` S5 claimed "every skip is logged … no silent loss" — that
  verdict predates Phase A quarantine and is false today.

**Fix directions (see decision below).** In all cases, narrow the catches to
`SupplierPullFailedException` (+ a new `InvalidRecordException` if needed) so real bugs
propagate instead of being logged as bad data.

> **DECISION NEEDED — the rejection standard:**
> - (a) **Quarantine raw unparseable lines** under a derived id (sha256 of the body) — full
>   traceability, consistent with C4; needs `supplier_hotel_id` to become nullable-or-derived
>   in `raw_quarantine`.
> - (b) **Fail the page loudly** on an unparseable record (matches S4's per-line guard
>   philosophy: a broken record means the supplier broke its contract) — simplest, loudest,
>   but one bad byte stalls the whole supplier until fixed.
> - (c) **Keep skip-and-log** but upgrade to `error`-level logs + a counter metric
>   (`ingestion.adapter.skipped`) + doc that this is a *known, monitored* loss path.
> - Recommendation: (a) for parse failures with a recoverable identity, (b) for
>   structure-level corruption.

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

### P1-2 — Relay claim materializes the whole batch's payloads in memory

- `claimLocked()` does `fetchAllAssociative()`
  (`src/IngestionFeature/Infrastructure/Repository/DoctrineOutboxRepository.php:97-114`):
  batch × payload = **200 × 1 MiB = 200 MiB peak**, while `RELAY_MAX_MEMORY_BYTES` (64 MiB) is
  the recycle threshold and PHP's tripwire is 256 MiB. The recycle check only runs *between*
  drains (`IngestionRelayCommand.php:73`), so a worst-case batch can't be interrupted by it —
  the config coupling is latent, not enforced.

**Fix direction:** per-claim payload byte budget (stop claiming once cumulative payload
exceeds a bound), or stream payloads row-by-row; assert the invariant at startup like the
lease guard does.

---

### P1-3 — Outbox has no retention: `published_at` rows are never purged

Nothing deletes published rows. At S1's "millions of hotels" persona the outbox grows
unboundedly (payload TEXT, multi-KiB each). A purge job/period (delete published rows older
than N days) is missing entirely; it also keeps the `idx_outbox_pending` partial index lean.

---

### P1-4 — The `failed` DLQ is a dead end: 3 retries ≈ 7 s, unconsumed, unmonitored

- Retry strategy: 3 retries, 1 s → ×2 → max 60 s = **total window ~7 s**
  (`config/packages/messenger.yaml`). A 10-second DB restart dumps the entire backlog into the
  RabbitMQ `failed` queue; no worker consumes it, no health check watches it, recovery is
  manual `messenger:failed:*`.

**Fix direction:** lengthen the window (the handler is idempotent, so longer retries are
free — e.g. `delay: 1000, max_retries: 6`, or exponential to minutes) and add a failed-queue
depth metric / note to `docs/healthchecks.md`.

> **DECISION NEEDED:** what total retry window is acceptable for Stage B (DB-only, idempotent)?
> Propose: ride out a 10-minute DB outage before DLQ (e.g. 6 retries × exponential up to
> 60 s ≈ 2+ min, or a fixed 5-minute window).

---

### P2-1 — S1 jsonl has no line-length guard; S4's 16→128 MiB window decodes-then-rejects

- `supplier-adapters-review.md` S2 ("jsonl line-length guard") was marked *planned, folded
  into Phase A* — but only S4 got `MAX_LINE_BYTES` (`Supplier4JsonlAdapter.php:62`). S1
  buffers + decodes an unbounded line before the 256 KiB contract reject fires.
- On S4, a 100 MiB line passes the adapter guard but violates the 16 MiB contract: it is fully
  buffered, then `json_decode`d (media-heavy JSON inflates 3-5×), then rejected — OOM tripwire
  risk mid-pull, and the crash loop prevents cursor progress. Quarantine needs only
  `rawBody`; the decode is wasted work.

**Fix direction:** add S1's line guard; for the 16→128 MiB window, reject-to-quarantine on
`strlen($line)` *before* `json_decode` (rawBody-only quarantine) or lower the adapter guard to
the contract cap.

---

### P2-2 — Cursor-persist failure → infinite rework with no fail-fast

`persistCursor()` swallows Redis failures with a warning
(`IngestSupplier.php:149-164`) and the pull keeps committing every page — under a Redis
outage the whole catalog is re-pulled, re-written, and re-queued on **every** run with zero
progress on the frontier. Loud-and-stop-after-first-failure (or abort the run) is more honest
than warning-per-page.

> **DECISION NEEDED:** abort the pull on the first cursor-persist failure (recommended — the
> current warning-per-page burns supplier rate-limit tokens for nothing), or keep
> log-and-continue?

---

### P2-3 — `markResolved` is more eventual than documented; Duplicate skips it

`postProcessSucceeded()` (`NormalizedHotelEventHandler.php:125-128`) runs untransacted; if it
throws, the redelivery arrives as **Duplicate** and the handler does nothing — the failure
record stays "unresolved" until the hotel's *next* update, which may never come. The docblock
admits the resolution is eventual but the mechanics make it *indefinitely* deferred for a
hot-record failure.

**Fix direction:** resolve on Duplicate too (cheap `UPDATE … WHERE resolved_at IS NULL`), or
fold the resolution into the writer transaction.

---

### P2-4 — Contract/docs nits

- `SupplierContract::for()` `default` arm silently applies small-record limits to an unknown
  supplier code (`SupplierContract.php:43-50`) — the locator guards this in practice, but the
  domain contract should throw for unknowns (fail-fast at the seam).
- `IngestionPullCommand` help text still says `s1 | s2 | s3` (`IngestionPullCommand.php:40`) —
  S4 missing.
- Load-test readiness R1 (pull lock 3600 s TTL blocks a full hour after a crash —
  `IngestionPullCommand::PULL_LOCK_TTL_SECONDS`) is documented but unapplied.
- **Duplicate class names across features:** `IngestionFeature\Domain\ContractViolation` and
  `CatalogFeature\Application\ContractViolation` — same concept, different shapes
  (`reasonCode/message` vs `kind/reason`). Rename or unify.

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
| 2 | P0-2 rejection-path standard + narrow catches | M | yes — (a)/(b)/(c) |
| 3 | P1-1 PullShape model for S4 + trailing-token accuracy | S-M | yes — (a)/(b)/(c) |
| 4 | P1-2 relay claim byte budget + startup invariant | S | no |
| 5 | P1-3 outbox purge job | S | no (pick retention period) |
| 6 | P1-4 retry window + failed-queue observability | S | yes — window length |
| 7 | P2-1 S1 line guard + S4 pre-decode reject | S | no |
| 8 | P2-2 cursor fail-fast | S | yes — abort vs continue |
| 9 | P2-3 markResolved on Duplicate | S | no |
| 10 | P2-4 unknown-supplier throw, help text, ContractViolation rename | S | no (pick rename) |
| 11 | P3-1 normalize() DRY, P3-3 fake library, P3-4 bounds unification | M | no |
| 12 | P3-5 dead import / Phase-3 scaffolding cleanup or intentional keep | S | yes — keep scaffolding? |

## Open decisions (for the owner)

1. ~~**P0-1**: quarantine unique key — `sha256` only, or `(supplier_code, supplier_hotel_id, sha256)`?~~
   **Decided & implemented: widened key.**
2. **P0-2**: rejection standard for adapter-level parse failures — (a) quarantine raw lines,
   (b) fail the page loudly, (c) monitored skip? (Recommendation: (a) + (b) for structure-level.)
3. **P1-1**: how to charge S4 sub-pages against the rate limiter — third PullShape case,
   decorator-owned sub-paging, or documented over-charging?
4. **P1-4**: acceptable total retry window before DLQ?
5. **P2-2**: abort the pull on first cursor-persist failure, or keep log-and-continue?
6. **P3-5**: keep the Phase-3 scaffolding (HotelCatalog* chain) as-is, or remove until Phase 3
   actually starts?

Suggested order once decided: **1 → 2 → 7 → 8** (the rejection path + failure modes first),
then **3 → 4 → 5 → 6** (throughput/ops), then **9 → 10 → 11 → 12** (polish).
