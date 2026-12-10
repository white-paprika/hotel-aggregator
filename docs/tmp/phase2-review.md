# Phase 2 — exhaustive review guide: flows, files, failures, and the transport

> Last updated: **2026-11-22**. The complete self-review companion for Phase 2. It names
> **every file, every call, and every failure path**, so you can walk the code from memory, draw the
> diagrams, and answer any "how does X actually work" question.
>
> ⚠️ **Transport changed on 2026-11-22 (Variant B — see `decision-log.md` 15:16Z):** the queue is
> **RabbitMQ** now, not the Doctrine table. §5–§7 below describe the *application flow*, which is
> unchanged; where the Doctrine-specific mechanics are described (send/ack/`available_at`), read
> §7.1 first for the RabbitMQ replacement. The pull side now writes an **explicit outbox** and a
> resident `ingestion:relay` publishes to RabbitMQ (`canonical` queue); the consumer runs in the new
> `aggregator-worker` container. The failure taxonomy (§8) is unchanged.
>
> Sibling docs: `phase2-ingestion-plan.md` (decisions + verification), `phase2-review-findings.md`
> (why each decision was made, vs the service-design notes).
>
> All paths below are relative to `app/`.

## 1. Reading map — the five places everything lives

| Area | Path | Role |
|---|---|---|
| Pull side (Stage A) | `src/IngestionFeature/` | fetch supplier → normalize → raw-at-pull + small event |
| Canonical side (Stage B) | `src/CatalogFeature/` | consume event → golden record + provenance bridge |
| Messaging cross-cuts | `src/Shared/Infrastructure/Messenger/` | poison-tolerant serializer, quarantine, no-op handler |
| Web / health | `src/Presentation/`, `src/Shared/Infrastructure/Http/` | `/health`, RFC-7807 errors |
| Wiring | `config/{services,messenger,http_client,rate_limiter,lock,cache,doctrine,monolog}.yaml` | the container, transports, clients, limits |
| Schema | `migrations/Version2026…{1,2,3,4}.php` | 7 tables + seed |

## 2. The runtimes — what runs where

```
supplier-ingestion container  (command: sh /app/docker/worker-entrypoint.sh)
   ├── php bin/console doctrine:migrations:migrate   [on start — schema is always current]
   └── php bin/console messenger:consume ingestion -vv   [resident worker]
   └── php bin/console ingestion:pull {s1|s2|s3}     [one-shot, run manually / docker compose run]

aggregator container  (FrankenPHP worker mode, PID 1)
   └── GET /health  (later: search, booking)
```

The pull and the consumer are **two different processes** in the same codebase, coordinated only
through the database (the queue table). Stage A produces, Stage B consumes; they never share memory.

## 3. Module inventory — every class and what it calls

### 3.1 IngestionFeature (Stage A — pull)

| Class | File | Role / calls |
|---|---|---|
| `CatalogSourceInterface` | `API/Service/CatalogSourceInterface.php` | the port: `pull(): iterable<list<NormalizedHotel>>` — one yield = one fetched supplier page |
| `NormalizedHotel` | `Domain/NormalizedHotel.php` | the normalized record: typed fields **+ `rawPayload`** (pull-side only; never on the queue) |
| `SupplierPullFailedException` | `Domain/Exception/SupplierPullFailedException.php` | the pull aborts with a clear message (429, contract error, non-advancing cursor) |
| `IngestionPullCommand` | `Application/Command/IngestionPullCommand.php` | `ingestion:pull {supplier}` → `LockFactory` key `pull:{code}` → `SupplierCatalogSources.get(code)` → `IngestSupplier.ingest()` |
| `SupplierCatalogSources` | `Application/SupplierCatalogSources.php` | narrow locator: `#[AutowireLocator('ingestion.catalog_source', indexAttribute: 'key')]` — builds only the selected adapter |
| `IngestSupplier` | `Application/IngestSupplier.php` | per hotel: `unitOfWork->transactional { links.upsertRaw(raw) + outbox.append(event) }` — the outbox |
| `AbstractPullAdapter` | `Infrastructure/Adapter/AbstractPullAdapter.php` | `guardResponse()` (429+`Retry-After` and ≠200 → `SupplierPullFailedException`), field helpers |
| `Supplier1JsonlAdapter` | `Infrastructure/Adapter/Supplier1JsonlAdapter.php` | jsonl pages, `−1s` overlap cursor + non-advancing guard, per-line normalize |
| `Supplier2XmlAdapter` | `Infrastructure/Adapter/Supplier2XmlAdapter.php` | full XML snapshot, SimpleXML normalize (buffered — documented trade-off) |
| `Supplier3ScrollAdapter` | `Infrastructure/Adapter/Supplier3ScrollAdapter.php` | scroll pages, `next_cursor` until null, JSON page validation |
| `SupplierRateLimitDecorator` | `Infrastructure/RateLimiter/SupplierRateLimitDecorator.php` | one token per page via `RateLimiterFactory`; wait > 30 s → abort with "retry in ~N seconds" |

### 3.2 CatalogFeature (Stage B — canonical)

| Class | File | Role / calls |
|---|---|---|
| `NormalizedHotelEvent` | `API/Event/NormalizedHotelEvent.php` | **the catalog's inbound contract** — the only business message on the queue (`SCHEMA_VERSION = 1`) |
| `HotelCatalogInterface` | `API/Service/HotelCatalogInterface.php` | web-facing port: `ping()`, `listByCity()` |
| `HotelDto` | `API/DTO/HotelDto.php` | cross-boundary read model |
| `CanonicalHotelWriter` | `Application/CanonicalHotelWriter.php` | `write(event)`: inbox gate → link lookup → `upsertLww` or `insert`+`attachCanonical` |
| `NormalizedHotelEventHandler` | `Application/MessageHandler/NormalizedHotelEventHandler.php` | `#[AsMessageHandler]`: calls the writer, consumes the `CanonicalWriteResult`; on Terminal → gate-guarded `IngestionFailureRepository.record()` + log → ack (the gate dedupes the failure record too) |
| `HotelCatalogService` / `HotelCatalogManager` / `HotelDtoMapper` | `Application/ApiService/…`, `Model/…`, `DtoDomainMapper/…` | the `/health` slice |
| `CanonicalHotel` (+ VOs) | `Domain/Entity/…`, `Domain/ValueObject/…` | the golden record; `StarRating` throws `InvalidArgumentException` outside 1..5 |
| `CanonicalHotelFactory` | `Domain/Factory/CanonicalHotelFactory.php` | assembles the aggregate; wraps VO `InvalidArgumentException` → `InvalidCanonicalHotelDataException` |
| `InvalidCanonicalHotelDataException` | `Domain/Exception/InvalidCanonicalHotelDataException.php` | terminal data failure (extends `\DomainException`) |
| `TerminalReason` | `Domain/Exception/TerminalReason.php` | machine-readable kind of a terminal failure (`invalid_data`, `missing_link`, `unsupported_schema`, `unknown_room_type`); persisted in `ingestion_failures.failure_kind` |
| `CanonicalWriteResult` (+ `WriteOutcome`) | `Application/…` | the write outcome as a value: terminal/transient is part of the return type, not an exception taxonomy (R4); terminal carries kind + reason |
| `UnknownRoomTypeException` | `Domain/Exception/UnknownRoomTypeException.php` | Phase 3 read-side (declared vocabulary lookup) |
| `HotelMatcher`, `RoomTypeMatcher` | `Domain/Port/…` | matching seams (v1 deterministic, v2 fuzzy-ready) |
| `CanonicalHotelRepositoryInterface` | `Domain/Repository/…` | `ping`, `find`, `findByCity`, `insert`, `upsertLww` |
| `SupplierHotelLinkRepositoryInterface` | `Domain/Repository/…` | `find` → `SupplierHotelLinkState`, `upsertRaw` (pull), `attachCanonical` (writer) |
| `IngestionInboxRepositoryInterface` | `Domain/Repository/…` | `tryConsume(messageId): bool` — the dedupe gate |
| `IngestionFailureRepositoryInterface` | `Domain/Repository/…` | `record(...)` — terminal domain failures |
| `SupplierRoomTypeLinkRepositoryInterface` | `Domain/Repository/…` | declared vocabulary lookup |
| Doctrine impls | `Infrastructure/Repository/Doctrine*` | **raw SQL**, flush-independent |
| Doctrine entities | `Infrastructure/Persistence/Doctrine/Entity/*` | `CanonicalHotel`, `SupplierHotelLink`, `CanonicalRoomType`, `SupplierRoomTypeLink`, `IngestionInbox`, `IngestionFailure` |
| `JsonbType` | `Infrastructure/Persistence/Doctrine/Type/JsonbType.php` | JSONB column type |
| `DeterministicHotelMatcher`, `DeclaredVocabularyRoomTypeMatcher` | `Infrastructure/Matcher/…` | v1 deterministic implementations of the ports |

### 3.3 Shared — messaging cross-cuts

| Class | File | Role / calls |
|---|---|---|
| `PoisonTolerantSerializer` | `Shared/Infrastructure/Messenger/PoisonTolerantSerializer.php` | decorates the signing serializer; on decode failure → quarantine + log → `Envelope(PoisonMessage)` |
| `PoisonMessage` | `Shared/Infrastructure/Messenger/PoisonMessage.php` | marker message (`bodyHash`) — never on the wire, created only at decode |
| `PoisonMessageHandler` | `Shared/Infrastructure/Messenger/PoisonMessageHandler.php` | `#[AsMessageHandler]` no-op → ack |
| `PoisonedMessageQuarantineInterface` / `PoisonedMessageQuarantine` | `Shared/Infrastructure/Messenger/…` | durable dead-letter for undecodable bodies |
| `PoisonedMessage` | `Shared/Infrastructure/Persistence/Doctrine/Entity/PoisonedMessage.php` | the quarantine row |
| `JsonProblemSubscriber` | `Shared/Infrastructure/Http/JsonProblemSubscriber.php` | RFC-7807 errors; prod redacts `detail` |

## 4. The message types (with examples)

Exactly **two** message classes exist; everything else is metadata (stamps).

### 4.1 `NormalizedHotelEvent` — the business message

Produced by `IngestSupplier` (one per pulled hotel), consumed by
`NormalizedHotelEventHandler`. **Small message**: ids + normalized fields, **no `rawPayload`** (the
raw snapshot was written to `supplier_hotel_links` at pull time), **no secrets**.

```
messageId        : "01a202d3-a611-772c-afac-d4b69a9c6aec"   # UUIDv7 — correlation id + inbox key
schemaVersion    : 1
supplierCode     : "s1" | "s2" | "s3"
supplierHotelId  : "S1-H-000082"
updatedAt        : DateTimeImmutable 2026-01-01T00:01:34+00:00   # last-write-wins key
name             : "Hotel 82 Saint Petersburg"
city             : "Saint Petersburg"
address          : "95 Saint Petersburg Street"
latitude         : "20.8200"       # decimal strings, never float
longitude        : "15.9500"
starRating       : 5               # 1..5 — violating this → InvalidCanonicalHotelDataException (see §8)
description      : "A comfortable hotel located in Saint Petersburg."
checkInTime      : "14:00"
checkOutTime     : "12:00"
photos           : ["https://cdn.supplier1.test/hotels/S1-H-000082/exterior-1.jpg"]  # capped at the pull (C4)
# amenities/rooms are NOT on the event (D1) — they stay in the pull-side
# NormalizedHotel/raw_payload until a later phase canonicalizes room types
```

On the wire it's the PHP-serialized envelope (body = message, headers = stamps) **signed** by the
`SigningSerializer` — the signature is what makes tampering detectable.

### 4.2 `PoisonMessage` — the internal marker

Never produced by business code. Created **only** by `PoisonTolerantSerializer` when a body can't be
decoded, e.g.:

```
PoisonMessage { bodyHash: "6e2d5113fc97dd7a" }   # sha256(body) prefix — for correlation
```

Its no-op handler acks the row so the worker continues.

### 4.3 Stamps — the metadata layer

| Stamp | Meaning |
|---|---|
| `BusNameStamp` | which bus dispatched it |
| `ReceivedStamp` / `ConsumedByWorkerStamp` / `AckStamp` | worker bookkeeping on receive |
| `DoctrineReceivedStamp` / `TransportMessageIdStamp` | the `messenger_messages.id` of this row |
| `RedeliveryStamp` | attempt counter (retry N of M) |
| `DelayStamp` | wait before next delivery |
| `SentToFailureTransportStamp` | guard against double-failing into `failed` |

## 5. Stage A — the pull, step by step

### 5.1 Call chain (every hop)

```
php bin/console ingestion:pull s1
  IngestionPullCommand::execute('s1')
    ├─ LockFactory::createLock('pull:s1', 3600)->acquire()      # Redis — one puller per supplier
    ├─ SupplierCatalogSources::get('s1')                        # #[AutowireLocator('ingestion.catalog_source', key='s1')]
    │    └─ returns SupplierRateLimitDecorator( inner = Supplier1JsonlAdapter )
    └─ IngestSupplier::ingest('s1', $source)
         └─ foreach ($source->pull() as $page)                  # generator
              ├─ SupplierRateLimitDecorator::pull()
              │    ├─ $limiterFactory->create()                 # limiter.s1_catalog (token bucket, 1/s)
              │    ├─ $rateLimit = reserve(1)
              │    ├─ getWaitDuration() > 30s → SupplierPullFailedException("retry in ~N seconds")
              │    └─ $rateLimit->wait()                        # the ONLY place allowed to wait
              ├─ Supplier1JsonlAdapter::pull()
              │    ├─ s1.client->request('GET','/dump/hotels.jsonl', query since+limit)
              │    ├─ AbstractPullAdapter::guardResponse()      # 429→Retry-After, ≠200 → exception
              │    ├─ per line: json_decode → normalize() → NormalizedHotel (rawPayload = full line)
              │    │    malformed line → count + log + skip
              │    └─ cursor: X-Next-Since → since = cutoff − 1s; non-advancing → log + stop
              └─ foreach ($page as $hotel)  →  ONE transaction per hotel:
                   unitOfWork->transactional(fn:
                     ├─ links->upsertRaw(code, id, rawPayload)   # raw SQL INSERT … ON CONFLICT DO UPDATE
                     └─ bus->dispatch(NormalizedHotelEvent)      # doctrine sender INSERT messenger_messages
                   )                                            # same connection → commit = atomic
```

### 5.2 Why the two writes are atomic (the outbox)

`upsertRaw` writes `supplier_hotel_links.raw_payload` via raw SQL on the **default DB connection**;
`dispatch()` makes the Doctrine transport INSERT into `messenger_messages` **on the same
connection**. Both happen inside `transactional`, so they commit together or not at all — this
is the notes' *"the message table itself is the outbox"*. A crash between them cannot exist.

### 5.3 Per-supplier specifics

- **S1 (jsonl, 1 rps):** `since` cursor, `limit=1000`. The cursor is a single-column keyset (no id
  tiebreaker), so we overlap by **−1 second** to re-fetch the shared-cutoff second (dedup downstream
  is idempotent). Guard: if the new `since` equals the previous one (`mutate_dump` flooding one
  second), stop and log — the tail is reconcilable via `GET /api/hotels/{id}`.
- **S2 (xml, 1 per 600 s):** one full snapshot per request; buffered SimpleXML parse (documented
  scale trade-off). Prices live in the room types. The rate limiter means a second pull inside 10
  minutes aborts with "retry in ~599 seconds" instead of blocking.
- **S3 (scroll, 5 rps):** `cursor`/`limit=100`, follow `next_cursor` until `null`; a malformed page
  (bad JSON / missing `hotels`) is a contract error → abort.

## 6. Stage B — the consumer, step by step

### 6.1 Receive mechanics

```
messenger:consume ingestion
  Worker::run()
    ├─ DoctrineReceiver::get()
    │    ├─ Connection::get():  BEGIN
    │    │    SELECT … FROM messenger_messages
    │    │     WHERE queue_name='ingestion' AND available_at <= now() AND delivered_at IS NULL
    │    │     ORDER BY available_at ASC LIMIT 1
    │    │     FOR UPDATE SKIP LOCKED                # atomic claim; N workers get disjoint rows
    │    │    UPDATE … SET delivered_at = now()       # marks "in flight" (redelivery timeout later)
    │    │    COMMIT
    │    └─ createEnvelopeFromData(): serializer->decode(['body','headers'])
    │         └─ PoisonTolerantSerializer::decode()
    │              └─ SigningSerializer::decode()     # verifies the signature → PhpSerializer
    └─ handleMessage(): bus->dispatch(envelope + ReceivedStamp + AckStamp)
         └─ writer: unitOfWork->transactional { ... }  # the write unit owns its transaction (Option B)
         └─ NormalizedHotelEventHandler::__invoke(event)
              └─ CanonicalHotelWriter::write(event)
                   ├─ 1. inbox->tryConsume(messageId)      # INSERT … ON CONFLICT DO NOTHING
                   │      0 rows affected → duplicate → return (no-op)
                   ├─ 2. links->find(code, id)             # → SupplierHotelLinkState (FK + raw + match)
                   ├─ 3a. existing canonical id:
                   │       hotels->upsertLww(hotel)        # INSERT … ON CONFLICT (id) DO UPDATE …
                   │                                       #   WHERE canonical_hotels.updated_at < excluded.updated_at
                   └─ 3b. no canonical yet (auto-onboard 1:1):
                           $id = hotels->insert(hotel)     # INSERT … RETURNING id
                           links->attachCanonical(code,id,$id,raw)  # FK + match_method='auto'
         └─ commit  →  Worker.ack()  →  DoctrineReceiver.ack()  →  DELETE the row
```

Key facts:

- **The inbox gate is atomic without poisoning the transaction**: `ON CONFLICT DO NOTHING` + row
  count, instead of catching a unique-violation (a caught exception aborts the Postgres tx).
- **Last-write-wins is one atomic statement**: the `WHERE … < excluded.updated_at` inside
  `ON CONFLICT` is evaluated against the stored row — two concurrent workers converge on the newest
  `updated_at` without read-then-write races.
- **Each atomic unit owns its transaction** (explicit `UnitOfWork` port, Option B): inbox row +
  canonical row + link FK commit together; a crash mid-way rolls all back and the message is
  redelivered → the inbox gate makes the redelivery a no-op.

### 6.2 Where `/health` fits

`HealthController` → `HotelCatalogInterface::ping()` → `CatalogHealthInteractor` →
`DoctrineCanonicalHotelRepository::ping()` = bare `SELECT 1` (no schema needed). The canonical
write path is completely independent of the web runtime.

## 7. The transport

> Historical note: Phase 2 originally ran on the Doctrine queue (the table mechanics below,
> including `available_at`, are how it worked). On 2026-11-22 the transport became RabbitMQ
> (Variant B); §7.1 is the current reality, the rest of this section is kept for the record.

### 7.1 RabbitMQ (current)

- **Queues:** `canonical` (work) and `failed` (dead-letter), declared by the AMQP transport from
  the DSNs (`amqp://app:app@rabbitmq:5672/%2f/canonical` / `…/%2f/failed`).
- **Produce:** the pull never talks to the broker. It writes the **outbox** (same transaction as
  `supplier_hotel_links.raw_payload`); the resident `ingestion:relay` claims rows under a lease
  (`FOR UPDATE SKIP LOCKED` + `claimed_at`), publishes to `canonical` OUTSIDE any transaction
  (lease renewed mid-batch), then marks only the proven ids `published_at` (Option B — see
  `docs/tmp/outbox-relay-publish-ordering.md`). At-least-once: a crash or lease expiry between publish
  and mark duplicates a message — the inbox dedupes it.
- **Consume:** `aggregator-worker` runs `messenger:consume ingestion` (AMQP) — acks on success,
  requeues/rejects on failure. `PoisonTolerantSerializer` still wraps the signing serializer, so a
  tampered/undecodable body → `poisoned_messages` + ack, no worker crash.
- **Retry:** the transport's `retry_strategy` (3 / 1000 ms / ×2 / 60000 ms) + `DelayStamp` →
  per-message TTL + dead-letter routing back to `canonical` (the notes' delay-queue choreography,
  built into Symfony's AMQP transport). Exhausted retries → `failed` queue.
- **Ops:** RabbitMQ management UI on `localhost:15672` (`app`/`app`).

### 7.2 The Doctrine transport lifecycle (historical — table dropped 2026-11-22)

One table, several logical queues (this table no longer exists; `symfony/doctrine-messenger` was
removed and migration 006 dropped `messenger_messages`):

```
messenger_messages
  id            BIGSERIAL
  body          TEXT        -- serialized (signed) message
  headers       TEXT        -- JSON of stamps
  queue_name    VARCHAR(190)-- 'ingestion' | 'failed' | …   ← the logical queue
  created_at    TIMESTAMPTZ
  available_at  TIMESTAMPTZ -- deliverable no earlier than this (delays/retries)
  delivered_at  TIMESTAMPTZ -- set while a worker holds it; redelivery after timeout (3600 s)
```

| Operation | What happens | Consequence |
|---|---|---|
| **Send** | `INSERT` (`available_at = now`) on the default connection | inside a business tx → the outbox |
| **Receive** | `SELECT … LIMIT 1 FOR UPDATE SKIP LOCKED` + set `delivered_at` | exactly-one-claimer among workers; Postgres also uses `LISTEN/NOTIFY` to avoid polling |
| **Ack** | `DELETE` | the table drains — empty = caught up, not lost |
| **Reject/retry** | `UPDATE available_at = now + delay`, bump `RedeliveryStamp` | row stays, becomes deliverable later; the worker never sleeps |
| **Final failure** | re-dispatch to `failure_transport` → `INSERT` with `queue_name='failed'` | only transients end up here (see §8) |
| **Decode failure** | never reaches a handler — handled by `PoisonTolerantSerializer` (§8.3) | quarantined + acked; worker keeps looping |

`auto_setup=1` on the two transport DSNs is the one deliberate deviation from "everything in
migrations": `messenger_messages` is Messenger's own schema (it creates/versions it on first use).
Our seven tables (`canonical_*`, links, inbox, failures, poisoned) are in real migrations.

## 8. Failures & retries — the exhaustive taxonomy

### 8.1 What evokes a retry (exactly)

A retry happens **only** when the *handler* throws an exception that `NormalizedHotelEventHandler`
does **not** classify as terminal — i.e. anything the writer does not return as a
`CanonicalWriteResult::terminal()`. Concretely:

- a DB deadlock / lock timeout from any raw-SQL repository call inside the handler
  (`DoctrineIngestionInboxRepository`, `DoctrineCanonicalHotelRepository`, link repo, …),
- a connection blip mid-transaction.

`HandleMessageMiddleware` wraps it in `HandlerFailedException`. Then
`SendFailedMessageForRetryListener` (priority 100) asks: recoverable marker? unrecoverable marker?
Neither → falls through to the transport's retry strategy → `retryCount < max_retries` → **retry**.

> **Ops runbook (C2): `failed` may contain terminal messages.** If the DB is down exactly when
> `recordTerminalFailure` writes its two rows, the terminal message retries and can exhaust the
> retry budget into `failed` — a *terminal* message among transients. That is deliberate: the
> message is not done until its failure record is durable. **Replay is safe and idempotent**: on a
> replay after recovery the handler records the failure once (the gate dedupes it) and the message
> leaves the queue. So `failed` = "not yet durably processed", not strictly "transient only".

**Retry math** (our `messenger.yaml`): `max_retries: 3`, `delay: 1000 ms`, `multiplier: 2`,
`max_delay: 60000 ms`, default jitter `0.1`:

```
attempt 0  →  fail  →  wait ~1000 ms   (±10 %)
attempt 1  →  fail  →  wait ~2000 ms
attempt 2  →  fail  →  wait ~4000 ms
attempt 3  →  fail  →  retries exhausted → `failed` transport (queue_name='failed')
```

The wait is a `DelayStamp` + `UPDATE available_at` — **the row waits in the table, the worker stays
free** (no `usleep` in the consumer). The `RedeliveryStamp` counts attempts.

**Example** — two workers race on the same hotel: one wins the upsert, the other's `FOR UPDATE` /
upsert hits a lock timeout → DBAL `RetryableException` → handler doesn't catch → retried ~1 s later
→ by then the row is committed → LWW/inbox make it converge (or no-op).

> Bonus detail: `DoctrineReceiver::get()` has its **own** internal retry (3 attempts, backoff
> 100·2ⁿ ms) for DBAL `RetryableException` while *fetching* — before the message even reaches the
> handler. Two independent retry layers: transport-fetch vs handler-failure.

### 8.2 Terminal domain failure → `ingestion_failures`

**Evoked by:** an event whose data violates a canonical invariant — the only real case today is
`starRating` outside 1..5 (the adapter coerces types but doesn't range-check).

**Path:**

```
CanonicalHotelWriter::write() → toHotel() → CanonicalHotelFactory::create()
  → new StarRating(99) → InvalidArgumentException
  → factory catches → throw InvalidCanonicalHotelDataException("Star rating must be between 1 and 5, got 99.")
  → CanonicalHotelWriter::write() catches \DomainException (R1) and returns
    CanonicalWriteResult::terminal(TerminalReason::InvalidData, reason)
  → NormalizedHotelEventHandler sees isTerminal():
       ├─ inbox gate (dedupes the failure record) + failures->record(messageId, code, hotelId, kind, reason)
       ├─ log (integration channel, outcome=invalid_data)
       └─ return  →  Messenger acks  →  row deleted
```

**No retry** (the terminal outcome is a value, never an exception reaching Messenger). **Not in
`failed`** (it never throws past the handler). The durable record:

```
ingestion_failures:  id, message_id, supplier_code, supplier_hotel_id, failure_reason, occurred_at
```

Recovery = the supplier fixes their data (or our validation is corrected), then a fresh
`ingestion:pull` — never a replay.

### 8.3 Undecodable body (poison) → `poisoned_messages`

**Evoked by:** a `messenger_messages.body` that the serializer cannot decode — tampered bytes,
truncated row, unknown class. The `SigningSerializer` refuses with
*"The message could not be verified and its type could not be determined; refusing to decode it."*

**Path:**

```
DoctrineReceiver::createEnvelopeFromData() → PoisonTolerantSerializer::decode()
  → SigningSerializer → MessageDecodingFailedException
  → PoisonTolerantSerializer catches:
       ├─ quarantine->record(rawBody, rawHeaders, reason, bodyHash)  → poisoned_messages row
       ├─ log (integration channel, outcome=poison, body_hash, quarantine_id)
       └─ return Envelope(PoisonMessage(bodyHash))     ← the raw row is NOT deleted yet
  → stamps (DoctrineReceivedStamp) added → dispatched → PoisonMessageHandler (no-op) → ack → DELETE
```

**Why not `failed`?** You cannot re-encode a body you cannot decode — `failed` is unreachable for
it. **Why no crash?** This path is exactly what used to crash `messenger:consume` (the exception
escaped through `receiver->get()`); `PoisonTolerantSerializer` converts it into a normal,
ackable message so the worker keeps looping — 1000 poisoned rows = 1000 quarantined+acked rows in
one run.

### 8.4 Transient exhaustion → `failed` queue

**Evoked by:** a transient handler failure that fails **3 attempts in a row** (see §8.1). Then
`SendFailedMessageToFailureTransportListener` (priority −100) inserts a row with
`queue_name='failed'`.

**Everything in `failed` is transient by construction** — terminal failures never enter it. That is
the whole point of the design: **the queue separation is the recoverable/unrecoverable
classification**, so `messenger:failed:retry` can never touch a terminal failure. No exception
markers, no stamps, no replay guards. (If terminal failures ever had to *share* the failed queue,
then we'd add `UnrecoverableExceptionInterface` + an error-details stamp — deliberately not needed
here.)

### 8.5 Pull-side failures (Stage A, no queue involved)

| Case | Result |
|---|---|
| `429` + `Retry-After` | `SupplierPullFailedException("… rate limited (Retry-After: Ns)")` — pull aborts, honor the window |
| ≠200 / hollow page | contract error → abort |
| malformed record inside a dump page | count + log + skip (one bad line never kills the pull) |
| rate limiter wait > 30 s (S2's 600 s window) | abort with "retry in ~599 seconds" — never block 10 minutes |
| pull crashes mid-stream | re-run — idempotent (link upsert + inbox + LWW) |

## 9. Consistency & concurrency — the guarantees

| Mechanism | What it guarantees |
|---|---|
| `ingestion_inbox` unique `message_id` (`ON CONFLICT DO NOTHING`) | at-least-once → exactly-once effect |
| `upsertRaw`/`attachCanonical` by PK `(supplier_code, supplier_hotel_id)` | no double links |
| `upsertLww` `WHERE stored.updated_at < excluded.updated_at` | stale events can't clobber fresh ones, atomically |
| Stage A single-transaction (transport = outbox) | raw snapshot + event never diverge |
| `FOR UPDATE SKIP LOCKED` in `Connection::get()` | N workers claim disjoint rows |
| pull lock `pull:{code}` (Redis) | one puller per supplier |
| rate limiter (Redis) | per-supplier cadence, shared across processes |
| idempotent pull + dedupe | re-pull / crash / duplicate delivery all converge |

## 10. Config anatomy

| File | Key wiring |
|---|---|
| `messenger.yaml` | transports `ingestion` (serializer = `PoisonTolerantSerializer`, retry 3/1000/2/60000), `failed`, `sync`; `failure_transport: failed`; routing `NormalizedHotelEvent → ingestion` |
| `services.yaml` | `_defaults` autowire/autoconfigure; `App\` glob excluding Kernel + Domain entities/VOs; aliases: `HotelCatalogInterface`, 5 repository ports, `HotelMatcher`, `RoomTypeMatcher`; `JsonProblemSubscriber($environment)`; `PoisonTolerantSerializer($inner=@messenger.default_serializer, $logger, $quarantine)`; three `ingestion.source.*` raw adapters + three decorated copies tagged `ingestion.catalog_source` with keys `s1/s2/s3` |
| `http_client.yaml` | scoped clients `s1.client`/`s2.client`/`s3.client` — base URI + Bearer token from env, `timeout`/`max_duration`, `max_redirects: 0` |
| `rate_limiter.yaml` | token buckets `s1_catalog` (1/s), `s2_catalog` (1/600 s), `s3_catalog` (5/s) — state in Redis |
| `lock.yaml` | `framework.lock: '%env(LOCK_DSN)%'` → Redis |
| `cache.yaml` | `cache.rate_limiter` pool → `cache.adapter.redis` |
| `doctrine.yaml` | custom `jsonb` type; mappings `catalog` + `shared` |
| `monolog.yaml` | `integration` channel (dev → file, prod → stderr JSON) |

## 11. Database schema map (7 tables)

| Table | Written by | Purpose |
|---|---|---|
| `canonical_hotels` | `CanonicalHotelWriter` (raw SQL) | golden record; `city` index |
| `supplier_hotel_links` | pull (`raw_payload`) + writer (FK) | provenance bridge; PK `(supplier_code, supplier_hotel_id)` |
| `canonical_room_types` | seed migration | fixed 4-value vocabulary |
| `supplier_room_type_links` | seed migration | declared supplier vocab (permanent, no fuzzy) |
| `ingestion_inbox` | writer (gate) | exactly-once proof, unique `message_id` |
| `ingestion_failures` | handler (on a Terminal `CanonicalWriteResult`) | terminal domain failures, with reason |
| `poisoned_messages` | `PoisonTolerantSerializer` | undecodable bodies, raw |
| `messenger_messages` | Messenger (auto_setup) | the queue: `ingestion` + `failed` via `queue_name` |

## 12. Test map — what each suite proves

| Test | Proves |
|---|---|
| `Unit/IngestionFeature/Adapter/Supplier1JsonlAdapterTest` | golden jsonl parse, `−1s` overlap cursor, short-page stop, malformed-line skip |
| `Unit/…/Supplier2XmlAdapterTest` | golden XML parse (prices, currency, rooms) |
| `Unit/…/Supplier3ScrollAdapterTest` | golden page parse, cursor-until-null |
| `Unit/CatalogFeature/Domain/CanonicalHotelFactoryTest` | assembly + out-of-range star → `InvalidCanonicalHotelDataException` |
| `Unit/CatalogFeature/Domain/CatalogHealthInteractorTest`, `StarRatingTest` | health no-op with fake repo; VO invariant |
| `Unit/CatalogFeature/Infrastructure/DeclaredVocabularyRoomTypeMatcherTest` | declared vocab lookup + unknown-type throw |
| `Unit/CatalogFeature/Application/NormalizedHotelEventHandlerTest` | terminal data failure → recorded, no throw |
| `Unit/Shared/Messenger/PoisonTolerantSerializerTest` | decode failure → quarantine + `PoisonMessage`; valid passes through |
| `Functional/Health/HealthTest` | `/health` 200 + RFC-7807 404 |
| `Functional/Ingestion/CanonicalHotelWriterTest` | idempotent double-write; stale LWW; seeded link reuse |
| `Functional/Ingestion/IngestSupplierTest` | pull → link raw + queue row → handler → canonical + FK (E2E) |
| `Functional/Ingestion/IngestionFailureTest` | invalid data → 1 failure row (reason), 1 inbox row, 0 canonical |
| `Functional/Ingestion/PoisonedMessageQuarantineTest` | quarantine record + read back |

Unit = no infra; functional = real Postgres in Docker (the host has no `pdo_pgsql`).

## 13. The interview walkthrough (order to say it)

1. **Draw Stage A**: pull command → lock → locator → rate-limit decorator → adapter (ACL) →
   one transaction: raw snapshot + signed small event = the outbox.
2. **Draw Stage B**: worker claims with `SKIP LOCKED` → signing check → handler → inbox gate →
   match → atomic LWW upsert / auto-onboard → commit → ack (delete).
3. **State the failure taxonomy**: transient → 3 retries → `failed` (replayable); domain/data →
   `ingestion_failures` (reason, no retry); poison body → `poisoned_messages` (raw, no crash).
   One sentence: *"the queue separation is the classification."*
4. **Name the guarantees**: exactly-once via inbox, atomicity via transport-as-outbox, convergence
   via LWW, isolation via SKIP LOCKED + per-supplier lock + shared rate limiter.
5. **Point at the tests** that prove each sentence.

## 14. Architecture audit — does it survive DDD + Clean + Hexagonal? (2026-11-22)

Honest self-audit, evidence-checked (`grep` over `src/*/Domain` and `src/*/Application`):

**Verdict: yes, after two fixes applied this session.**

| Layer | Rule | Status |
|---|---|---|
| `*/Domain` | zero framework/Doctrine imports | ✅ clean (only PHP built-ins like `InvalidArgumentException`) |
| `*/Infrastructure` | framework allowed; implements Domain ports | ✅ |
| `*/API` | ports only (interfaces + DTOs) | ✅ |
| `*/Application` | depends on Domain/API only | ✅ **after fixes** (was ❌) |

**The two real violations found and fixed:**
1. `IngestSupplier` and `OutboxRelay` injected `Doctrine\ORM\EntityManagerInterface` and managed
   transactions in the Application layer — infrastructure leaking upward. Fix: a
   `UnitOfWorkInterface` Domain port (`transactional(callable)`) with a `DoctrineUnitOfWork`
   implementation; the Application composes atomic writes through the port.
2. `OutboxRelay` was placed in `Application/` while being a pure transport adapter (outbox →
   broker). Fix: moved to `IngestionFeature/Infrastructure/Messenger/`.

**Defensible seams (kept, by convention):** `#[AsMessageHandler]`/`#[Autowire]` on the handler
(the Application layer is allowed the framework's edge attributes, same as the blog's Application
using Symfony Validator), and the `#[AutowireLocator]` registry (the notes' own 01-step 7 pattern).

**Documented write-ownership nuance:** `IngestSupplier` (IngestionFeature) writes
`supplier_hotel_links.raw_payload` through CatalogFeature's repository *port* — cross-feature
write by stage, the dependency direction stays Ingestion → Catalog API/ports.

## 15. Domain-write discipline — the four rules and their production names (2026-11-24)

This is the educational core of the writer refactor: instead of phase-specific comments, the code
now cites four **general rules** that every write path in this codebase follows. They are not
reactive descriptions of `CanonicalHotelWriter` — they are the learned patterns that produced it,
and they transfer unchanged to the booking SAGA (Phase 5), cancellation, and future handlers.

### R1 — Transform before you mutate (validation-first)

Anything that can fail **terminally** (parsing, validation, mapping into a typed value) must
complete before the first write. Consequence: a terminal failure leaves zero partial state
**by construction** — no rollback contract depends on statement order.

- **Our code:** `CanonicalHotelWriter::write()` first block — `links->find` + `toHotel()` (factory
  may throw `InvalidCanonicalHotelDataException`); only then the writes.
- **Production names:** *functional core, imperative shell* (Bernhardt — pure decisions first,
  effects last); *parse, don't validate* (Alexis King — the factory constructs the typed
  `CanonicalHotel` and throws on garbage at the boundary); Khorikov — *validate before you mutate,
  never throw business-rule errors mid-transaction*.

### R2 — One transaction = one atomic write unit

The transaction contains **exactly** the writes that must commit or roll back together — no reads,
no pure transforms, no terminal-failing calls inside. Consequence: the rollback set is enumerable,
and a transient failure rolls back the whole unit (gate included), so a retry re-consumes.

- **Our code:** only the `tryConsume` + `upsertLww`/`onboard` sequence runs inside the
  an explicit `UnitOfWork` transaction (Option B).
- **Production names:** *Unit of Work* (Fowler — the middleware is the commit point; business
  logic stays transaction-agnostic); short-transactions rule (network/validation outside, writes
  only inside).

### R3 — The dedupe gate commits only together with a final outcome

Success commits **gate + writes**; terminal failure commits **gate + failure record** (written by
the handler's catch, still inside the transaction); transient failure rolls the gate back with
everything. This is the at-least-once → exactly-once invariant, and it is what
`CanonicalWriteAtomicityTest` (inbox=0 mid-write) and `IngestionFailureTest` (inbox=1, failures=1,
nothing else) prove together.

- **Our code:** `NormalizedHotelEventHandler` catch inserts `tryConsume` + `failures->record` as
  one atomic pair.
- **Production name:** *outbox/inbox* — the gate+failure-record pair is a mini-outbox: the durable
  "final outcome" record that survives regardless of delivery semantics.

### R4 — Classify failures before catching

Terminal (domain/data) vs transient (infrastructure) must be distinguishable **at the catch site**;
the outcome value or the thrown class picks the fate: ack + durable record vs retry → `failed`.
The queue separation IS the classification.

- **Our code:** the writer returns a `CanonicalWriteResult` (terminal outcomes as values; R1
  catches `\DomainException` — the PHP hierarchy IS the terminal taxonomy, so a new domain failure
  extends it without touching the handler, and the kind maps via `TerminalReason`); everything
  else throws and propagates to the retry strategy.
- **Production names:** the standard transient/terminal taxonomy of queue-based processing
  (dead-letter queues, poison handling) — here applied at the application layer instead of a broker.

### Why this matters for the interview

Anyone can describe "validate then write". The signal is: this codebase **names** the pattern,
proves it with two functional tests (`CanonicalWriteAtomicityTest`, `IngestionFailureTest`), and
can map each rule to a production literature name (Bernhardt, Alexis King, Khorikov, Fowler,
outbox/inbox). That is the difference between a demo and a designed system.



## 16. Write-path hardening — the critical-review fixes (2026-11-25)

A critical review of the writer/handler pair found the following; each is now fixed and tested.

| ID | Finding (blind spot / defect) | Fix | Proven by |
|---|---|---|---|
| A1 | Concurrent onboarding race: two pull runs (different `message_id`s) consumed in parallel both read `canonical_hotel_id=NULL`, both pass their gates and insert duplicate golden records — one orphaned forever | the writer reads the link with `findForUpdate()` (`SELECT … FOR UPDATE`); the second worker blocks, sees the committed id and merges via LWW | `SupplierHotelLinkLockTest` (two raw connections + `lock_timeout`) |
| A2 | The schema was the only length validator: overlong name/city/address/coords/ids failed as "value too long" DB errors → retried forever in `failed` | `City`/`GeoPoint` VOs and the factory validate against the real column bounds; the writer guards link identity; all terminal with readable reasons | `CanonicalHotelFactoryTest`, writer unit tests |
| B1 | The terminal marker interface was convention, not enforcement — forgetting to implement it silently escaped classification | removed; R1 catches `\DomainException` — the PHP hierarchy IS the terminal taxonomy | `testAnyTerminalIngestionFailureIsHandledWithoutTouchingTheHandler` |
| B2 | `schemaVersion` was carried but never checked | unsupported version → `TerminalReason::UnsupportedSchema` | writer unit test |
| B3 | Terminal kinds were indistinguishable after the result-object refactor (free-text reason only) | `TerminalReason` enum on the result, persisted as `ingestion_failures.failure_kind` | `IngestionFailureTest` asserts the kind |
| B4 | The terminal-path gate skip silently dropped the record if the "terminal ⇒ gate not consumed" invariant ever broke | the skip logs `terminal_already_recorded` (tripwire) | — |
| C1 | Failure rows lived forever; ops could not tell open from resolved | `resolved_at` column; `markResolved()` runs on every successful write in the same tx | `IngestionFailureTest::testSuccessfulWriteResolvesTheOpenFailure` |
| C2 | `failed` could hold terminal messages (record write during an outage) | runbook in §8.1: replay is safe and idempotent | — |
| C4 | Unbounded `description`/`photos` could inflate outbox/AMQP messages | `IngestSupplier` (the normalization point) caps them: description ≤ 10k, photos ≤ 20, URL ≤ 2048, `payload_capped` warning | `IngestSupplierTest` (unit) |
| D1 | The event carried `rooms`/`amenities` the canonical model never used | removed from `NormalizedHotelEvent`; they stay in the pull-side `NormalizedHotel` for the room-type phase | compile-level (constructor) |
| D2 | A missing link row was silently onboarded with an empty `raw_payload` (provenance loss) | strict: `TerminalReason::MissingLink`; after the guard the writer uses the non-null link | writer unit test |
