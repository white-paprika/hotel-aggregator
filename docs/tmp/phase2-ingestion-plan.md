# Phase 2 — Ingestion + canonical layer (plan)

> Status: **implemented & verified** (2026-11-22) — all review findings applied; live verification
> passed (S1/S2/S3 → canonical, 300 links all with FK, inbox=300, queue drained, room-type grouping
> resolves). The rationale behind every decision lives in `phase2-review-findings.md` (kept as the
> decision-log for design reviews and interviews) and the timestamped `decision-log.md`. Implements
> FR-4 (ingestion) and FR-6 (matching) of `docs/aggregator-requirements.md`; follows Phase 1
> (`phase1-skeleton-plan.md`).

## 1. Goal & exit criteria

Pull the three supplier catalogs (jsonl / xml / scroll) into **one normalized event stream**,
queue it through Postgres, and write the **canonical model** (golden record + provenance bridge)
so the search API (Phase 3) never sees supplier vocabulary.

**Exit criteria:**
1. S1, S2 and S3 catalogs all land in `canonical_hotels` + links.
2. Redelivering the same normalized event does **not** double-write.
3. Room-type grouping (`one canonical group → several supplier offers`) resolves via the
   declared vocabulary in `supplier_room_type_links`.

## 2. Design principles (validated against the service-design notes)

- **Single normalization point** — all format diversity ends at the adapters; one `NormalizedHotelEvent`
  flows downstream. A new supplier = a new adapter, nothing right of the queue changes.
- **ACL** — supplier vocabulary, field names, and error codes stop at the adapter (their
  `CAPTURED` never appears in our code, notes 01-step 3).
- **Small messages** — the event carries `supplier_hotel_id` + the *normalized* fields, not the raw
  snapshot and never a secret (notes 04-step 10). The raw snapshot lives in
  `supplier_hotel_links.raw_payload`, written **at pull time**.
- **Doctrine transport as the outbox** — the pull's link-upsert and the queue insert commit in one
  transaction on the same connection; no dual-write, no relay (notes 04-step 2; build-plan transport
  note).
- **Broker owns backoff** — no retry loop in the HTTP client, no `usleep` in the consumer; the pull
  (a dedicated CLI process) is the only place allowed to wait — it pauses between pages under the
  shared rate limiter, the consumer never sleeps (notes 00-step 10, 03-step 9).
- **Single writer of canonical data** — `CanonicalHotelWriter` is the only writer of
  `canonical_hotels`, `supplier_hotel_links.canonical_hotel_id`, and the inbox.
- **Versioned contract** — the event carries `schema_version` from day one; deploy the reader of both
  versions before the writer of a new one (notes 01-step 12, 04-step 10).
- **No fuzzy for room types** — suppliers declare their room-type vocabulary before integration; it
  is data, not inference (see §6).

## 3. The supplier surface & the adapter contract

| | S1 (jsonl) | S2 (xml) | S3 (scroll) |
|---|---|---|---|
| Pull | `GET /dump/hotels.jsonl?since&limit` + `X-Next-Since` | `GET /dump/hotels.xml` (full snapshot) | `GET /api/hotels?cursor&limit` → `next_cursor` |
| Paging | incremental cursor on `updated_at` | none (stream, full replace) | token `cursor` |
| Prices | **none in dump** | in room types (`price_per_night`) | in room types |
| Rooms | specific rooms (`supplier_room_id`, photos) | room types only (`rooms_count`) | room types only |
| Freshness | `updated_at` | `generated_at` (root attr) | none (live) |
| Catalog rate limit | 1 rps | 1 / 10 min (`Retry-After: 600`) | 5 rps |

### 3.1 Rate limits: respected, not recovered from

- Each adapter throttles **pre-emptively** to the supplier's catalog cadence (S1 1 rps, S3 5 rps),
  through a **shared rate limiter** (`symfony/rate-limiter` + `RedisStore`, one key per supplier:
  `rate_limit:s1` / `:s2` / `:s3`). The limiter is a **decorator around the `CatalogSource` port**
  (notes 01-step 10: the adapter stays pure translation; cross-cutting concerns wrap the port),
  and its state is shared by default — no "local is fine as long as…" conditional. Future breaker
  state will use the same Redis pattern (Phase 4).
- `429` + `Retry-After` is a **retryable signal**: parse the header, wait **at least** that long,
  resume. Our own pause may only be longer, never shorter (notes 03-step 3).
- S2's `Retry-After: 600` means the correct response is *"schedule the next pull ≥10 min out"*,
  not blocking the batch for 10 minutes.
- A `429` is an expected throttle, never a crash and never a `5xx` in our logs.

### 3.2 Timeouts: explicit budgets, never the client default

Each supplier gets a **scoped HttpClient** (`s1.client` / `s2.client` / `s3.client`) with explicit
budgets — Symfony's `timeout` (idle gap) and `max_duration` (whole call), sized from the supplier
contract, **not** PHP's 60s `default_socket_timeout` (notes 00-step 11). A dead host must release the
pull quickly. **No `RetryableHttpClient`**: one message/page fetch is one HTTP attempt; a page-fetch
failure aborts the pull and the whole pull is re-run (the broker-of-the-batch is "run the command
again"), so client-level retries would only multiply calls (notes 00-step 15).

### 3.3 Response validation: hollow success is a contract error

The adapter checks transport and meaning separately (notes 02-step 8):

- status code, then the body against the expected shape (required fields),
- an **empty/hollow `2xx` is a contract error**, not success,
- **unknown fields are tolerated** (ignore, don't reject — future-proofing),
- a **malformed record inside a dump page** is counted, logged with `supplier_id`, and **skipped**
  (a dump must not abort on one bad line); a malformed **scroll page** (whole-page shape) is a
  contract error → retry the page / abort the pull per policy.

### 3.4 Cursor gotchas

- S1 cursor is a **single-column keyset** (`WHERE updated_at > :since`, no id tiebreaker). Rows
  sharing the cutoff second can be skipped → use **`X-Next-Since − 1s` overlap** + dedupe by id:
  1. overlap ⇒ duplicate events — safe only because of the `message_id` inbox + upsert-by-PK;
  2. non-terminating when a same-second group exceeds the page `limit` (`mutate_dump` stamps ~5% of
     rows to `now`) — guard on a non-advancing `X-Next-Since` and reconcile the tail via the
     **point-lookup channel** (`GET /api/hotels/{id}`). The genuine fix (composite
     `(updated_at, id)` cursor) is a supplier-contract limitation — documented, not papered over.
- S2 dump is a **streamed full snapshot** — never buffered whole; upsert-by-id makes it idempotent.
- S3 scroll **follows `next_cursor` until `null`**; it's the live source.
- All money is **decimal strings**; coords/instants are strings; never `float` (notes 05-step 8).

### 3.5 Declared room-type vocabulary (ground truth from the sims' fixtures)

| canonical | S1 | S2 | S3 |
|---|---|---|---|
| `standard` | Standard Double | Standard Twin | Classic Room |
| `superior` | Superior Twin | Superior King | Executive Room |
| `deluxe` | Deluxe King | Deluxe Suite | Junior Suite |
| `family` | Family Suite | Family Room | Presidential Suite |

→ the supplier-declared 4×3 vocabulary, persisted in `supplier_room_type_links` (seeded in v1 from
the sim fixtures; real suppliers provide it at onboarding).

## 4. The normalized event contract

One event per supplier hotel. **Small message**: identifiers + normalized fields only — the raw
snapshot lives in `supplier_hotel_links.raw_payload` (§5), written by the pull in the same
transaction (§7.2). No secrets, no raw JSON on the queue (notes 04-step 10, 06-step 1).

```
NormalizedHotelEvent
├── message_id        : string (UUIDv7)   — correlation id + inbox key for exactly-once
├── schema_version    : int               — the message contract version (notes 04-step 10)
├── supplier_code     : "s1" | "s2" | "s3"
├── supplier_hotel_id : string (e.g. "S1-H-000001")
├── updated_at        : ISO-8601 UTC      — last-write-wins key (S3 synthesizes it from the scroll)
├── name, city, address
├── latitude, longitude          : decimal strings
├── star_rating                  : int 1..5
├── description, check_in_time, check_out_time : nullable (S2/S3 omit)
├── photos                       : string[] (S1 only)
├── amenities                    : string[] (nullable)
└── rooms[]                      : room-type entries (capacity, rooms_count?, price_per_night?,
                                   supplier_room_id?) — no separate NormalizedRoomEvent this iteration
```

> **Why UUIDv7 (not v4):** time-ordered ids give B-tree-friendly insert locality on the unique index
> and make the inbox temporally scannable. Generated via `symfony/uid`'s `Uuid::v7()` (added in
> Phase 2).
>
> **Why `schema_version` now:** messages outlive deploys. New consumer must read both versions
> before the new producer ships; a required new field otherwise turns the queue tail into poison
> (notes 04-step 10).

## 5. Canonical schema (DDL) + write ownership

Direct from `aggregator-requirements.md` (kept verbatim where possible).

```
canonical_hotels
  id BIGSERIAL PK
  name VARCHAR(255) NOT NULL
  city VARCHAR(255) NOT NULL          -- INDEX (GET /hotels?city=)
  address VARCHAR(255)
  normalized_address VARCHAR(255)     -- lowercased/trimmed address for future fuzzy match
  latitude VARCHAR(20), longitude VARCHAR(20)
  star_rating SMALLINT NOT NULL
  description TEXT NULL
  check_in_time VARCHAR(5) NULL, check_out_time VARCHAR(5) NULL
  photos JSONB NOT NULL DEFAULT '[]'
  primary_supplier_code VARCHAR(8)    -- supplier that "owns" this golden record (v1: auto-onboard source)
  updated_at TIMESTAMPTZ NOT NULL

supplier_hotel_links
  supplier_code VARCHAR(8), supplier_hotel_id VARCHAR(64)  -- composite PK
  canonical_hotel_id BIGINT FK → canonical_hotels.id (ON DELETE RESTRICT)
  match_method VARCHAR(16) NOT NULL    -- auto | seed | fuzzy | manual_override
  confidence_score NUMERIC(3,2) NOT NULL DEFAULT 1.0
  is_locked BOOLEAN NOT NULL DEFAULT false
  raw_payload JSONB NOT NULL           -- last-seen supplier snapshot, incl. rooms/types;
                                       -- doubles as the re-ingestion diff source
  linked_at TIMESTAMPTZ NOT NULL
  -- INDEX (canonical_hotel_id)

canonical_room_types
  id BIGSERIAL PK
  name VARCHAR(64) UNIQUE NOT NULL     -- fixed vocab: standard|superior|deluxe|family

supplier_room_type_links              -- permanent: supplier-declared vocabulary, no fuzzy
  supplier_code VARCHAR(8), supplier_room_type_name VARCHAR(64)  -- composite PK
  canonical_room_type_id BIGINT FK → canonical_room_types.id

ingestion_inbox                       -- dedupe inbox: at-least-once → exactly-once
  message_id UUID PRIMARY KEY         -- the event's UUIDv7
  consumed_at TIMESTAMPTZ NOT NULL DEFAULT now()
```

- **No `supplier_rooms` table** — specific rooms (S1) and types (S2/S3) live in `raw_payload`.
- **`supplier_room_type_links` is permanent** — it is where each supplier's declared room-type
  vocabulary lives, populated at onboarding. Declarative only: no fuzzy, no `confidence`/`is_locked`
  seams (§6).
- **Write ownership by stage** — `IngestionFeature` (pull) writes `supplier_hotel_links.raw_payload`
  (the staging snapshot) and the queue; `CanonicalHotelWriter` (consumer) writes `canonical_hotels`,
  the link's `canonical_hotel_id` + `match_*`, and the inbox — one transaction. This mirrors the
  build-plan ownership table (Ingestion owns raw, Aggregator owns canonical); the granularity is
  per-column, not always per-table.
- `canonical_room_types` + `supplier_room_type_links` are seeded (migration), read-only at runtime.

## 6. Matching (FR-6) — deterministic v1; fuzzy-ready for hotels only

- **`RoomTypeMatcher` port** (permanent) → a deterministic lookup over the supplier-declared
  vocabulary stored in `supplier_room_type_links`. **Never fuzzy** — room types are agreed upfront
  with each supplier and stored as data, not inferred.
- **`HotelMatcher` port** (permanent) → deterministic implementation:
  - v1 = **1:1 auto-onboard**: look up `(supplier_code, supplier_hotel_id)`; if absent, create a new
    `canonical_hotels` row and a link with `match_method='auto'`, `confidence=1.0`.
  - A **small manual seed** links a couple of same-city hotels across suppliers
    (`match_method='seed'`) to demo the bridge merging one physical hotel into two offers.
  - Fuzzy identity matching is a **v2 offline job** (`FuzzyHotelMatcher` behind the same port,
    writing `confidence < 1.0` and respecting `is_locked`). The hotel-link schema already carries
    the seams.

**Room-type vocabulary (agreed).** `supplier_room_type_links` is **permanent** — the store of each
supplier's declared vocabulary, populated from the onboarding contract before integration. It is
declarative data, never computed and never fuzzy. The `RoomTypeMatcher` reads it through its port;
nothing else queries the table directly.

Contrast: `supplier_hotel_links` is the **provenance/identity bridge** (golden record ↔ supplier
hotel) — it carries `raw_payload`, `match_method`, `confidence_score`, `is_locked`, and is
*fuzzy-ready* for the v2 `FuzzyHotelMatcher`. Room-type links are deliberately simpler: a fixed
vocabulary agreed upfront needs a lookup table, not a matching pipeline.

## 7. Write pipeline, delivery & idempotency

### 7.1 The two stages

```
STAGE A — pull (IngestionFeature, `ingestion:pull {supplier}`)
  adapter streams supplier pages ─► per hotel, ONE transaction:
      upsert supplier_hotel_links (raw_payload snapshot, match_method='auto', confidence=1.0)
      + dispatch NormalizedHotelEvent (small message) → messenger_messages row
  └─ commit (both rows atomic: Doctrine transport = outbox, notes 04-step 2)

STAGE B — consume (CatalogFeature handler, `messenger:consume ingestion`)
  read event ─► dedupe gate ─► match ─► upsert canonical + link FK + inbox ─► commit (1 tx)
```

The raw snapshot is written **once, at pull time** (it is also the re-ingestion diff source:
a later pull can compare `raw_payload`'s `updated_at` and skip unchanged hotels — future
optimization, last-write-wins already makes the extra event a no-op). The event stays small and the
handler writes canonical from the **event's normalized fields** + the **link row's raw payload**
(provenance), not from a stale snapshot re-read.

### 7.2 Stage A atomicity (why there is no dual-write)

The pull's link-upsert and the event dispatch happen on the **same doctrine connection inside one
transaction** — inserting into `messenger_messages` there *is* the outbox pattern (the table is the
queue). A crash between "link written" and "event enqueued" cannot exist: both commit together
(notes 04-step 2: *"with the Doctrine transport, the message table itself is the outbox"*). A crash
mid-stream simply leaves later pages un-enqueued, and the pull command is re-runnable.

### 7.3 Stage B transaction & the dedupe gate

One transaction inside the handler:

1. `INSERT INTO ingestion_inbox (message_id)` — unique violation ⇒ already processed ⇒ ack, return.
2. Resolve canonical ids: `RoomTypeMatcher` (declared vocab) + `HotelMatcher` (1:1 auto-onboard).
3. Upsert `canonical_hotels` (`INSERT … ON CONFLICT DO UPDATE`), keyed via the link.
4. Update `supplier_hotel_links` (FK + `match_*`), raw_payload already present from the pull.
5. Commit.

The inbox row and the canonical writes commit **together**: a crash mid-transaction rolls both back
and the message is redelivered. The inbox is the observable proof of exactly-once; the
upsert-by-natural-key is the backstop (notes 04-step 3: inbox + partner key as two layers — here the
"partner" side is a GET pull, which is safe and needs no key; the inbox alone closes the broker
side).

### 7.4 Last-write-wins against out-of-order events

Events for the same hotel can arrive out of order (S1 re-ingest, S2 full refresh, concurrent pulls).
The canonical upsert must be **one atomic statement** — not read-then-write, or two concurrent
workers both read stale and both write:

```sql
INSERT INTO canonical_hotels (…) VALUES (…)
ON CONFLICT (id) DO UPDATE SET …
WHERE excluded.updated_at > canonical_hotels.updated_at;
```

The `WHERE` inside `ON CONFLICT` is evaluated atomically against the stored row, so the newest
`updated_at` wins regardless of interleaving. S1/S2 carry `updated_at`; S3 synthesizes one from the
scroll (no freshness flag of its own).

### 7.5 Retry policy, poison messages, failure transport

The queue owns backoff; the handler only throws (notes 00-step 14, 03-step 9):

| Class | Example | Fate |
|---|---|---|
| Transient | DB lock timeout / deadlock, connection blip | retry via Messenger retry strategy (cap: 3 attempts, multiplier 2, jitter), then `failed` |
| Domain / data | `InvalidCanonicalHotelDataException` (e.g. star rating out of range) | **recorded in `ingestion_failures`** (reason + ids) + ack — terminal, never retried, never in `failed` |
| Poison body | undecodable/corrupted body, unknown type | **quarantined in `poisoned_messages`** + ack via `PoisonTolerantSerializer` → `PoisonMessage`; worker keeps looping |
| Contract (at adapter) | hollow `2xx`, malformed scroll page | handled in Stage A (§3.3), never reaches the consumer |

- A `failure_transport` (`failed`, Doctrine, its own queue) receives only messages that exhausted
  the attempt cap — **everything in `failed` is transient by construction**, so
  `messenger:failed:retry` can never touch a terminal failure. The queue separation is the
  recoverable/unrecoverable classification; no exception markers, stamps, or replay guards needed.
- No `RetryableHttpClient` in adapters and no `usleep` in the consumer. The consumer is DB-only
  (fast), so the default prefetch is fine — noted for Phase 4, where outbound-HTTP handlers will
  want prefetch 1 and per-partner transports (notes 03-step 11).

### 7.6 Concurrency — Stage A ∥ Stage B, and shared state by default

Stage A and B run concurrently by design: they share no memory, only the DB, and the queue is the
coordination point (producers `INSERT`, consumers claim with `FOR UPDATE SKIP LOCKED`).

- **Concurrent pulls of different suppliers** — safe (independent rate limits, independent events).
- **Concurrent pulls of the same supplier** — guarded by a **per-supplier lock**
  (`symfony/lock` + `RedisStore`, key `pull:{supplier_code}`), so one pull doesn't double-enqueue
  and thrash the rate limit.
- **Limiter and lock live in Redis from day one** (notes 03-step 5: *"a counter in one process
  does not hold the global limit"*). It is strictly unnecessary today (the pull is a single CLI
  process), but shared-by-default costs one Redis round-trip per page and removes the entire
  "local is fine as long as…" conditional — when Scheduler + worker replicas arrive, nothing moves.
  Honest degradation note: the pull now depends on our own Redis; if Redis is down, the pull fails
  fast and is re-run (Redis is core infra here — cache in Phase 3, idempotency in Phase 5).
- **Concurrent consumers, same hotel** — the unique `message_id` makes the dedupe gate race-safe
  (one wins the `INSERT`, the other hits the violation), and the atomic `ON CONFLICT … WHERE newer`
  makes out-of-order writes converge (§7.4).

### 7.7 Backpressure (honest status)

The queue is a finite buffer; the pull is the only producer and the consumer is DB-bound, so the
pipeline is naturally balanced for Phase 2. We **watch** depth and oldest-message age via
`messenger:stats` + the failure-queue depth (notes 03-step 12, 07-step 5). Shedding intake is not
needed (ingestion is batch, not user-facing), but the metrics are in place for the day a "millions
of hotels" S1 pull would otherwise enqueue faster than the consumer drains.

### 7.8 Failure matrix

| Failure | Effect | Recovery |
|---|---|---|
| Crash after commit, before ack | message redelivered | dedupe gate → no-op |
| Crash mid-transaction (steps 2–4) | rollback, incl. inbox row | redelivery → full reprocess |
| Pull crashes mid-stream | later pages un-enqueued | re-run `ingestion:pull` |
| Page fetch fails (timeout/429/5xx) | pull aborts | re-run (per-supplier backoff) |
| Malformed record in a dump page | counted, skipped, logged | next pull / point-lookup |
| Stale event (`updated_at` older) | upsert skipped | newer event wins |
| Duplicate `message_id` | unique violation | ack, no-op |
| Domain/data (`InvalidCanonicalHotelDataException`) | recorded in `ingestion_failures` + log (`invalid_data`) + ack, no retry | fix supplier data / re-pull |
| Poison body (undecodable) | `PoisonTolerantSerializer` quarantines it (`poisoned_messages`) + `PoisonMessage` acked, worker continues | re-pull |
| Retry cap exhausted (transient) | message → `failed` transport | manual replay after fix |

## 8. Runtime mapping

### 8.1 The two runtimes, physically (updated 2026-11-22: RabbitMQ, Variant B)

One image (`app/`), three containers, four *kinds* of process:

| Runtime | Container | Process(es) | Phase 2 role |
|---|---|---|---|
| `aggregator` | web | FrankenPHP worker mode (PID 1) | interactive: `/health` (later search/booking) |
| `aggregator-worker` | worker | `messenger:consume ingestion` (AMQP, `canonical` queue) | batch: canonical write (Stage B) |
| `supplier-ingestion` | worker | `ingestion:relay` (resident: outbox → RabbitMQ) | batch: publish (Stage A → broker) |
| `supplier-ingestion` | worker (same container) | `ingestion:pull {supplier}` (one-shot, ad-hoc) | batch: pull + enqueue (Stage A) |

The pull is not a third container: `docker compose run --rm supplier-ingestion php bin/console
ingestion:pull supplier1` — a temporary second instance of the same image (not a second process
in the relay's container). It streams pages, writes raw snapshot + outbox row (one transaction),
and exits. The relay then moves outbox rows to the broker; nothing in Stage B depends on *when*
the pull ran, only that the events reach the queue.

### 8.2 Why the consumer lives in the ingestion worker

The split follows the four boundary axes (design-framework §5):

| Axis | `aggregator` (web) | `supplier-ingestion` (worker) |
|---|---|---|
| Direction | outbound interactive (later gateway, search, booking) | inbound batch (pull → normalize → canonical) |
| Latency budget | milliseconds (p99 < 300 ms) | minutes (batch, no user waiting) |
| Scaling | web fleet by request load | consumer replicas by queue depth |
| Failure handling | breaker + deadline + stale fallback | retry + backoff + re-run |

The canonical write is batch — not on a user-request path in Phase 2 — so it belongs with the batch
runtime. Co-locating with the web process would mix two latency/retry regimes and couple web scaling
to consumer scaling.

**Bulkhead (honest justification):** the notes demand a queue per external API when the consumer
makes partner HTTP (a slow partner blocks the queue for others). Here Stage B is **DB-only** — no
partner call — so one homogeneous `ingestion` queue is correct; partner isolation lives entirely on
the pull side (per-supplier command + throttle + lock). If Stage B ever calls a supplier (it should
not), that is the trigger to split transports per supplier. The shape of that split — per-API
`queue_name` transports + consumer pools + retry/failure config, and why it needs no extra outbox
tables — is laid out in `phase2-review-findings.md` §7.1.

### 8.3 Why not run the consumer inside `aggregator`

Two long-lived processes in one container need a supervisor and split signal handling; FrankenPHP
worker mode is designed to be PID 1. It would also tie consumer scaling to web scaling, and it buys
nothing: single-writer-of-canonical is enforced in *code* (`CanonicalHotelWriter`), not by container
topology — the handler is `CatalogFeature` code executed by the ingestion worker, which is fine in a
monolith.

### 8.4 The extraction trigger

This mapping leans on Postgres-as-queue ⇔ shared `app-db`. Separate databases or independent
horizontal scaling of the runtimes is the trigger for a real broker (Redis Streams / RabbitMQ) +
outbox relay; Messenger abstracts the transport, so it's a config change, not a rewrite.
**Decided to stay on Doctrine** (2026-11-22, see `decision-log.md`): per-API bulkheads, retry
backoff, delays, and dead-letters are all satisfiable with `queue_name`/`retry_strategy`/
`available_at`, and RabbitMQ would force an outbox+relay without removing any existing complexity.

### 8.5 Scheduling the pull ("fresh data every N minutes")

"One-shot" describes what Stage A *does* (a bounded batch), not how often it runs. Intervals are a
scheduling concern: **schedule the one-shot command** — cron, or Symfony Scheduler (`#[AsSchedule]`
+ per-supplier `CronExpressionTrigger`s, overlap lock, Messenger retries). The Stage A code is
identical in all three: a trigger swap, not a re-architecture. Phase 2 uses the manual command;
the Scheduler is added later (§14). Per-supplier cadence differs: S1 dump ~1 rps (frequent ok),
**S2 dump 1/10 min** (must throttle), S3 scroll 5 rps.

## 9. Module layout (delta from Phase 1)

```
src/IngestionFeature/
  API/Service/CatalogSourceInterface.php          # port: pull(supplier) → iterable of NormalizedHotel
  Domain/NormalizedHotel.php                       # the normalized record (pure, versioned fields)
  Application/IngestSupplier.php                   # use case: adapter → link-upsert + event dispatch (1 tx)
  Application/Command/IngestionPullCommand.php     # bin/console ingestion:pull {supplier}
  Infrastructure/RateLimiter/SupplierRateLimitDecorator.php  # port decorator: symfony/rate-limiter
                                                   #   + RedisStore, key per supplier (§3.1, §7.6)
  Infrastructure/Adapter/Supplier1JsonlAdapter.php # Strategy+Adapter+ACL: translation, validation,
  Infrastructure/Adapter/Supplier2XmlAdapter.php   #   error mapping; scoped client injected
  Infrastructure/Adapter/Supplier3ScrollAdapter.php
  Infrastructure/Message/NormalizedHotelEvent.php  # the messenger message (id + normalized fields + version)

src/CatalogFeature/
  Domain/Port/HotelMatcher.php, RoomTypeMatcher.php
  Domain/Entity/CanonicalHotel.php, CanonicalRoomType.php
  Domain/Repository/CanonicalHotelRepositoryInterface.php, ...
  Application/CanonicalHotelWriter.php             # the use case the handler calls
  Application/MessageHandler/NormalizedHotelEventHandler.php
  Infrastructure/Persistence/Doctrine/...          # entities + repos + deterministic matcher impls

src/Shared/...                                     # Uuid (v7), Clock, Money (decimal string) as needed
```

Notes:
- `CatalogSourceInterface` gets its real shape (an iterable `pull()`); the adapters are the
  anti-corruption layer — supplier JSON/errors stop there.
- `messenger.yaml`: route `NormalizedHotelEvent → ingestion`, add `failure_transport` (`failed`),
  and a retry strategy on the `ingestion` transport.
- `HttpClient`: three scoped clients (`s1.client`, `s2.client`, `s3.client`) with per-supplier
  base URIs, timeouts, and tokens from env (secrets never in the event or a log, notes 06-step 1).
- `symfony/uid` added for `Uuid::v7()`; `symfony/rate-limiter` + `symfony/lock` added for the shared
  limiter and the per-supplier pull lock (both on Redis — notes 08-step 3). `symfony/clock` for time.
- Monolog: add an `integration` channel (structured `supplier_id` / `message_id` / `outcome` logs,
  notes 07-step 4).

**Implementation notes (corrections discovered while building, applied):**
1. The event lives in `CatalogFeature/API/Event/NormalizedHotelEvent.php` — it is the **catalog's
   inbound contract**, so IngestionFeature depends on CatalogFeature's API, not the other way around
   (the plan draft had it in `IngestionFeature/Infrastructure/Message`, which would invert the
   dependency direction).
2. The port is **page-based**: `pull(): iterable<list<NormalizedHotel>>` — one yield = one fetched
   supplier page. That is what makes the rate-limit decorator correct: it consumes exactly one token
   per *page fetch*, not per hotel.
3. The inbox gate is `INSERT … ON CONFLICT DO NOTHING` + affected-row check (atomic **without
   aborting** the surrounding transaction — a caught unique-violation would poison the tx in
   Postgres).
4. S3 uses the `updated_at` the scroll provides (the contract has it); no synthesis needed.
5. The S2 XML adapter buffers the document (fine at sim scale); the chunked/streamed parse is the
   documented upgrade path for real S2 scale.

## 10. Observability

- **Correlation id = `message_id`** — one UUIDv7 ties the pull log line → the queue row → the
  consume log line → the canonical write (notes 07-step 1).
- **Structured logs** on the `integration` channel: `supplier_id`, `message_id`, `outcome`
  (ok / contract_error / transient / poison), `attempt` (from `RedeliveryStamp`). No raw payloads
  and no tokens in logs (notes 07-step 4, 06-step 7).
- **Queue metrics**: depth and oldest-message age per transport (`messenger:stats`), failure-queue
  depth, poison counter — these are the ingestion equivalents of the notes' lag/error-budget alerts.
- **Per-supplier attribution**: every adapter outcome carries `supplier_id` (already the project
  convention from the sims; NFR-6).

## 11. Migrations & seed

- **Schema migration** — Doctrine entities + `doctrine:migrations:diff` → one migration for the five
  tables + indexes. (Also switches `messenger.yaml`'s `auto_setup=1` to the real migration for
  `messenger_messages`/`failed`.)
- **Seed** — `canonical_room_types` (4 rows) + `supplier_room_type_links` (12 rows) + the demo
  cross-supplier hotel seed, as a deterministic migration (versioned, re-runnable). Auto-onboard
  (1:1) needs no seed.

## 12. Testing strategy

| Suite | What | Infra |
|---|---|---|
| unit | domain + adapters against **golden fixtures** (jsonl page, xml dump page, scroll page, hollow `200`, malformed line, `429`+`Retry-After`, cursor boundary); matchers on an in-memory link store; limiter timing with `MockClock` + in-memory rate-limiter storage | none |
| functional | end-to-end: pull (or dispatch crafted events) → run the handler → assert canonical rows; retry policy (transient → redelivered, poison → acked once) | Postgres (app-db, in Docker) |
| idempotency | dispatch the same `message_id` twice → 1 canonical row, 1 link, 1 inbox row | Postgres |

- Golden files = the "contract fixtures" of notes 02-step 11 / 09-step 3, incl. the hollow-`200`
  ban and the malformed-record policy.
- Adapters are tested on `MockHttpClient` — no network, no live sim in unit tests.
- A two-worker race test (notes 09-step 5) is deferred to Phase 6 (needs 2 real consumers + Postgres
  + shared Redis); the dedupe gate's unique index is asserted via the double-dispatch test meanwhile.
- Time in cursor/updated_at tests comes from `Clock`/`MockClock`, never `sleep`.

## 13. Verification (maps 1:1 to exit criteria)

1. `docker compose up` → seed each sim → `ingestion:pull supplier{1,2,3}` → `messenger:consume`
   drains → `canonical_hotels` has rows for all three `supplier_code`s; `supplier_hotel_links` has
   one raw snapshot per supplier hotel.
2. Dispatch the same `message_id` twice → row counts unchanged (inbox + upsert).
3. Room-type links resolve `Standard Double` / `Standard Twin` / `Classic Room` → `standard` — one
   canonical group, three supplier offers (Phase 3 grouping input).

## 14. Decisions (resolved)

1. **Runtime mapping** — canonical consumer in `supplier-ingestion` (batch); `aggregator` web-only.
2. **Event granularity** — single `NormalizedHotelEvent`; no `NormalizedRoomEvent` this iteration.
3. **Idempotency** — explicit `message_id` inbox table (`ingestion_inbox`, unique UUIDv7 PK), same
   transaction as the canonical write.
4. **Pull trigger** — manual `ingestion:pull` for Phase 2; Symfony Scheduler later.
5. **Raw snapshot location** — written by the pull into `supplier_hotel_links.raw_payload` (small
   event on the queue); replaces the earlier "event carries raw" idea (queue bloat + divergence
   from the transport note).
6. **Retry & terminal failures** — Messenger retry strategy with a cap + `failure_transport` for
   *transient* failures only. Terminal failures never enter `failed`: domain/data is recorded in
   `ingestion_failures` (reason + ids) and undecodable bodies are quarantined in
   `poisoned_messages`. The queue separation is the recoverable/unrecoverable classification.
7. **Rate limiter & lock state** — shared in Redis from day one (`symfony/rate-limiter` /
   `symfony/lock` + `RedisStore`, per-supplier keys); not "local until we scale". Breakers
   (Phase 4) will use the same Redis pattern.

## 15. Phase 1 skeleton — honest review & queued corrections

Re-reviewing `app/` as built in Phase 1 against the same notes:

1. **Empty marker interfaces are dead code** — `Gateway\Port\SupplierClient`,
   `Gateway\Port\CancellationClient`, `BookingFeature\API\Service\BookingServiceInterface` have no
   methods. The notes prescribe **narrow per-operation ports** (`submit` / `status` / `cancel`,
   notes 01-step 8) defined when the feature lands. **Queued:** delete the markers now; define the
   narrow ports in Phase 4/5 with real signatures.
2. **`RoomTypeDto`** is an unused placeholder — delete or defer to Phase 3 (FR-2).
3. **`JsonProblemSubscriber` leaks raw messages in `detail`** — fine for dev, but prod should return
   our own sentence, not internal exception text (notes 06-step 7). **Queued:** redact `detail` in
   prod env.
4. **No `integration` log channel yet** — added in this phase (§10).
5. **`messenger` transport uses `auto_setup=1`** — replaced by a real migration in §11.
6. **Functional tests run on SQLite locally** (host has no `pdo_pgsql`) — Phase 2 functional tests
   need real Postgres semantics (upsert `ON CONFLICT`, `FOR UPDATE SKIP LOCKED`, JSONB) and therefore
   run in Docker, like the sims' E2E.
7. Everything else (layering, container wiring, `/health`, FrankenPHP worker) held up under review —
   no changes.
