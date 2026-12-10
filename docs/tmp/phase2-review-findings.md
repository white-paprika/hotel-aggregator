# Phase 2 plan — critical review: findings explained in depth

> **Status: APPLIED.** All findings below have been absorbed into the final
> `phase2-ingestion-plan.md` (v3). This file is kept as the **decision-log / rationale** — it
> answers *why* each decision was made, for design reviews and interviews.
>
> Finding → where it landed in the plan:
>
> | # | Finding | Landed in |
> |---|---|---|
> | 1 | event-carries-raw → raw-at-pull, small event | §4, §5, §7.1–7.2 |
> | 2 | missing retry / poison / failure-transport | §7.5 |
> | 3 | missing `schema_version` | §4 |
> | 4 | missing timeout budgets | §3.2 |
> | 5 | missing response validation (hollow `2xx`) | §3.3 |
> | 6 | rate limiter: Redis from day one | §3.1, §7.6, §9 |
> | 7 | single-queue bulkhead justification (+ future per-API split) | §8.2 |
> | 8 | new resolved decisions 5–7 | §14 |
> | 9 | Phase 1 `app/` skeleton critique | §15 |
>
> Read the validation notes in `~/job-interview/ service-design/` (files `00-baza.md` …
> `10-sobesedovanie.md`) side by side.

## 0. How the review was done

The validation material is a set of interview-prep notes for *"a Symfony monolith that accepts an
order and talks to several external APIs"* (`acme` = payment, `depot` = warehouse). Their running
example is outbound and interactive; ours is inbound and batch — but the **mechanisms transfer
one-to-one**, because both systems do the same thing at their core:

- translate several heterogeneous external contracts into one internal model (their
  `OrderProviderInterface` = our `CatalogSourceInterface`),
- move slow external work off the request path (their `202` + worker = our pull + consumer),
- survive at-least-once delivery (their inbox + idempotency key = our `ingestion_inbox`),
- keep one partner's failure from poisoning the others (their bulkheads = our per-supplier
  isolation),
- never let supplier vocabulary leak past the adapter (their anti-corruption layer = ours).

The review went section by section through the v1 plan and checked each mechanism against the
notes' rules. Seven real gaps were found (findings 1–7), plus a set of honest criticisms of the
Phase 1 `app/` skeleton (§9). Everything else was **validated as already correct** (§10).

---

## 1. The event-carries-raw design violated "small messages" and the transport note

**The question this finding answers:** *when a supplier hotel is pulled, where does its raw JSON
get stored — in the queue message, or in the database?* Everything else follows from that one
choice.

**The notes.** `04-dostavka-soobshchenij.md` step 2 ("Transactional outbox") says: the order and
the *fact that work must be sent* commit in one database transaction; and crucially — *"If the
Messenger transport is Doctrine, inserting into `messenger_messages` inside that same transaction
already is an outbox: the table is the queue."* Step 10 adds the message-shape rule: *"I do not
serialize a whole entity onto the queue"* — a message carries an id and a version, and the worker
reloads fresh state.

### BEFORE — "event-carries-raw" (the v1 draft)

The queue message is a fat envelope: normalized fields **plus the whole raw JSON** of the hotel.

```
STAGE A — pull (CLI command)                          STAGE B — consumer (worker)

  adapter reads S1 page:                                    reads the message:
  "S1-H-000001" ──► build event
                    ┌─────────────────────────┐             ┌──────────────────────────────┐
                    │ message_id              │             │ 1. inbox insert (dedupe)    │
                    │ supplier_code           │             │ 2. match                     │
                    │ supplier_hotel_id       │             │ 3. canonical_hotels  upsert  │
                    │ name, city, coords …    │  ────────▶  │ 4. supplier_hotel_links      │
                    │ rooms[]                 │   QUEUE     │      raw_payload  ← from the  │
                    │ RAW_PAYLOAD  ◄── big!   │             │      message, copied to DB   │
                    └─────────────────────────┘             │ 5. link FK                   │
                                                           └──────────────────────────────┘
  pull writes: 1 row (the queue)                           consumer writes: canonical + link + inbox

  RAW DATA LIVES IN: the queue message, until consumed.
```

### AFTER — "raw-at-pull" (the corrected design)

The raw JSON is stored **once, at pull time**, in the link table. The queue carries only a small
message; the consumer reads the raw back from the table it was already written to.

```
STAGE A — pull (CLI command): ONE TRANSACTION              STAGE B — consumer (worker)

  adapter reads S1 page:
  "S1-H-000001" ──►                                            
   ┌─────────────────────────────────────────────┐           ┌──────────────────────────────┐
   │ 1. upsert supplier_hotel_links              │           │ reads the small message      │
   │      raw_payload = <full JSON> ◄── big,     │           │ 1. inbox insert (dedupe)    │
   │      match='auto', conf=1.0, FK=NULL        │           │ 2. match                     │
   │ 2. dispatch event                           │           │ 3. canonical_hotels  upsert  │
   │      message_id, version, ids, updated_at,  │ ────────▶ │ 4. supplier_hotel_links      │
   │      name, city, coords, rooms[]            │   QUEUE   │      .canonical_hotel_id = X  │
   │      (small — NO raw)                       │           │      (raw_payload is ALREADY │
   │                                             │           │       there from stage A)    │
   │  both rows commit together:                 │           └──────────────────────────────┘
   │  same DB connection, same transaction       │
   │  (Doctrine transport = the outbox)          │
   └─────────────────────────────────────────────┘
   pull writes: link row + queue row (atomic)             consumer writes: canonical + FK + inbox

  RAW DATA LIVES IN: supplier_hotel_links, from the moment of the pull.
```

### What actually changes

| | BEFORE (raw in event) | AFTER (raw at pull) |
|---|---|---|
| Who stores the raw JSON | the consumer (copies it out of the message) | the pull (writes it directly to the link row) |
| Copies of the raw JSON | **2** while the hotel is queued (queue + table after consume) | **1**, always |
| Queue row size | big (rooms, amenities, photos per hotel) | small (ids + normalized fields) |
| Re-ingestion diff | impossible — raw is gone once the queue drains | possible — `raw_payload` persists; next pull compares `updated_at`, skips unchanged hotels |
| Pull's writes | 1 row (queue) | 2 rows (link + queue) — **but atomic**, see below |
| Matches the transport note | no | yes |

### Why the "two writes" in AFTER is not a dual-write

The obvious objection to AFTER: *"the pull now writes two rows — isn't that the dual-write
problem?"* No, and the reason is the project's own transport decision:

- Both rows live in the **same Postgres** (`app-db`).
- The Doctrine messenger transport writes `messenger_messages` **on the same connection** as the
  link upsert. Wrap both in one transaction → they commit together or not at all.
- That is exactly the notes' outbox observation: *"inserting into `messenger_messages` inside that
  same transaction already is an outbox: the table is the queue."*

So BEFORE solved a dual-write problem that didn't exist (the queue write was always single), and
paid for it by putting a big JSON blob into every queued message. AFTER has two writes, but they
are one atomic unit — the crash-between-writes hole does not exist.

### Benefits, trade-offs, rationale

**Benefits of AFTER**

1. **Small messages** — the queue is the table we poll with `SKIP LOCKED`; keeping its rows thin
   keeps the consumer fast. At S1's "millions of hotels" persona this is the difference between a
   table of id-sized rows and a table of multi-KB JSON documents.
2. **Raw stored once** — no duplication between queue and link table, no copy-back logic in the
   consumer.
3. **Diff source works** — `raw_payload`'s second job (re-ingestion diff: compare the stored
   snapshot's `updated_at` to the fresh page and skip unchanged hotels) only works if the raw is
   in the DB *before* enqueueing. It's a future optimization, but the design keeps the door open.
4. **Matches the authoritative transport note** (`build-plan.md`), whose ownership table already
   says "Ingestion writes `supplier_hotel_links` (incl. raw snapshots)".

**Trade-off accepted**

- Two writers touch `supplier_hotel_links` now: the pull writes the raw snapshot; the consumer
  writes `canonical_hotel_id` + `match_*`. This is not a single-writer violation — it is
  **ownership by stage/column**, which is what the transport note's table means ("Ingestion owns
  raw, Aggregator owns canonical"). §5 of the plan documents it explicitly.

**Rationale, in one sentence:** the raw snapshot and the event have different lifecycles — the
raw must *persist* (it is provenance + diff source), the event must *flow* (it is a small,
versioned command) — so they should live in different places: the raw in the table at pull time,
only the small event on the queue.

---

## 2. Missing: retry policy, poison messages, and a failure transport

**The notes.** `00-baza.md` step 14: a transient error returns to the queue later; *"a poison
message fails on every attempt… After the cap, the message goes to the failure transport. The
normal worker does not consume it."* `03-ustojchivost.md` step 1: *"A retry repairs a transient
failure. A retry of a business refusal only spends quota"* — failures are classified before retry
is configured. `04` step 6: the retry policy lives on the transport (`RedeliveryStamp`,
`DelayStamp`), the handler just throws.

**What the v1 draft said.** Nothing. §7 had an idempotency gate and a failure matrix, but no
attempt cap, no retry strategy, no failure transport, and no classification of *what* should be
retried. A malformed event would have looped forever in the worker, blocking every event behind
it — the exact "poison message occupies a worker forever" failure the notes warn about.

**What the corrected design says (§7.5).** A classification table drives the policy:

| Class | Example | Fate |
|---|---|---|
| Transient | DB lock timeout / deadlock, connection blip | Messenger retry (cap: 3 attempts, multiplier 2, jitter) |
| Poison | malformed event, unknown `schema_version`, missing required field | ack + log + metric — never retried |
| Contract | hollow `2xx`, malformed scroll page | caught at the adapter in Stage A, never reaches the consumer |

Plus a `failure_transport` (`failed`, its own Doctrine queue) that receives messages after the
attempt cap; the normal worker never consumes it; replay is manual and safe because the handler is
idempotent (inbox + upsert). Two explicit negative rules: **no `RetryableHttpClient`** in adapters
(one message = one HTTP attempt; client retries × queue retries multiply calls) and **no `usleep`
in the consumer** (the queue holds the pause, the worker stays free).

Why "ack + metric" for poison instead of sending it to the failure transport: a poison event has
zero chance of succeeding on replay (the body is broken), so parking it in `failed` and paging a
human is noise; counting it and alerting on the counter is the honest signal. The failure
transport is reserved for *transient* errors that exhausted the cap — those may still succeed
after the cause is fixed.

---

## 3. Missing: `schema_version` on the event

**The notes.** `04` step 10 and `01` step 12: *"Messages are contracts."* A message can sit in the
queue while a new producer deploys. The deployment rule: **deploy the reader that understands both
versions first, then the writer of the new version** — otherwise the queue tail becomes a batch of
poison messages. The message must therefore carry `schema_version` from day one, and the reader
must tolerate unknown fields.

**What the v1 draft said.** The event had no version field at all.

**What the corrected design says (§4).** `schema_version` is on the event contract now, not added
"when we need it later". The "later" case is exactly when it's too late: adding a field to a
message that a deployed consumer can't read is what creates poison. The field costs one int today
and makes every future contract change a choreographed deploy instead of a queue outage.

---

## 4. Missing: explicit HTTP timeout budgets per supplier

**The notes.** `00-baza.md` step 11: two budgets — *"a short one covers opening a connection to a
dead host; a separate one covers a connection that opened and then stopped sending bytes."* Step
8/`05` step 2: *"A client default of tens of seconds turns even a 'short' step into a long one"*
— a worker holding a message for a 60s default timeout occupies a consumer and a DB connection for
the whole wait.

**What the v1 draft said.** The plan mentioned rate limits but never timeouts — the adapters would
have inherited Symfony HttpClient's defaults (idle `timeout` from PHP's `default_socket_timeout`,
often 60 seconds). A hung supplier page fetch would stall the pull for a minute per page.

**What the corrected design says (§3.2).** Each supplier gets a **scoped HttpClient**
(`s1.client`/`s2.client`/`s3.client`) with explicit budgets from the supplier contract: Symfony's
`timeout` (idle gap between bytes) and `max_duration` (cap on the whole call). For a dead host the
connect cap is set through `CURLOPT_CONNECTTIMEOUT_MS` (Symfony has no first-class
`connect_timeout`). And per the retry rule, no `RetryableHttpClient` — a failed page fetch aborts
the pull, and "run the command again" is the batch's retry loop.

---

## 5. Missing: response validation — hollow success is a contract error

**The notes.** `02-kontrakt-integracii.md` step 8: *"A successful HTTP status is not a successful
operation."* The adapter checks the status code, the JSON schema, and required fields; *"an empty
body on `2xx` breaks the contract"* — and `09-testy.md` step 3 insists a hollow-`200` fixture
exists precisely because "that never happens" is where orders get wrongly marked done.

**What the v1 draft said.** The adapters were specified as "parse the page into normalized
records" — no statement about what a malformed record or a hollow page means.

**What the corrected design says (§3.3).** Transport and meaning are checked separately:

- status code, then shape/required fields,
- hollow `2xx` → **contract error** (never success),
- unknown fields → tolerated (ignored — forward compatibility, the flip side of `schema_version`),
- malformed record *inside* a dump page → counted + logged with `supplier_id` + **skipped** (one
  bad line must not abort a million-row dump);
- malformed *scroll page* (whole-page shape) → contract error → retry the page / abort per policy.

Why the two differ: a dump line is one hotel among millions (skip it, reconcile later via
point-lookup); a scroll page is the transport itself — if the page shape is broken you can't trust
anything downstream of it, so aborting is honest.

---

## 6. The rate limiter: shared Redis from day one, not "local until we scale"

**The notes.** `03` step 5 / `05` step 5: *"One PHP process's memory is invisible to other pods. A
counter in one process does not hold the global limit."* The canonical answer is shared storage
(Redis) — a local counter is only defensible with an extra "one process per resource" argument,
and that argument has to be re-proven every time the topology changes.

**What the v1 draft said.** "Adapters throttle pre-emptively" — an in-process throttle — without
saying why that's safe. Under interview pressure this is exactly the question: *"you have N
workers, what's the real limit?"*

**The first correction (v2.0)** said: local throttle is honest *because of the per-supplier pull
lock* (one process pulls a given supplier ⇒ a local counter is the true global limit), with the
trigger "moves to Redis when pulls scale".

**The final decision (v2.1, agreed with the owner).** Skip the conditional entirely. The limiter
and the per-supplier pull lock are **shared in Redis from day one**:

- `symfony/rate-limiter` + `RedisStore`, one key per supplier (`rate_limit:s1`…), as a **decorator
  around the `CatalogSource` port**;
- `symfony/lock` + `RedisStore` for the per-supplier pull lock (`pull:{supplier_code}`);
- future breaker state (Phase 4) uses the same Redis pattern — no change of heart later.

**Why this wins, even though it's strictly unnecessary today:**

1. **Fewer questions, not more machinery.** The Redis round-trip per page fetch is noise next to
   an HTTP call. What it buys: the answer to "how do you enforce the limit with N processes?" is
   *"it's in Redis, always was"* — not *"well, currently we have a lock that guarantees one
   process, but when we scale we'd have to move it…"*. The notes' own framing is that shared state
   is the default and local state is the exception you must defend.
2. **No topology-coupled invariants.** The correctness of the throttle stops depending on the
   number of pull processes. Scheduler + replicas can land without touching the limiter.
3. **Redis is already our infra.** `redis` service + `REDIS_URL` exist; Phase 3 (cache) and
   Phase 5 (idempotency) will use the same Redis, so the pull is not the first or last tenant.
4. **One consistent story.** Lock in Redis, limiter in Redis, later breaker in Redis — the
   "shared state lives in shared storage" sentence covers the whole design.

**The honest degradation note (kept):** the pull now depends on Redis; if Redis is down, the pull
fails fast and is re-run. That is acceptable because Redis is core infra for this system, not an
optional add-on.

---

## 7. The single `ingestion` queue needed a bulkhead justification

**The notes.** `03` step 6 ("Bulkhead") and `04` step 7: *"One queue called 'everything external'
is dangerous: a pile of shipments with a 10 second timeout holds the slots where payments should
run."* The rule: one transport and one consumer pool per external API, because a slow partner's
messages block the queue for the healthy ones.

**The tension in our design.** All three suppliers share ONE `ingestion` transport and ONE
consumer. On the surface this looks like the exact anti-pattern the notes forbid.

**Why it's actually correct — and why that must be said out loud (§8.2).** The notes' bulkhead
rule exists because their consumers **make partner HTTP calls**, so a slow partner stalls the
queue. Our Stage B consumer is **DB-only**: it reads a message and writes canonical rows, never
touching a supplier. Partner HTTP lives entirely in Stage A (the pull), which is already
per-supplier (one command per supplier, one lock, one throttle). So the queue is homogeneous —
every message costs the same local DB transaction, and no supplier can stall another at consume
time. The honest framing in the plan: *"if Stage B ever calls a supplier (it should not), that is
the trigger to split transports per supplier."* That is the bulkhead argument made explicit
instead of assumed.

### 7.1 How this extends when outbound APIs arrive (notifications, payments, bookings)

The moment a *consumer* makes external HTTP calls, the notes' bulkhead rule applies in full: one
transport, one consumer pool, one retry policy, and one failure queue **per external API** — a slow
payment API must never occupy the consumers that deliver notifications, and vice versa.

Applied to this project, the real outbound consumers arrive in later phases: the three supplier
booking APIs (Phase 4/5 saga) and possibly a notification service. Each gets:

| Concern | Doctrine-transport realization |
|---|---|
| Per-API queue | one transport per API: `doctrine://default?queue_name=<api>` — logical queues in the **same** `messenger_messages` table |
| Per-API consumer pool | separate `messenger:consume <api>` processes/containers (own scaling, prefetch, memory limits) |
| Per-API retry | one `retry_strategy` per transport (payments back off longer and honor `Retry-After`; notifications cap lower) |
| Per-API failure queue | `doctrine://default?queue_name=failed_<api>` |
| Per-API breaker/limiter | Phase 4 decorators, shared state in Redis (§6) |

**And the outbox part of the question — "2 outbox tables, right?" — no.** The outbox is **one
mechanism**, not one-per-API:

- With the Doctrine transport (our choice) there is **no outbox table to build at all**: the
  `messenger_messages` insert joins the business transaction and the table *is* the outbox
  (notes 04-step 2). N APIs = N `queue_name` values in that one table.
- If we ever switch to RabbitMQ (the extraction trigger), we add **one** outbox table + **one**
  relay process; the relay routes rows to the N per-API exchanges. Still one outbox table — the
  per-API split happens at publish time, not in storage.
- Separate outbox tables per API would only be justified by genuinely different lifecycles
  (retention, cleanup, relay scaling per API) — a deliberate exception, never the default.

---

## 8. New resolved decisions the review forced

Three decisions were not in the original §13 because the gaps weren't visible yet. They are now
resolved (§14, items 5–7):

5. **Raw snapshot location** — written by the pull into `supplier_hotel_links.raw_payload`; the
   event stays small. (Finding 1.)
6. **Retry & poison** — Messenger retry strategy with a cap + `failure_transport`; poison acked
   and counted. (Finding 2.)
7. **Rate limiter & lock state** — shared in Redis from day one (`symfony/rate-limiter` /
   `symfony/lock` + `RedisStore`), not "local until we scale". (Finding 6.)

---

## 9. Honest review of the Phase 1 `app/` skeleton

The same notes applied to the code we already committed. Seven findings, six actionable.

### 9.1 Empty marker interfaces are dead code

`Gateway\Port\SupplierClient`, `Gateway\Port\CancellationClient`,
`BookingFeature\API\Service\BookingServiceInterface` are interfaces with **no methods**. The notes
prescribe the opposite shape — **narrow per-operation ports**, `01` step 8:

```php
interface OrderSubmitter   { public function submit(ProviderOrder $order): ProviderReference; }
interface ProviderStatusReader { public function read(ProviderReference $reference): ProviderStatus; }
interface OrderCanceller  { public function cancel(ProviderReference $reference): void; }
```

*"A use case depends only on the port it calls. A wide interface forces an empty method or a
'not implemented' exception."* An empty marker commits to nothing and encodes nothing — it's
YAGNI dead code that will be replaced anyway when the real contracts are known (Phase 4 for the
gateway, Phase 5 for booking). **Queued correction:** delete the markers; define the narrow ports
with real signatures when those phases land. (Phase 2 fills `CatalogSourceInterface` for real,
which is legitimate — it's this phase's port.)

### 9.2 `RoomTypeDto` is an unused placeholder

`src/CatalogFeature/API/DTO/RoomTypeDto.php` has no producer and no consumer — it exists only
because the Phase 1 plan listed it. FR-2 (room listing grouped by canonical type) is Phase 3.
**Queued correction:** delete it or move it into Phase 3's work.

### 9.3 `JsonProblemSubscriber` leaks internals in `detail`

It returns `detail => $throwable->getMessage()` for every exception. Notes `06` step 7: *"The
client of our API does not receive the partner's raw response… Outward, we send our code and our
sentence. Their stack trace and their internal `error_code` expose their system."* Internal
exception text is the same leak class. Fine in dev; **queued correction:** in prod, `detail` is
redacted to a generic sentence (or dropped), leaving `type/title/status`.

### 9.4 No `integration` log channel

Notes `07` step 4: integration logs are a **separate channel** with structured fields
(`provider`, `order_id`, `attempt`, `outcome`), a processor that strips secrets, and one sentence
shape per attempt. Phase 2 adds this channel for the ingestion flow (§10 of the plan) — the
sims' structured `supplier_id/endpoint/outcome` convention is our template, per NFR-6.

### 9.5 `messenger.yaml` uses `auto_setup=1`

The Doctrine transport auto-creates `messenger_messages` on first use — convenient for the
skeleton, but the queue schema is infrastructure that belongs in a versioned migration (notes
`04` step 5 treat the transport tables as first-class schema). **Queued correction** (§11): the
Phase 2 schema migration also creates the transport + failure tables and `auto_setup` goes away.

### 9.6 Functional tests run on SQLite, but Phase 2 needs Postgres

Phase 1's functional tests boot the kernel on SQLite (host has no `pdo_pgsql`). Phase 2's
semantics are Postgres-specific — `INSERT … ON CONFLICT DO UPDATE … WHERE excluded…`,
`FOR UPDATE SKIP LOCKED`, JSONB — so the idempotency/upsert tests can't run meaningfully on
SQLite. **Queued correction** (§12): Phase 2 functional + idempotency suites run in Docker
against `app-db`, like the sims' E2E.

### 9.7 What held up (no changes needed)

Layering (`API/Application/Domain/Infrastructure`), the container wiring (aliases as hexagonal
seams), `/health` as the degraded-probe contract, FrankenPHP worker mode, the two-runtime split,
and the git-baseline workflow all survived the review intact.

---

## 10. What the notes *validated* (the parts that were already right)

| Our design | Notes principle | Where |
|---|---|---|
| `message_id` inbox in the same transaction as the effect | 04-step 3: "consumer writes a unique message id in the same transaction as the business effect" | our §7.3 |
| Doctrine transport = outbox, no relay | 04-step 2 | our §7.2 |
| Upsert-by-natural-key as the backstop behind the inbox | 04-step 3 two-layer protection | our §7.3 |
| Atomic `ON CONFLICT … WHERE excluded.updated_at > …` | 05-step 7 optimistic concurrency: never read-then-write | our §7.4 |
| Adapters as ACL (supplier errors stop at the adapter) | 01-step 3 | our §2, §3.3 |
| Decorators for cross-cutting concerns (throttle around the port) | 00-step 5, 01-step 10 | our §9 |
| Per-supplier pull lock + concurrent Stage A ∥ B | 03-step 10, 04-step 9 | our §7.6 |
| Money as decimal strings, never float | 05-step 8 | our §3.4 |
| UUIDv7 time-ordered ids | consistent with the index-discipline spirit of 05-step 7 | our §4 |
| Batch work never on the request path; two runtimes split on four axes | 01-step 1, 05-step 1 | our §8.2 |
| Manual pull now, Scheduler later — scheduling is a trigger swap | 08-step 8 | our §8.5 |
| No secrets in messages/logs; tokens from env in the adapter | 06-step 1 | our §9 notes |

The review's conclusion: the plan's *shape* was sound; its *operational depth* (delivery
semantics, retries, timeouts, versioning, validation) was thin in exactly the places the notes
say interviewers probe. v2 of the plan closes those holes.
