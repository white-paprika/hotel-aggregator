# Raw Payload Policy & Tiered Storage Plan

> Step-by-step plan, all open questions resolved (§D). Supersedes the S1
> stopgap (256 KiB marker) from `docs/tmp/supplier-adapters-review.md` and answers
> the open question there.
>
> **Status: Phase A (A1–A7) and Phase B (B1–B7) are IMPLEMENTED and committed**
> (see the 2026-11-30 and 2026-12-02 decision-log entries for deviations).
> Remaining: the follow-ups below and the sequencing decision.

## 0. Policy (decided)

1. **No silent truncation anywhere** — neither the raw snapshot (`raw_payload`)
   nor the normalized event fields (`description`, `photos`). A supplier value
   is either stored fully or **loudly rejected**: quarantined, counted, logged.
2. **Contract first.** Each supplier contract defines hard limits (record bytes,
   line bytes, field lengths, collection counts). A violation is a *supplier
   bug*, not a storage problem — the aggregator does not adapt, it surfaces.
3. **Tiered storage only for suppliers whose contract legitimately allows huge
   payloads.** S1–S3 contracts stay small (reject beyond limits); a new **S4**
   exists precisely to exercise the hot/cold split (normal snapshots inline,
   huge ones as blobs + ref).

This replaces the previous "cap at the normalization point" idea: the C4 point
becomes **validate at the normalization point** — caps become contract
violations.

---

## Phase A — Contract enforcement + quarantine for S1–S3 (removes the stopgap)

### A1. Infra: minio (S3-compatible)
- Add `minio` to `compose.yaml` + `compose.prod.yaml` (single node, dev creds,
  buckets `ingestion-quarantine` and — later — `supplier-blobs`).
- Env: `S3_ENDPOINT`, `S3_KEY`, `S3_SECRET`, `S3_REGION`.
- Rationale vs MongoDB: one object store serves BOTH quarantine and S4 blobs;
  no second database technology. (Fallback if you prefer zero new infra:
  quarantine table in Postgres — but then Phase B needs minio anyway.)

### A2. Quarantine: port + slim index + store
- `Shared` port `QuarantineStoreInterface`:
  `persist(QuarantinedRecord $record): QuarantinedRecordRef` (writes the full
  raw body as an object) and `markResolved(...)` semantics.
- Object layout: `s{1..3}/{YYYYMMDD}/{sha256}.json` — content-addressed,
  immutable, deduped.
- Slim Postgres index table `raw_quarantine` (query/reconciliation surface):
  `id, supplier_code, supplier_hotel_id, reason_code, object_key, size_bytes,
  sha256, occurred_at, resolved_at`. The blob body itself never enters Postgres.
- Minio adapter implements the port (one HTTP client class, both buckets).

### A3. Per-supplier contract
- `IngestionFeature\Domain\SupplierContract` value object per supplier:
  `max_record_bytes`, `max_line_bytes` (S1 jsonl), `max_description_chars`,
  `max_photos`, `max_photo_url_chars`, `max_rooms`, `max_room_type_name_chars`.
- Defined as constants/config per supplier (`s1`/`s2`/`s3`), validated at the
  normalization point in `IngestSupplier` (single choke point for all adapters).

### A4. Replace every silent path with reject + quarantine
- Remove `IngestSupplier::toSnapshot`'s 256 KiB marker (`_truncated`/`_preview`)
  and `logRawTruncated` — the stopgap goes away entirely.
- Remove `capDescription`/`capPhotos` truncation from `toEvent` — replaced by
  contract validation: on violation, the **record is rejected**:
  - no link row, no outbox event (nothing half-written — reject before the
    page transaction),
  - full raw line written to quarantine (object + `raw_quarantine` row),
  - metric `ingestion.quarantined` + log outcome `raw_rejected` with
    `reason_code` + `sha256`,
  - the rest of the page continues (per-record isolation stays).
- Adapter-level S2 guard folds into this: an oversized jsonl *line* is the
  same violation path (the adapter already skips malformed lines — now the
  reject path is uniform: normalize-level contract + quarantine).
- **S2 sizing**: the "record" for an XML supplier is the hotel element —
  measured as `$hotelNode->asXML()` byte length (also the exact string written
  to quarantine); field/count limits are checked on the normalized array as
  for the other suppliers.
- `onboard()` note: unchanged — `attachCanonical` still receives the link's
  payload; nothing fetches blobs on the hot path.

### A5. Tests
- Unit: contract validator matrix (each limit, boundary ±1), quarantine ref
  shape.
- Functional: oversized S1 record → `raw_quarantine` row + object exist, zero
  link/outbox/canonical rows for it; a compliant record still flows; photo/
  description violations rejected the same way.
- S2: an oversized hotel element (`asXML()` > max_record_bytes) → quarantined
  whole, the rest of the document still ingests.

### A6. Docs
- `docs/suppliers.md`: contract limits per supplier (§ rate/limits section).
- Decision-log entry: "no silent truncation" policy; stopgap superseded.

### A7. S2: streamed parse + chunked pages (not deferred — load-test-ready)

**Problem recap.** S2 is one-shot XML and today yields **one `PullPage` for the
whole document**, which breaks three ways at contract scale (tens of thousands):

1. Memory: `getContent()` string + SimpleXML DOM + the full normalized array
   exist simultaneously.
2. **Postgres bind ceiling**: the page transaction issues two multi-VALUES
   inserts (link = 8 params/row, outbox = 4 params/row) — one statement
   exceeds the 65535-parameter limit at ~8.2k hotels. Works at demo scale
   (100 seeded), hard-fails at contract scale.
3. Nothing is bounded anywhere (DOM, page array, transaction).

**Decision.** Streaming is **not deferred** (load tests are coming; the result
must be production-shaped). The old "streamed-parse upgrade" trigger is
consumed here — O1 now applies only to S1 jsonl line streaming.

**Design.**

- **Streamed pull-parse**: request with `'buffer' => false`, read via
  `$response->toStream()` + `XMLReader::fromStream()`. Iterate `read()`; for
  each `<hotel>` element take `readOuterXml()` → `simplexml_load_string()` per
  record — bounded per-record memory, no DOM, no full-body string.
- **Malformed/truncated detection**: `libxml_use_internal_errors(true)`
  (restore the previous setting afterwards); if the stream ends with a libxml
  error, throw `SupplierPullFailedException` — a partial parse must never look
  like a successful pull.
- **Chunked pages**: yield one `PullPage` per 1000 records (`nextCursor` always
  null; `persistCursor` already no-ops on null). Page transactions stay
  bounded (~12k params, far below 65535) and the page array peaks at 1000.
- **New port capability — `CatalogSourceInterface::pullShape(): PullShape`**
  (default `PerPage` in `AbstractPullAdapter`; S2 overrides `PerPull`): S2's pages
  do **not** correspond to HTTP requests, so the rate-limiter decorator's
  one-token-per-page assumption would stall the pull (S2 cadence = 1 req per
  10 min → one page per window). The shape knows its own request pattern
  (`requestsForNextPage()`: the first page always makes one request — that is
  what gates every pull) and the decorator charges **one token per request**: S2
  pays exactly **one token per pull**; S1/S3 pay per page. Documented on the
  port (a decorator must be able to distinguish "page = request" from "page =
  slice of one request").

**Tests.** Adapter unit (MockResponse + `toStream()`), decorator unit
(single-request case: N pages, exactly one token), functional via the real S2
sim at demo scale, and a large-fixture run (10k+) proving chunking under the
bind ceiling.

**O1 note.** S1 jsonl line-streaming remains deferred — per-page buffering at
1000 lines is already bounded; only S2 needed full streaming.

**Supplier2-sim side (verified): no changes required.** The sim already
streams the dump: `Response::send()` invokes the streamer callback directly
(the `ob_start` buffering lives only in `body()`, which the outcome logger
touches only for status ≥ 400), `DumpHotelsXml` echoes each hotel as it goes,
`HotelRepository::each()` is DB-side keyset pagination (batches of 1000), and
the response carries no `Content-Length` → chunked transfer. Optional
load-test hardening (not required): explicit `flush()` per hotel/batch so
`output_buffering` can never coalesce the response, and an `ob_get_level()`
assertion in `send()` so a future middleware cannot silently buffer the
"stream".

**No minio staging.** The dump is parsed **directly from the HTTP stream** —
staging it to minio first would reintroduce full-document buffering plus a
pointless hop. minio's roles stay quarantine (Phase A) and S4 snapshots
(Phase B). Trigger (decision-log): staged dated dumps become worthwhile only
if an immutable point-in-time audit copy of a historical catalog is ever
required — that is an audit-trail feature, not ingestion.

---

## Phase B — Supplier 4 (normal hot + huge tiered) and blob storage

> **Rechecked against the codebase on 2026-12-02.** The write-ahead /
> content-addressed / inert-hot-path design holds: `attachCanonical`'s
> `ON CONFLICT DO UPDATE SET` touches only `canonical_hotel_id, match_method,
> linked_at`, so the writer can never clobber a tiered row's raw fields (the
> B4 claim, verified in `DoctrineSupplierHotelLinkRepository`). Seven findings
> are folded into B1–B6 below: S4 page byte-budgeting, the zstd extension, a
> shared S3 client, the BlobStore port surface, the inline-threshold home,
> nullable-`raw_payload` ripples, and infra/config registration — plus the
> 2026-12-02 transport-divergence decision (S1 buffered / S4 streamed, B1).

### B1. `supplier4-sim` (new, hand-rolled like S1–S3)
- Same skeleton (middleware, admin, idempotency); port **8085**; own
  `supplier4` database on `supplier-db`; fixtures: ~90% normal hotels (snapshot
  ≤ 256 KiB), ~10% "rich" hotels whose raw snapshot is 5–10 MiB (embedded media
  blobs in the payload). Delivery: **jsonl** (decided — parity with S1; the
  scroll path is already exercised by S3).
- Contract: S4 **legitimately** allows large records (that is the point of S4)
  but still has a hard `max_record_bytes` (16 MiB) — above that it too is
  rejected into quarantine (same Phase A path). `SupplierContract::for('s4')`
  returns this limit (the per-supplier switch already anticipates S4).
- **Page byte-budget (recheck finding 1, implemented with sub-paging).** S1's
  adapter pages by *records* — safe only at small record sizes: 1000 × 10 MiB
  ≈ 10 GiB per page in RAM for S4-shaped records. The S4 adapter therefore
  pages by **bytes**: the sim byte-caps a response at ~64 MiB of media, and
  the adapter SPLITS one response into sub-pages of its own ~32 MiB raw-byte
  budget (an intermediate sub-page's cursor is its last row's `updated_at`;
  the final one uses `X-Next-Since`). Peak memory ≈ 2× the sub-page budget
  (raw line + decoded array per record) instead of 2× the whole response.
  O1 (jsonl line streaming) is therefore **satisfied for S4**: rich lines
  stream line-by-line, never via `getContent()`.
- **Transport divergence (decided 2026-12-02).** The sims are deliberately
  "different and not ideal" — the aggregator absorbs the divergence instead of
  the sims converging. B1 changes S1's dump to **buffered**: the sim builds
  the full page body server-side and sends `Content-Length` (the
  `X-Next-Since` logic is unchanged — it already computes from the
  materialized page). S4 keeps **chunked streaming** with no
  `Content-Length`. The ingestion then faces two transport modes for the same
  jsonl protocol:
  - **S1 adapter buffers** (`getContent()`) — a *defensible, documented*
    choice: the contract caps records small AND the sim buffers, so the page
    is bounded and its size is known up front.
  - **S4 adapter streams** line-by-line with a byte budget — the contract
    allows 16 MiB records and the stream's size is unknown; a **truncated
    stream must fail loudly** (a partial page must never look like a
    successful pull — the jsonl counterpart of S2's libxml-error rule).
  - `PullShape` stays `PerPage` for both: transport encoding (buffered vs
    chunked) is an adapter-internal axis, not a port capability. The C4 gate,
    the page transactions and the rate limiter are untouched.
- Aggregator-side registration (recheck finding 7): `rate_limiter.yaml`
  `s4_catalog` policy (per the S4 contract cadence in `suppliers.md`),
  `SUPPLIER4_BASE_URL`/`SUPPLIER4_TOKEN` in compose + `.env` + `.env.test`,
  `postgres/init` `supplier4` database, postman collection row. The adapter
  itself is registration-only: `PullShape::PerPage` fits S4 with zero changes
  and `SupplierCatalogSources` resolves it by tag.

### B2. Schema
- Migration: `supplier_hotel_links.raw_payload` becomes **nullable** `jsonb`;
  new `raw_payload_ref` `jsonb` nullable:
  `{object_key: string, size_bytes: int, sha256: string, compressed: bool}`.
- Invariant: exactly one of `raw_payload` / `raw_payload_ref` is non-null —
  enforced in-DB with a CHECK
  `(raw_payload IS NULL) <> (raw_payload_ref IS NULL)` (the plan previously
  left the enforcement mechanism unstated).
- **Ripples (recheck finding 6):** `SupplierHotelLinkState.rawPayload` becomes
  `?array` and gains `rawPayloadRef: ?RawPayloadRef`; `findState` selects both
  columns; `decodeJson(null)` returns `null` (today it returns `[]`);
  `attachCanonical(array $rawPayload)` and `onboard()` tolerate a null payload
  (the ON CONFLICT path never writes raw fields — verified).

### B3. Write path (write-ahead, idempotent, content-addressed)
- `IngestSupplier::toSnapshot` grows a tier branch: measure the wire bytes
  with the same preference as the C4 gate (`rawBody ?? json_encode(rawPayload)`).
  - ≤ 256 KiB → inline `raw_payload` (today's path);
  - > 256 KiB → `BlobStore::put(supplier-blobs, sha256(content), zstd(content))`
    **first** (content-addressed ⇒ idempotent), then the snapshot carries the
    ref; the page transaction commits the link row with the ref.
- Crash semantics: blob written but row not committed ⇒ orphan blob → GC;
  row committed but blob PUT failed ⇒ the PUT is in the retry path before the
  transaction, so the row can never reference a missing blob. The PUT is a
  pre-transaction side effect exactly where quarantine already runs
  (`filterPage`) — the existing structure absorbs it without new machinery.
- Compression: zstd on the blob (jsonb/TOAST compresses poorly; we also keep
  multi-MiB values out of Postgres WAL/backups entirely). **Recheck finding 2:
  ext-zstd is NOT in the image today (only zlib)** — add
  `install-php-extensions zstd` to the app Dockerfile, or explicitly downgrade
  to gzip. Decision: keep zstd + add the extension.
- **Recheck finding 3 — shared S3 client.** A2's "one HTTP client class, both
  buckets" was never built: `MinioQuarantineStore` constructs its own
  `SimpleS3Client` inline (path-style, lazy `ensureBucket`). Extract a small
  shared factory into `Shared/Infrastructure` (endpoint/creds/path-style/one
  `ensureBucket` helper) and use it from both stores instead of copy-pasting
  the wiring into a `MinioBlobStore`.
- **Recheck finding 4 — port surface.** Define `BlobStoreInterface` with
  `put`/`get`/`list`/`delete` up front — B5's GC needs list+delete. The
  current `QuarantineStoreInterface` only has `record()`; A2's promised
  `markResolved()` was never implemented, so the B5 quarantine-reconciliation
  job has no port to build on yet.
- **Recheck finding 5 — threshold home.** The 256 KiB inline/blobs split is a
  *storage* policy, not a supplier contract: give it an explicit home (a
  `SnapshotTierPolicy` value object), separate from `SupplierContract` — s4's
  16 MiB `max_record_bytes` is the *contract* limit, the tier split is a
  storage decision.

### B4. Read path
- Hot path never touches blobs: the writer builds canonical rows from the
  normalized event; `attachCanonical`'s INSERT value is inert for tiered rows
  (the pull already owns the link row — ON CONFLICT wins, raw fields
  untouched). **Verified 2026-12-02**: the ON CONFLICT SET list is exactly
  `canonical_hotel_id, match_method, linked_at`.
- Audit/rediff/troubleshooting: lazy `BlobStore::get(object_key)` via a small
  `RawSnapshotReader` service; `SupplierHotelLinkState` grows
  `rawPayloadRef: ?RawPayloadRef` (see the B2 ripples).

### B5. GC + reconciliation
- `ingestion:blob-gc` command: list bucket, delete objects whose sha256 is not
  referenced by any link/ref row for > N days (orphans from crashed writes) —
  built on `BlobStoreInterface::list`/`delete` (B3).
- Quarantine reconciliation (from Phase A): job retries rejected records after
  supplier fixes; on success marks `raw_quarantine.resolved_at` and optionally
  deletes the object — needs the `markResolved`/read surface added to
  `QuarantineStoreInterface` first (never implemented in Phase A).

### B6. Tests
- Unit: threshold boundary, ref shape, sha256/zstd roundtrip, tier policy
  (256 KiB boundary), byte-budgeted page composition.
- Functional: S4 page with both record classes → inline row + ref row; GC
  removes an orphan but keeps a referenced blob; quarantine rejects a > max
  record; the CHECK invariant rejects a row with both raw columns null; a
  **truncated S4 stream fails the pull loudly** (no partial page accepted)
  while S1's buffered page ingests whole.

### B7. Docs + decision-log
- `docs/suppliers.md`: S4 contract row (16 MiB record limit, jsonl
  `since`/`limit`, rate-limit cadence, port 8085) + the S1 dump transport
  change (buffered response with `Content-Length` — the divergence the
  ingestion absorbs).
- Decision-log: tiered-storage design (content addressing, write-ahead, GC)
  plus the recheck adjustments (zstd extension, shared S3 client,
  byte-budgeted pages) and the transport-divergence decision.

## Sequencing note (2026-12-02)

Two documents claim a "next phase": this plan's Phase B (S4 + blobs) and
`docs/build-plan.md`'s Phase 3 (Search + cache + SQL — named the next
milestone in AGENTS.md). Nothing in B blocks search and vice versa; the order
is a product call. Recommended: **Phase 3 (search) first** — it is the
product-facing milestone — with B scheduled after; alternatively B first if
the load-test story (huge payloads) must be production-shaped before search
reads the canonical store at scale. Record the decision here when made.
**Resolution (2026-12-02): Phase B shipped first** — the tiered-storage and
transport-divergence work was the active workstream; Phase 3 (search) remains
the next milestone.

## Follow-ups (documented, deliberately not implemented)

1. **S4 booking/offers/cancellation endpoints.** The S4 sim is ingestion-only.
   Before S4 can join the booking saga (build-plan Phase 5), it needs its
   booking surface: offers (S4 is jsonl-parity with S1, which has
   `POST /api/offers`), a booking endpoint and a cancellation shape — decide
   then whether S4 mirrors S1's synchronous model or adds a fourth async
   variant. `docs/suppliers.md` §6 marks these "none yet (follow-up)".
2. **Quarantine reconciliation job** (from B5's second bullet). Retrying
   rejected records after a supplier fix needs `markResolved`/read surface on
   `QuarantineStoreInterface` (A2 promised it; Phase A shipped only
   `record()`). Schedule alongside the first real supplier-bug drill.

---

## C. Adjusted pending items (replacing the old O1/S1/S2 statuses)

| Old item | New status |
|---|---|
| S1 (256 KiB marker stopgap) | **superseded** — removed in A4; replaced by contract + quarantine |
| S2 (jsonl line guard) | **folded into Phase A** (A3/A4 — max line bytes is part of the contract) |
| O1 (S1 jsonl line streaming) | **N/A by design** — B1 makes S1's dump buffered (`Content-Length`), so the adapter's `getContent()` becomes the explicit bounded choice; S4 line streaming is **required** (byte-budgeted pages, no `getContent()`, truncation fails loudly) |
| L4 (DB role split) | unchanged, still an open trigger |
| Event caps (`capDescription`/`capPhotos`) | **removed in A4** — same reject policy as raw payload ("including events?" → yes) |

## D. Open questions — RESOLVED (2026-11-30)

1. Quarantine store: **minio** (doubles as the S4 blob store). ✓
2. Reject granularity: **whole record** — simplest, matches "supplier bug". ✓
3. S4 delivery mode: **jsonl** (parity with S1; the scroll path is already
   exercised by S3). ✓
4. Inline threshold: **256 KiB** (kept). ✓
5. Implementation order: **Phase A fully first, then Phase B** — nothing of B
   starts until A5/A6 (tests + docs) is green and committed. ✓

Consequences baked into the plan:
- Phase A is the immediate next workstream (A1→A6 in order); Phase B items are
  explicitly blocked on A being committed.
- B1 (S4 sim) is a jsonl dump supplier, not scroll.
- No Postgres-only quarantine fallback — minio is the quarantine and blob
  backend; the `raw_quarantine` table stays an index only.
