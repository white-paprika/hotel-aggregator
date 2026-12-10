# Outbox relay: publishing inside the DB transaction — explanation, options, tradeoffs

> **Status update (2026-11-27): Option B with lease renewal is IMPLEMENTED** (see
> `docs/decision-log.md`). Option A below is the former shape; the design rationale, the
> two-masters analysis, and the reopen triggers remain the living record of why.

## 1. The current shape (Option B + lease renewal, implemented)

```php
tx1: claimLocked(limit, expiry)   — pending AND (unclaimed OR lease expired), claimed_at stamped,
     SQL-side now(), FOR UPDATE SKIP LOCKED → commit (short transaction)
loop: for each row: decode (whitelist) → drop corrupt payloads as "done"
     send() — OUTSIDE any transaction; per-message success tracking ($publishedIds)
     lease renewal: every T seconds → renewClaim(pending ids) (time-only — a message-count
     trigger was removed: it fired only in fast batches where renewal is pure overhead)
     fail-fast on first send error (remaining rows stay leased)
tx2: markPublished($marked) — ONLY the ids actually sent or dropped
```

Config: `RELAY_BATCH_SIZE=200`, `RELAY_CLAIM_EXPIRY_SECONDS=30`,
`RELAY_RENEWAL_INTERVAL_SECONDS=10`; AMQP DSNs carry
`connect_timeout=2&write_timeout=2`. A startup guard warns when
`renewal_interval + send worst case ≥ claim_expiry` — the lease gap must never reach the expiry.
(The expiry was shortened to 30s once multiple relay processes were planned: renewal keeps
mid-batch overlap impossible, so the expiry can serve crash recovery alone — see
`docs/tmp/relay-critical-review.md`, scaling section.)

## 2. Why "publishing inside the transaction" was worth discussing

```php
public function drain(int $limit): int
{
    return $this->unitOfWork->transactional(function () use ($limit): int {
        $items = $this->outbox->claimLocked($limit);     // SELECT … FOR UPDATE SKIP LOCKED

        foreach ($items as $item) {
            $message = unserialize($item->payload, ['allowed_classes' => [...]]);
            if (!$message instanceof NormalizedHotelEvent) { drop + markPublished; continue; }

            $this->sender->send(new Envelope($message));  // network round-trip to RabbitMQ
            $this->outbox->markPublished($item->id);      // UPDATE
        }

        return count($items);
    });
}
```

One transaction contains: claim (row locks) → **N network calls to the broker** → mark. This is
the classic **transactional outbox**: the outbox row is written by the pull in the same
transaction as the event, and the relay is the at-least-once publisher.

### The former shape's three costs

1. **Transaction duration = batch size × broker RTT.** The Postgres transaction stays open
   across up to 50 network round-trips. While it is open, the claimed outbox rows stay locked
   (`FOR UPDATE`), and long transactions add pressure to autovacuum/deadlock detection.
2. **A hung broker hangs the database transaction.** If RabbitMQ stalls, `send()` does not
   return, the transaction cannot close, and the row locks are held indefinitely — a network
   problem in one system becomes a lock problem in the other. `drain()`'s catch never runs until
   the call actually throws.
3. **Fake atomicity.** The transaction looks like it spans two systems, but it doesn't: the
   broker publish cannot be rolled back by Postgres. When `markPublished` fails after `send()`
   succeeded, the DB rolls back the *claim* — yet the message is already in the broker. The
   transaction is atomic on the DB side only.

## 3. The correctness invariants that must hold under ANY option

- **No message loss.** A message that reached the broker must be processable; a crash must
  never leave an outbox row marked published whose message was never sent. (This is why
  `send()` runs BEFORE `markPublished()`.)
- **Duplicates are allowed, losses are not.** Two systems (Postgres + RabbitMQ) without a
  two-phase commit can only give at-least-once. The consumer's inbox gate
  (`ingestion_inbox` `ON CONFLICT DO NOTHING`) turns at-least-once into exactly-once *effect*.
- **Terminal poison never blocks the relay.** A corrupt payload must take the drop path
  (log + mark published), never a permanent re-claim loop.

## 4. The options (historical analysis, pre-implementation)

### A. Former: claim + send + mark in one transaction

- **Pro**: no additional machinery — the claim and the mark are atomic, so there is no
  "claimed but abandoned" state to reconcile; a crash rolls the claim back and the row is
  simply pending again.
- **Con**: the three costs of §2 (long tx, cross-system lock coupling, fake atomicity).
- **Failure analysis**:
  - crash after send, before mark → row pending again → re-published later → duplicate → inbox
    absorbs. ✔ no loss
  - broker down → send throws → tx rolls back → rows stay pending → retried next drain. ✔
  - markPublished fails → as above, duplicate absorbed. ✔

### B. Publish outside, mark inside (two short transactions + per-message tracking + reclaim) — IMPLEMENTED, with lease renewal added

```
tx1: claim + read payloads (rows get claimed_at = now) → commit
     for each claimed row:
         send(message) → on success: $publishedIds[] = id
                         on failure/hang: leave the row claimed, DO NOT add it
tx2: UPDATE outbox SET published_at = now WHERE id IN ($publishedIds)   ← ONLY the sent ones
     + a sweep: re-claim rows WHERE claimed_at < now() - timeout AND published_at IS NULL
```

**The critical correction vs a naive sketch: tx2 must mark only the ids whose `send()` actually
succeeded.** Marking the whole claimed batch (`WHERE id IN (1..50)`) would mark failed or
never-attempted rows as published — **message loss**, violating the no-loss invariant. Tracking
is per-message, not per-batch.

**Worked example (claim 50, mixed outcomes):**

- 40 sent successfully → `$publishedIds` grows to 40.
- 41-st `send()` throws (broker error) → **not** added to `$publishedIds`; the row stays
  `claimed_at`-stamped and unpublished. Policy choice: continue with 42…45 (per-message
  continue-on-failure) or stop the batch — either way the row is simply left for the sweep.
- 42–45 succeed → `$publishedIds` = 44 ids.
- 46-th: RabbitMQ hangs → `send()` blocks. **The relay process is stuck** (same as Option A's
  hang) — but now it holds **no DB locks**: tx1 already committed, so other relay instances can
  claim and publish other rows. This is the whole point of B. A client-side send timeout is
  still required, otherwise this relay never returns; with a timeout, the call throws and row 46
  joins the "claimed, unpublished" set.
- 47–50: unknown — if the process crashed after 46, these rows were claimed in tx1 and never
  touched. They are `claimed_at`-stamped, `published_at IS NULL`.

**Fate of every row after tx2 (only the 44 marked):**

| Row | State after the batch | Recovered by |
|---|---|---|
| 1–40, 42–45 | sent + marked published | — done (44 rows) |
| 41 (send failed) | claimed, unpublished | **sweep** re-claims it after the timeout → re-sent → possibly a duplicate for the inbox if the failed send had in fact reached the broker |
| 46 (hung) | claimed, unpublished | sweep after timeout (if the process survives) or after restart |
| 47–50 (unknown) | claimed, unpublished | sweep after timeout → re-sent → duplicates absorbed by the inbox |

No row is ever lost: anything not provably sent stays claimed and gets re-sent; anything sent
but unmarked gets re-sent too (duplicate, absorbed). The sweep's timeout bounds how long a
"claimed but not yet marked" row waits.

- **Pro**: DB transactions are milliseconds long; broker hangs never hold DB locks; multiple
  relay instances scale cleanly (each claims its own rows in a short tx).
- **Con**: real machinery — a `claimed_at` column + sweep query + timeout tuning, per-message
  success tracking (not batch marking), and **send timeouts** so a hung broker cannot freeze the
  relay process itself. All of it re-introduces the same duplicate window anyway (sweep
  re-publishes; inbox absorbs). More moving parts for the same at-least-once outcome.

### C. Batch inside the transaction (send all, then mark all)

- **Pro**: fewer round trips per transaction (publish a batch, mark the batch).
- **Con**: same §2 costs as A, just smaller constants; a wider "published but not yet marked"
  window within one transaction. Not a qualitative change.

### D. Broker-side dedupe (publisher confirms + message-id dedupe)

- RabbitMQ has no native message dedupe; the equivalent is exactly what we already do at the
  application layer — the inbox gate. Adding a broker plugin or an idempotent-producer library
  buys nothing new here.

## 5. Rationale (superseded — B was implemented)

1. **One relay instance, moderate load** — the 50-message transaction is short in practice;
   the lock-hold window is bounded by broker RTT, which is microseconds-to-milliseconds on the
   same host.
2. **Simplicity beats machinery** — A has no "claimed but abandoned" state to reconcile. B's
   reclaim sweep is real operational surface (tuning, monitoring) in exchange for a problem we
   do not currently have.
3. **The invariants hold** — the at-least-once duplicates A produces are already absorbed by
   the inbox gate; nothing about B/D improves the *effect*, only the DB lock hygiene.

## 6. Reopen triggers (now: triggers for further changes)

- **Publisher confirms (`confirm_timeout`)**: enable when the broker becomes remote or a loss
  incident is observed. Confirms are loss-DETECTION (nack/timeout → throw), not dedupe — the
  inbox gate is the only exactly-once mechanism. Skipped deliberately: the local-broker
  silent-loss window is milliseconds wide.
- **Lease tuning**: if the broker becomes remote (slow healthy RTT), watch the renewal
  thresholds vs the expiry — the startup guard warns, so treat a warning as a config bug.
- **Scaling**: multiple relay instances are safe (SKIP LOCKED + lease + renewal); scale
  `supplier-ingestion` via `--scale` when publish throughput needs it. The claim indexes are in
  place (BitmapOr pair), so a leased backlog no longer multiplies the per-claim scan cost.

## 7. Highload levers (documented follow-up, not implemented)

For "millions of outbox rows" the relay is NOT the bottleneck:

- **Pull-side backfill** WAS the real write bottleneck and is now batched (see
  `docs/tmp/pull-optimization-plan.md`): one transaction per PAGE with multi-row `upsertRawMany` +
  `appendMany` — commits dropped ~1000×, statements to 2 per page. The **pull cursor is
  persisted per page in Redis** (set after the page transaction), so throttled paginated pulls
  resume where they stopped — slow-cadence suppliers now converge one page per window. Remaining
  follow-ups: async page prefetch, S2 streamed parse.
- **Consumer side** is the real process bottleneck: every message costs a full canonical-write
  transaction. Scale `aggregator-worker` (`--scale aggregator-worker=N`); the inbox gate + LWW
  upsert already make concurrent consumers race-safe.
- **Relay throughput**: with a local broker a single relay publishes thousands of messages per
  second; batch size is a pure DB-round-trip amortization knob (`RELAY_BATCH_SIZE`), decoupled
  from lease expiry by the renewal. Scaling = `docker compose up -d --scale supplier-ingestion=N`
  (safe: SKIP LOCKED + lease; the BitmapOr indexes keep the claim scan O(claimable)).
