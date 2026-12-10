# Plan — RabbitMQ transport + separate aggregator/ingestion databases

> Status: **proposal for validation** (2026-11-22). This is the migration the
> `decision-log.md` entry of 2026-11-22T14:40Z deferred until its triggers fire. This plan names the
> tradeoffs explicitly so the decision can be made soberly, not reactively.
>
> Trigger being considered: "separate databases per runtime" (+ anticipation of Phase 4/5 broker
> features). **Nothing here is implemented yet.**
>
> **Update (2026-12-10): the broker axis is now implemented** — not as a plain transport swap but as
> the **outbox + relay** variant: the pull writes an outbox table, the resident `ingestion:relay`
> publishes to RabbitMQ (AMQP), `aggregator-worker` consumes. See
> `docs/tmp/outbox-relay-publish-ordering.md` (Option B + lease renewal) and `docs/decision-log.md`
> 2026-11-27 → 2026-12-08. The **storage axis (separate DBs) is still open** — that half of this
> plan remains the standing proposal; the shared `app-db` is still the coupling.
>
> **The two axes are orthogonal.** (1) broker: Doctrine queue → RabbitMQ. (2) storage: shared DB →
> separate DBs. This document plans **both** (the full migration). §9 plans **the broker swap alone**
> (RabbitMQ on the shared DB) — half the effort, none of the reversals, and it is the right first
> step if broker features are the goal. Decide each axis separately.

## 1. Goal

Move ingestion → canonical messaging from the Postgres Doctrine queue to **RabbitMQ**, and split
the storage into **two databases** owned by the two runtimes. The application-level machinery
(inbox, last-write-wins, quarantines, rate limiter, locks) must survive **unchanged** — that is the
correctness risk the plan is measured against.

## 2. Target topology

```
supplier-ingestion container        aggregator container            aggregator-worker container (NEW)
  ├─ ingestion:pull {s} (one-shot)    └─ FrankenPHP web (/health,      └─ messenger:consume canonical  [AMQP]
  └─ ingestion:relay (resident)          later search/booking)
        │                                  ▲
        │ outbox (ingestion-db)            │ consume + write canonical
        ▼                                  │
   RabbitMQ:  exchange canonical ── queue canonical ── DLX failed ── delay queues (retry)
        ▲                                  │
   ingestion-db (NEW):              aggregator-db (app-db today):
     raw_snapshots                    canonical_* , supplier_*_links, room types,
     outbox_messages                  ingestion_inbox, ingestion_failures, poisoned_messages
     (no canonical tables)            (messenger_messages GONE)
```

- **The ownership table from the transport note finally matches the containers literally:**
  ingestion writes raw + outbox; aggregator writes canonical. The canonical consumer **moves from
  the ingestion container to the aggregator side** (a third container, see Open decision #3).
- Redis is unchanged: rate limiter, pull lock, later breakers/idempotency.

## 3. What changes, piece by piece

### 3.1 Storage split (two Doctrine connections)

| DB | Connection | Owns |
|---|---|---|
| `ingestion-db` | `doctrine.dbal.ingestion_connection` + its EM | `raw_snapshots`, `outbox_messages` |
| `aggregator-db` | existing `default` | everything canonical: hotels, links, room types, `ingestion_inbox`, `ingestion_failures`, `poisoned_messages` |

- Doctrine config: two connections, two entity managers, one mapping per manager
  (`ingestion` mapping → IngestionFeature entities; `catalog`/`shared` mappings → default EM).
- **Consequence that reverses a Phase 2 decision:** the pull can no longer atomically write
  `supplier_hotel_links.raw_payload` (aggregator DB) *and* enqueue — that cross-DB transaction is
  impossible. Hence §3.2.

### 3.2 Raw snapshot moves back into the event

- `NormalizedHotelEvent` regains a `rawPayload` field (the event is no longer "small").
- Stage A (ingestion DB, one transaction): upsert `raw_snapshots` (the re-ingestion diff source) +
  insert an `outbox_messages` row whose payload is the **full event including raw**.
- Stage B (aggregator): the writer now writes `supplier_hotel_links.raw_payload` **from the event**
  (today it takes the pull-written value; the code change is ~3 lines).
- **Justification change (document it):** "raw-at-pull + small event" was chosen *because* the
  shared DB made the two writes atomic. With separate DBs that atomicity is gone, so the raw rides
  in the broker message; the ingestion-side `raw_snapshots` table keeps the diff-source job.
- Alternative rejected: aggregator asking ingestion for raw via HTTP (a synchronous service-to-
  service hop on the consume path — worse).

### 3.3 Outbox + relay (the price of leaving the DB transaction)

```
Stage A: wrapInTransaction { upsert raw_snapshots; insert outbox_messages }   # ingestion-db only
Relay:   SELECT … WHERE published_at IS NULL  FOR UPDATE SKIP LOCKED
         → publisher-confirm publish to RabbitMQ (exchange canonical)
         → UPDATE published_at = now
```

- The relay is a new resident process (`bin/console ingestion:relay`) in the ingestion container.
- Publish is **at-least-once**: crash between publish and `published_at` mark → duplicate message →
  absorbed by the existing `ingestion_inbox` gate on the consumer. The `message_id` is the stable
  dedupe key — this is exactly the notes' outbox design, and it *reuses* machinery we already have.
- New failure modes the plan must own: relay down (messages park in the outbox, age metric),
  broker down (same), outbox bloat (retention/cleanup job later).

### 3.4 AMQP transport config

- Add `symfony/amqp-messenger`. DSN: `amqp://app:…@rabbitmq:5672/%2f/canonical`.
- Transports: `canonical` (work queue), `failed` (dead-letter queue), `sync`. `failure_transport: failed`.
- Retry: keep `retry_strategy` (3 / 1000 ms / ×2 / 60000 ms); Symfony's AMQP transport turns
  `DelayStamp` into **per-message TTL + a dead-letter exchange that routes back** — the notes'
  delay-queue choreography, built in.
- Poison bodies: `PoisonTolerantSerializer` is transport-agnostic (it wraps the transport's
  serializer), so decode failures still → `poisoned_messages` + ack. (Serialize choice: open
  decision #2.)

### 3.5 Compose / runtime

- New services: `rabbitmq` (rabbitmq:3-management, healthcheck `rabbitmq-diagnostics -q ping`,
  credentials via env) and `aggregator-worker` (same app image, command
  `messenger:consume canonical -vv`, entrypoint runs migrations on the **default** EM).
- `supplier-ingestion` entrypoint becomes: migrate (ingestion EM) + `ingestion:relay`.
- Env: `MESSENGER_TRANSPORT_DSN`, `INGESTION_DATABASE_URL` (new), RabbitMQ credentials.

## 4. Migration sequence (each step verifiable, no big-bang)

1. **Infra**: compose services + env + healthchecks; RabbitMQ management UI for ops.
2. **Doctrine split**: second connection/EM/mapping; move `raw_snapshots` + outbox migrations to
   `ingestion-db`. Existing tests still green (nothing has changed behaviorally).
3. **Stage A rewire**: `IngestSupplier` writes outbox (full event) instead of the shared-DB link
   upsert; event regains `rawPayload`. Unit tests updated.
4. **Relay**: implement + test (outbox → broker → published_at; crash-between-publish-and-mark
   duplicate test).
5. **Consumer move**: `aggregator-worker` consumes from AMQP; writer takes raw from the event.
6. **Cutover verification** (run the whole Phase 2 matrix again on the new topology):
   idempotency, stale-LWW, seed-link reuse, ingest E2E, `ingestion_failures`, poison quarantine,
   plus NEW: relay duplicate-publish test, broker-down outbox-park test.
7. **Cleanup**: drop the Doctrine transport from config; drop `messenger_messages`.

## 5. Tradeoffs — the table to validate

| Dimension | Today (Doctrine queue, shared DB) | After (RabbitMQ + split) |
|---|---|---|
| Atomicity | pull tx = outbox (free) | outbox + relay (explicit, at-least-once publish) |
| Message size | small (raw at pull) | larger (raw in event) — or dual raw storage |
| Bulkhead / per-API queues | `queue_name` + separate consumers | first-class queues/exchanges/DLX |
| Retry delays | `available_at` polling | per-message TTL + DLX (no polling) |
| Ops visibility | SQL queries | RabbitMQ management UI + queue metrics |
| Failure modes | DB-only | + broker down, relay down, outbox backlog |
| Scaling | shared DB couples runtimes | independent DBs + broker throughput |
| Moving parts | 2 containers | 3 containers + broker |
| Application machinery | inbox, LWW, quarantines, limiter, locks | **identical — zero rewrite** |

**What the migration does NOT change** (the de-risking argument): `CanonicalHotelWriter`,
`ingestion_inbox`, `upsertLww`, `ingestion_failures`, `poisoned_messages`, the pull lock, the rate
limiter, the matchers. The change is concentrated in: `IngestSupplier` (outbox), a new relay, the
transport config, Doctrine connection wiring, and ~3 lines in the writer (raw from event).

## 6. Open decisions for validation

1. **Raw in the event** (recommended: simplest, reuses attachCanonical as-is) vs ingestion-side raw
   + an HTTP fetch on consume (more components, no benefit at this scale).
2. **AMQP serializer**: `PhpSerializer` (recommended: zero change, poison tolerance identical,
   bodies not human-readable) vs Symfony Serializer JSON (RabbitMQ-UI inspectable, requires a
   normalizer for `NormalizedHotelEvent` incl. `DateTimeImmutable` and the raw JSONB).
3. **Consumer topology**: separate `aggregator-worker` container (recommended: clean scaling,
   keeps FrankenPHP PID 1) vs a supervisor inside the aggregator container (fewer containers,
   fights the container model — see `phase2-ingestion-plan.md` §8.3).
4. **Queue topology now**: one `canonical` queue (recommended — Phase 4 adds per-supplier booking
   queues then; don't pre-build them) vs per-supplier ingestion queues today.
5. **Timing**: as its own milestone **before Phase 3 (search)** so Phase 3 builds on the final
   topology — vs after Phase 3.

## 7. Effort (rough, for scale)

Infra+config 0.5 d · Doctrine split 1 d · Stage A rewire + relay 1 d · consumer move + cutover 1 d ·
verification matrix 1 d → **~4–5 focused days**, almost none of it in the canonical domain.

## 8. What would make this plan wrong (validate against these)

- If Phase 4/5 never actually needs broker-only features (priorities, federation) — then we paid
  outbox+relay+broke for throughput we don't use.
- If the team can't operate RabbitMQ (it's now a stateful third service with its own backup story).
- If message size (raw-in-event) ever becomes a real cost at S1's "millions of hotels" persona —
  then decision #1 must flip to dual raw storage or a lookup API.

## 9. Variant B — RabbitMQ on the shared DB (broker swap only) — **IMPLEMENTED 2026-11-22**

The broker axis decided alone, and **built and verified live** (see `decision-log.md`
2026-11-22T15:16Z). Everything in §3 that belonged to the DB split was **not** needed.

**What changed:**
1. `outbox_messages` table (in the existing shared DB) + the `OutboxRelay`/`ingestion:relay` —
   because RabbitMQ sits outside the DB transaction, this is the only part that is unavoidable
   either way.
2. `symfony/amqp-messenger` + AMQP transport config (`canonical` queue, `failed` DLQ, retry TTL).
3. Compose: + `rabbitmq` service and **+ `aggregator-worker` container** (the relay occupies the
   ingestion container's resident slot, so the consumer got its own container — correcting the
   earlier "containers stay two" estimate: it is three + broker).
4. `messenger_messages` **dropped** (migration 006) and `symfony/doctrine-messenger` removed —
   with one important catch found during cleanup: the `doctrine_transaction` middleware (which
   lives in `doctrine-bridge`, not the removed package) had never been wired into the bus; fixed
   and covered by `CanonicalWriteAtomicityTest` (see `decision-log.md` 15:27Z).

**What survives unchanged (vs the full plan's reversals):**

| Full-split consequence | Variant B |
|---|---|
| raw moves back into the event | **No** — the pull still does `wrapInTransaction { upsertRaw(link) + insert outbox }` atomically on the shared DB; the event stays **small**; `CanonicalHotelWriter` untouched |
| second Doctrine connection/EM + cross-DB migrations | none |
| new `aggregator-worker` container | none |
| `ingestion-db` + `raw_snapshots` | none |

**Tradeoffs (delta vs today):**

| Gain | Pay |
|---|---|
| first-class queues/DLX, TTL delays (no polling), ops UI, throughput headroom | outbox + relay component (relay down / broker down / backlog failure modes — all absorbed by inbox dedupe + age metrics) |
| — | +1 stateful service (RabbitMQ) to operate |
| — | serializer decision (PhpSerializer vs JSON — open decision #2 applies unchanged) |

**Not bought:** independent scaling/ownership of the runtimes — the shared DB remains the coupling.
If *that* is the goal, only the full migration (§1–§7) delivers it.

**Open decisions for Variant B:** #2 (serializer), #4 (one `canonical` queue now), #5 (timing).
Decisions #1 and #3 are moot (raw stays at pull; consumer doesn't move).

**Effort:** ~2 days (infra+config 0.5 d, outbox+relay 1 d, cutover+verification 0.5–1 d).
