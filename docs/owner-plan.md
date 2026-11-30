# Owner's plan (written from the Symfony docs, 2026-11-22) + validation notes

> The owner's own architecture plan, derived independently from the Symfony Messenger docs.
> Validated against the implementation on 2026-11-22 (see `decision-log.md` 21:58Z). The verdict:
> ~90 % identical to what is implemented; three deliberate differences, explained below.

## The plan (verbatim)

### Ingestion
1. ingestion service calls Supplier API => gets page of hotels to process. Supplier API pull is
   locked by supplier id - no 2 parallel api calls of the same supplier (makes no sence)
2. For each hotel - supplier_hotel_links (raw payload) + outbox message (with unique message id +
   supplier_hotel_links id, keep it small, handler should get data from supplier_hotel_links to
   write canonical) atomically
3. Message Payload - DTO, also used in Handler

### Writing canonical
- async rabbitmq
- Multiple consumers, restarted by supervisor. Start consumers with `messenger:consume --limit=N`
  to prevent memory leaks
- Use `--failure-limit`
- Deduplicate message handling using locks (Redis store)
- Handler takes raw payload from supplier_hotel_links and creates canonical hotel
- Message should have schema versions
- 3 Types of errors:
  1. Message serialization error — discards message from the queue (verify). Decide: store in
     `poisoned_messages` / log+discard / discard silently.
  2. Unrecoverable Domain errors — move to a `dead_letter_message` postgres table.
  3. Recoverable errors (deadlock etc) — retry.
- Graceful shutdown
- Add jitter in transport retry configuration

### Open questions (asked)
1. At which moment should the outbox be published to Rabbit?
2. How do we start ingestion commands?
3. Does lock-dedup prevent parallel handling of the same message by 2 consumers? What about
   another message for the same hotel after the first is acked? (LWW seems sufficient.)
4. If consuming stops via `--failure-limit`, what next? (Supervisor restarts — pointless?)
5. Explain graceful shutdown in Symfony Messenger.
6. `poisoned_message` / log+discard / discard silently for serialization errors?
7. Recoverable-after-3-retries AND unrecoverable domain exceptions both land in the failure
   transport — a problem for manual enqueuing?
8. Add `inbox_message` for idempotency? (Unnecessary for hotel ingestion, right?)

### Check later (payment queues)
- forcing-retrying · writing-idempotent-handlers · securing-messages-with-signatures ·
  long-running handlers (closing connections)

## Validation (how each point maps to the implementation)

| Plan point | Implementation |
|---|---|
| Pull locked by supplier id | `symfony/lock` key `pull:{code}` (Redis) in `IngestionPullCommand` |
| raw + outbox atomically | `IngestSupplier`: `wrapInTransaction { links.upsertRaw + outbox.append }` |
| Message payload = DTO shared by pull + handler | `NormalizedHotelEvent` (`CatalogFeature/API/Event`) |
| async RabbitMQ, multiple consumers supervised | AMQP `canonical` queue, `aggregator-worker` container, `restart: unless-stopped`, `--time-limit=3600 --memory-limit=96M` |
| schema version | `NormalizedHotelEvent::SCHEMA_VERSION = 1` |
| 3 error classes | poison → `poisoned_messages`; domain (`\DomainException` caught in R1, kind = `TerminalReason`) → `ingestion_failures`; transient → retry 3× → `failed` |
| dedup locks | `deduplicate_middleware` exists in the bus (lock installed); we use the DB inbox (`ON CONFLICT DO NOTHING`) instead — atomic and strictly stronger |
| graceful shutdown | Worker handles SIGTERM/SIGINT out of the box (finish current message, stop, exit); relay has `pcntl` stop-flag |
| jitter | Symfony default `0.1` = ±10 % (NOT full jitter); custom strategy deferred |

### The three deliberate differences
1. **Event carries normalized fields, not just ids.** `supplier_hotel_links` stores the *raw*
   supplier JSON; an id-only event would make the consumer re-parse supplier vocabulary — breaking
   the single normalization point. (Alternative tabled: normalized columns on the link table +
   id-only event — not chosen.) **Owner validated 2026-11-22: keep as is.**
2. **Unrecoverable domain errors → `ingestion_failures`, not the failure transport** (answers the
   owner's question 7: yes, the docs' `UnrecoverableExceptionInterface` route mixes replayable and
   unreplayable failures in `failed`; queue separation avoids it). **Owner validated 2026-11-22:
   keep as is.**
3. **Inbox kept** (question 8: not load-bearing for the LWW hotel handler, but observable, cheap,
   and required for Phase 5 booking).

### The two ingestion commands — `ingestion:pull` vs `ingestion:relay` (what runs when)

They are **different processes doing different stages**; the outbox table is the handoff between
them.

| Command | Kind | Runs where | Trigger | What it does |
|---|---|---|---|---|
| `ingestion:pull {s1\|s2\|s3}` | **one-shot batch** (exits when done) | `supplier-ingestion` container, ad-hoc: `docker compose run --rm supplier-ingestion php bin/console ingestion:pull s1` | **a human** now; later cron / Symfony Scheduler (a "trigger swap" — the command itself never changes) | takes the per-supplier Redis lock (`pull:{code}`), streams supplier pages through the rate-limited adapter, and per hotel writes `supplier_hotel_links.raw_payload` + an `outbox_messages` row **in one transaction**, then exits |
| `ingestion:relay` | **resident daemon** (runs forever) | `supplier-ingestion` container, as its **entrypoint** (`docker/ingestion-entrypoint.sh` = migrate, then `exec php bin/console ingestion:relay -vv`) | **container start** (compose) | loops: claims pending outbox rows (`SELECT … WHERE published_at IS NULL … FOR UPDATE SKIP LOCKED`), publishes each payload to RabbitMQ (`canonical` queue), marks `published_at`; sleeps ~1 s when the outbox is empty; stops on SIGTERM/SIGINT |
| `messenger:consume ingestion` | **resident daemon** | `aggregator-worker` container, as its entrypoint | **container start** (compose) | consumes the RabbitMQ queue → `NormalizedHotelEventHandler` → canonical write → ack |

The chain: `pull` (manual/scheduled) → outbox rows → `relay` (always running) → RabbitMQ →
`consume` (always running) → canonical tables.

**Who starts/restarts these processes (no supervisord):** one process per container, the
entrypoint's `exec` makes PHP **PID 1**, and Docker's `restart: unless-stopped` is the supervisor:

- start on boot → Compose runs the entrypoint (which runs idempotent migrations first);
- restart after crash / `--time-limit=3600` / `--memory-limit=96M` exit → Docker restart policy;
- graceful stop (`docker compose stop`) → SIGTERM → PID 1 finishes the current message and exits.

supervisord/s6 inside a container would only be needed for *multiple* resident processes in one
container — deliberately avoided (plan §8.3).

**Runtimes (same image, three processes):** `aggregator` = FrankenPHP worker mode (the only
container with HTTP); `aggregator-worker` and `supplier-ingestion` are **plain PHP CLI** processes
(`messenger:consume` / `ingestion:relay`) — they have no HTTP surface, so FrankenPHP would be
dead weight there; the compose `command:` simply overrides the image's default `frankenphp run`.

### Why this division — the rationale in full

Three containers are not decoration; each answers one of the four boundary axes
(design-framework §5):

| Axis | `aggregator` (web) | `aggregator-worker` (consumer) | `supplier-ingestion` (relay + pull) |
|---|---|---|---|
| **Direction** | outbound interactive (user requests) | inbound batch (canonical write) | inbound batch (publish side) |
| **Latency budget** | milliseconds (p99 < 300 ms) | minutes (nobody waits) | minutes (nobody waits) |
| **Scaling signal** | request load | queue depth (`--scale aggregator-worker=N`) | outbox backlog / supplier rate limits |
| **Failure handling** | breaker + deadline + stale fallback | retry 3× → `failed` | at-least-once publish, park in outbox if the broker is down |

**Why each process gets the runtime it has:**

1. **`aggregator` = FrankenPHP worker mode.** It is the *only* process that accepts HTTP, and the
   only one on a user-facing latency budget. Worker mode keeps the Symfony kernel resident so
   requests are handled, not booted. FrankenPHP exists solely for this container.
2. **`aggregator-worker` = plain PHP CLI.** `messenger:consume` has no HTTP surface — Caddy/FrankenPHP
   would be dead weight, so it's just `php bin/console`. It is its own container because the
   canonical write is **batch** work: co-locating it with the web process would mix two
   latency/retry regimes, couple web scaling to queue scaling, and force a supervisor (§8.3
   anti-pattern). It sits on the *aggregator side* because the consumer writes canonical —
   aggregator-owned tables — even though the shared DB means it *could* run anywhere.
3. **`supplier-ingestion` = plain PHP CLI, relay resident + pull one-shot.** The relay must be
   resident (the outbox drains continuously; it is the only thing allowed to publish to the
   broker). The pull is a bounded batch — one-shot by nature — and shares the same container
   because it is the same stage: `docker compose run` starts a *second, temporary* instance of
   the same container image just for the pull, then it exits. Two processes never run as
   residents here.

   **How the pull actually runs (the "second instance" bit, precisely):** a compose *service* is
   not a container — it is a template. The `supplier-ingestion` service has one long-running
   container whose entrypoint runs the relay. Running the pull does **not** inject a second
   process into that container; instead `docker compose run --rm supplier-ingestion php
   bin/console ingestion:pull s1` starts a **separate, temporary container** from the same image
   (command overridden, `--rm` deletes it on exit). So:
   - the relay container never has two processes (no supervisor, PID 1 stays clean);
   - the pull and the relay are fully isolated processes that coordinate only through the shared
     DB (outbox rows) and Redis (pull lock, rate limiter);
   - they can overlap in time safely — the pull writes outbox rows, the relay ships them, both
     at-least-once/idempotent.
   (`docker compose exec …` would run *inside* the relay container — works, but it's the
   two-processes-one-container shape we avoid; use `run --rm`.)

**Why one image for all three:** the modular monolith — one codebase, one image, N commands. The
runtime difference is only the compose `command:` override; deploys stay consistent and write
ownership is enforced *in code* (which use case writes what), never by container topology.

**What the division buys you when things go wrong:** a retry storm in the consumer can't touch the
web or the relay; a slow request can't eat consumer capacity; a broker outage parks messages in
the outbox while the consumer keeps working the queue that already reached it.

**Why the relay is a separate process.** RabbitMQ is *outside* the DB transaction, so the pull
cannot publish inside its transaction without the dual-write hole (crash between commit and
publish = lost message). The relay decouples "write durably" from "publish to broker": the pull
only writes the DB (atomic), the relay only publishes (at-least-once — a crash between publish and
mark re-publishes, and the consumer's inbox absorbs the duplicate). The pull stays one-shot because
its work is a bounded batch; the relay is resident because the outbox must drain continuously.

### Answers to the numbered questions (full)

**1. At which moment should the outbox be published to Rabbit?**
By the **relay**, never from the pull. RabbitMQ is outside the DB transaction, so publishing
"right after commit" is the dual-write hole (crash between commit and publish = lost message).
The relay: claim (`FOR UPDATE SKIP LOCKED`) → publish → mark `published_at`. A crash between
publish and mark re-publishes the same row — the consumer's inbox absorbs the duplicate
(at-least-once). See the commands table above.

**2. How do we start ingestion commands?**
`docker compose run --rm supplier-ingestion php bin/console ingestion:pull s1` (one-shot,
manual). The relay and the consumer start automatically with their containers (entrypoints).
"Every N minutes" is a trigger swap — cron or Symfony Scheduler later — the command never changes.

**3. Lock-dedup vs a second message for the same hotel.**
Locks dedupe **the same message** being handled by two consumers *concurrently* (before ack).
A second message for the same hotel (different `message_id`, different lock) is **not** deduped —
and that's correct: hotels can be re-ingested; LWW converges. Our inbox (unique `message_id`,
`ON CONFLICT DO NOTHING`) covers redelivery dedupe atomically and is strictly stronger than
lock-based dedupe for at-least-once.

**4. What happens after `--failure-limit` stops the worker?**
The worker exits; the supervisor restarts it; if failures persist it stops again — the visible
flapping *is* the alert ("fail loudly, don't retry forever"). It's belt-and-braces: the retry
strategy + `failed` transport already bound retries. Most useful in CI to catch a broken deploy.
Not wired in our compose (optional).

**5. Graceful shutdown in Symfony Messenger.**
The Worker subscribes to SIGTERM/SIGINT (`stop_worker_on_signals`, default both): on signal it
**finishes the current message**, stops fetching new ones, acks, and exits. `docker stop` sends
SIGTERM → clean exit. A kill mid-handle is repaired by redelivery + inbox. Deploys: set
`terminationGracePeriodSeconds` (k8s) longer than one attempt's duration. Our relay implements
the same idea with its own `pcntl` SIGINT/SIGTERM → stop-flag.

**6. Serialization errors: poisoned / log+discard / silent.**
Chosen: **durable quarantine** (`poisoned_messages`: raw body + headers + reason + `body_hash` +
`occurred_at`). Silent discard hides corruption of our own pipeline; log-only loses the body you
need to diagnose *what* was broken. Bonus: with `PoisonTolerantSerializer` the bad message is
**acked** (substituted `PoisonMessage`), so it never requeues in a loop.

**7. Recoverable-after-3 and unrecoverable both in `failed`?**
Yes — that's the flaw in the docs' `UnrecoverableExceptionInterface` approach, and why we don't
use it: domain errors are caught in the handler and written to `ingestion_failures` (with the
reason) and acked, so **`failed` contains only transients** and `messenger:failed:retry` is always
safe. Trade-off: domain errors aren't replayable from `failed` — but they're unrecoverable by
definition.

**8. Inbox for idempotency — unnecessary for hotels?**
Mostly correct: for the current LWW handler, a redelivered message finds the link FK set → LWW
upsert → same result even without the inbox (natural-key convergence). The inbox is kept because
it is cheaper (no-op before any work), observable (rows = proof of exactly-once), and
**non-negotiable for Phase 5 bookings** ("don't charge twice" has no natural-key convergence).

**Jitter note (from the plan's bullet).** Symfony's `jitter: 0.1` = ±10 % wobble around the
computed delay — **not** full jitter (AWS's `random(0, cap)`). At one consumer it's irrelevant;
a custom full-jitter `RetryStrategyInterface` is a deferred production item.
