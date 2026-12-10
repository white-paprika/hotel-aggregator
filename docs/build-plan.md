# Aggregator + Gateway + Ingestion — Low-precision build plan

> Companion to [`suppliers.md`](./suppliers.md) (the three supplier contracts) and the v1 project plan. This is a milestone-level roadmap, not a task list. Each phase has an explicit exit criterion so "done" is verifiable, not vibes.

## Phase 0 — Requirements (do this first)

Define the aggregator's functional and non-functional requirements before any code.

- **Functional:** search hotels by city; list rooms grouped by canonical room type with per-supplier offers; create a booking (idempotent, saga-driven, **uniform `202`**).
- **Non-functional:**
  - **Latency** — search p99 budget (e.g. < 300 ms); booking uses an explicit supplier deadline.
  - **Availability** — partial success per supplier + stale-cache fallback; one supplier down never fails the whole response.
  - **Consistency** — booking exactly-once (idempotency + saga + compensation); async outcome modes (S1 sync, S2 webhook, S3 polling); ingestion at-least-once with `message_id` dedupe.
  - **Staleness** — S1 price TTL < 30 min (offer expiry); S2/S3 price = catalog snapshot (S2 keyed by `generated_at`).
  - **Observability** — `supplier_id` label on every structured log record.
  - **Scaling** — independent per-supplier workers / breakers / rate limits.

**Exit:** a written F/NF requirements doc the whole build can be checked against.

## Phase 1 — Skeleton

Compose: one **Symfony 7.4 codebase** (`app/`) with **two runtimes** — `aggregator` (FrankenPHP web, worker mode) and `supplier-ingestion` (`messenger:consume` worker) — a modular monolith built with DDD + Hexagonal + Clean (NOT the sims' hand-rolled stack). The **gateway is folded into the aggregator** as in-process ports (`SupplierClient`/`CancellationClient`) + per-supplier adapters. The sims keep `supplier-db` + `supplier-redis`; our two runtimes share `app-db` (canonical, raw, queue, outbox/inbox, booking, saga) + `redis` (cache, idempotency, rate limits, breakers). A real vertical slice (`CatalogFeature`) proves the layering; `/health` answers against a bare `SELECT 1`.

The three sims already implement the heterogeneous contracts (S1 dump+offers+sync booking, S2 dump+`202`+webhook, S3 scroll+`202`+polling) with externalized runtime state (bookings in Postgres, idempotency/rate-limits in Redis) — see `suppliers.md`.

**Exit:** `docker compose up` brings up `supplier-db`, `supplier-redis`, `app-db`, `redis`, `rabbitmq`, `minio`, all four sims, `aggregator`, `aggregator-worker`, and `supplier-ingestion` — all healthy; `curl localhost:8084/health` → `200 {"status":"ok","checks":{...}}`. **DONE** (details in `tmp/phase1-skeleton-plan.md`).

## Phase 2 — Ingestion + canonical layer

- jsonl/xml/**scroll** adapters → one `NormalizedHotelEvent` / `NormalizedRoomEvent`.
- Ingestion queue + consumer; canonical write with the **golden record + provenance bridge** model (see `aggregator-requirements.md`): `canonical_hotels` + `supplier_hotel_links` (with `raw_payload`, `confidence_score`, `is_locked`), `canonical_room_types` + `supplier_room_type_links`, seeded deterministically; `HotelMatcher` / `RoomTypeMatcher` ports.
- **No `supplier_rooms` table** — supplier rooms/types live in `raw_payload`.
- **Transport (superseded):** the plan started on a Postgres queue; since 2026-11-27 the pull writes an outbox table and the resident `ingestion:relay` publishes to RabbitMQ (see the updated transport note below).

**Exit:** S1, S2 and S3 all land in canonical tables; redelivering a normalized event does not double-write; the room-type grouping (`one group, several offers`) resolves via the seeded links. **DONE** (incl. S4 — see Phase B below; details in `tmp/phase2-ingestion-plan.md`, `tmp/pull-optimization-plan.md`, `tmp/raw-payload-policy-and-tiering-plan.md`).

## Phase B — Supplier 4 + tiered blobs (inserted after Phase 2)

- S4 adapter (chunked-streamed jsonl, byte-bounded pages, ~10% 5–10 MiB records) + **tiered snapshots**: inline ≤ 256 KiB in `supplier_hotel_links.raw_payload`, zstd blobs in minio above (content-addressed `{sha256}.zst`, written **write-ahead**).
- Contract gate + quarantine at the normalization point — rejects are quarantined with a machine-readable `RejectionReason`, never truncated; transport/page-level corruption fails the pull loudly.

**Exit:** `ingestion:pull s4` lands 200 hotels incl. ~20 rich records with blob refs; `ingestion:raw-snapshot` reads blobs back; `ingestion:blob-gc` reports/deletes orphans. **DONE** (details in `tmp/raw-payload-policy-and-tiering-plan.md`, `tmp/phaseB-implementation.md`).

## Phase 3 — Search + cache + SQL

- `GET /hotels` and `GET /hotels/{id}/rooms` from canonical data.
- Tag-aware Redis cache (`city:{id}`, `hotel:{id}`).
- Covering index `(hotel_id, room_type_id, supplier_id, price)`; materialized min-price view; public rate limiter.

**Exit:** `EXPLAIN ANALYZE` before/after documented; tag invalidation verified by test.

## Phase 4 — Gateway + per-supplier isolation

- Three outbound adapters (S1 offer+book, S2 book+webhook receiver URL, S3 book+status poll); per-supplier circuit breaker + rate limiter + deadline.
- Concurrent fan-out with partial success.

**Exit:** `mode:down` opens the breaker → stale fallback → half-open recovery.

## Phase 5 — Booking saga + outbox/inbox + idempotency (uniform 202)

- `booking` + `booking_saga`; `Idempotency-Key` (Redis); outbox (`BookingRequested/Confirmed/Cancelled`); inbox dedupe by `message_id`.
- Unique index on canonical booking; event-driven `RESERVE_LOCAL → CALL_SUPPLIER → CONFIRM / COMPENSATING`, where `CALL_SUPPLIER` completes synchronously (S1), via the **webhook receiver** (`AWAIT_WEBHOOK`, S2) or via the **polling batch** (`AWAIT_POLL`, S3), each with a timeout.
- Client contract: `POST /bookings` → `202` + `GET /bookings/{id}` status.

**Exit:** 50 concurrent bookings of one offer → exactly 1 success; S2 webhook price drift triggers compensation; a delayed S2 webhook and an S3 poll both advance the saga exactly once.

## Phase 6 — Batch jobs

- Expired-offer cleanup; timed-out-saga compensation (`AWAIT_WEBHOOK`/`AWAIT_POLL` deadlines); S3 status polling (booking **and** cancellation resolution); all use `SKIP LOCKED`.

**Exit:** 5 parallel workers over 1,000 rows → each row processed exactly once; a stuck S2 webhook and a stuck S3 booking both time out into compensation, and the async cancellation (S2 webhook / S3 poll) reaches a terminal state.

## Phase 7 — Validation

- k6 scenarios: offer contention (50 VUs, one offer), saga throughput (100 VUs, 5% injected failure), async saga (webhook delay + polling), expiry batch (5 workers, 1,000 rows).
- Concurrency assertions read state from Postgres/Redis/logs.

**Exit:** all scenarios green; breakers open on outage and recover.

---

## Transport note (why no RabbitMQ in v1)

> **Superseded (2026-11-22).** The design below was replaced by a **Postgres outbox + RabbitMQ relay**:
> the pull writes raw snapshots + normalized events to an outbox table in one transaction, the resident
> `ingestion:relay` publishes to AMQP (claim → publish → mark, lease + renewal, fail-fast on send errors),
> and `aggregator-worker` consumes. At-least-once publishing is absorbed by the `message_id` inbox.
> Rationale/mechanics: `tmp/outbox-relay-publish-ordering.md`, `tmp/relay-critical-review.md`, `tmp/pull-optimization-plan.md`;
> decisions: `decision-log.md` 2026-11-22 → 2026-12-08. The per-service DB split remains open
> (`tmp/rabbitmq-and-db-split-plan.md`). The text below is kept as the historical rationale.

The ingestion → aggregator queue is a **Postgres table + `SKIP LOCKED`**, not RabbitMQ. This only works because **ingestion and aggregator share the one app Postgres (`app-db`)** — the plan already puts raw supplier snapshots, the ingestion queue, and the canonical model in the same PostgreSQL. (The sims have their own `supplier-db`; our services never touch it — they talk to the sims over HTTP only.)

Ownership is per-**table**, not per-**instance**:

| Table group | Writer | Reader |
|---|---|---|
| `supplier_hotel_links` (incl. `raw_payload` snapshots) | Ingestion | Aggregator |
| ingestion queue (`NormalizedHotelEvent`/`RoomEvent`) | Ingestion | Aggregator |
| canonical `canonical_hotels` / `canonical_room_types` / links / `offer` | Aggregator | Aggregator (Gateway reads offers) |
| `outbox`, `inbox`, `booking`, `booking_saga` | Aggregator | Aggregator |

Mechanics:

1. Ingestion: `INSERT supplier_hotel_links` (raw snapshot) + `INSERT normalized event` in **one transaction** (no dual-write, no separate outbox).
2. Aggregator consumer: `SELECT ... FOR UPDATE SKIP LOCKED LIMIT n` → write canonical rows + mark the queue row consumed, in **one transaction**.
3. The queue row's unique `message_id` is the **inbox** — a redelivery (crash before commit re-exposes the row) is idempotent because the `message_id` is already recorded.

The coupling to remember: **Postgres-as-queue ⇔ shared DB.** If you later give each service its own database (or need to scale ingestion/aggregator independently), that's the trigger to introduce a real broker (Redis Streams / RabbitMQ) or the outbox+relay pattern. Symfony Messenger abstracts the transport, so the swap is a config change, not a rewrite.
