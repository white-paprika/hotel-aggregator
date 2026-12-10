# Outbox relay — critical architecture review (2026-11-27)

Scope: `OutboxRelay` (Option B + lease renewal), `DoctrineOutboxRepository`, `IngestionRelayCommand`,
the claim/lease/mark SQL, and their interaction with the AMQP DSNs and the command loop.
Verdict up front: **the three-phase + lease design is sound — no correctness holes found.** The
real issues are operational at a highload target (millions of outbox rows).

## Findings, ranked by severity

### F1 — Claim query degrades with a large leased backlog (perf, highload-relevant)

The pending index is `idx_outbox_pending ON (created_at) WHERE published_at IS NULL`, but the
claim predicate is:

```sql
WHERE published_at IS NULL
  AND (claimed_at IS NULL OR claimed_at < now() - expiry)
ORDER BY created_at
```

`claimed_at` is **not in the index**, so every drain scans the partial index in `created_at`
order and *visits* rows to evaluate the claim predicate. Normal operation (everything
unclaimed) is fine. But after a relay crash or a broker outage there can be **hundreds of
thousands of leased rows at the front of the index** — every drain then walks past them,
O(leased-front) per drain, until the backlog clears. This is exactly the highload scenario the
project targets.

Fix: a `BitmapOr` pair of partial indexes — one for unclaimed rows
(`WHERE published_at IS NULL AND claimed_at IS NULL`), one for expired leases
(`WHERE published_at IS NULL AND claimed_at IS NOT NULL`, keyed by `claimed_at`). Postgres
combines them for the OR predicate.

### F2 — The relay has no counters (observability gap) — FIXED

The write path got `CounterInterface`, but the relay only logged errors — the most load-bearing
component in the pipeline had zero metrics. Now `OutboxRelay` injects the port and emits per
drain: `ingestion.relay.published` (delta = sent), `ingestion.relay.dropped` (corrupt rows),
`ingestion.relay.failed` (fail-fast send failures). Zero-delta metrics are not emitted, so idle
drains stay silent. Tested in `OutboxRelayTest` (per-outcome assertions).

### F3 — The startup guard silently drifts from the DSN — FIXED

`IngestionRelayCommand::SEND_WORST_CASE_SECONDS = 4` used to hardcode
`connect_timeout(2) + write_timeout(2)` — the same values the AMQP DSN strings in the compose
files carried literally. Changing the DSN timeouts would have desynced the guard silently.

Fix applied: `MESSENGER_CONNECT_TIMEOUT` / `MESSENGER_WRITE_TIMEOUT` are now the single source —
the compose DSNs interpolate them (`?connect_timeout=${MESSENGER_CONNECT_TIMEOUT:-2}&…`) and the
guard injects them via `services.yaml` env processors, computing the per-send worst case as
their sum. The guard and the transport config can no longer drift.

### F4 — No cooperative stop mid-batch (shutdown contract degrades under a slow broker)

SIGTERM only takes effect between drains. Worst case: 200 sends × ~2s each (slow-but-healthy
broker) = a ~400s drain — `docker stop`'s 10s grace SIGKILLs mid-batch. **Data is safe** (leased
rows → expiry reclaim → duplicates absorbed by the inbox), but the graceful shutdown contract
silently degrades under pathology. Normal operation (200 × ~1ms) is unaffected.

Fix options: pass a `shouldStop` check into the drain loop (break between sends), or document
the bound explicitly and accept it.

### F5 — Crash-recovery stall = up to `claim_expiry` — ALREADY APPLIED

Expiry was lowered to **30s** (with renewal kept), so peers reclaim a dead relay's backlog
within 30s. The lever remains: shorter expiry is safe while renewal prevents mid-batch overlap.

### F6 — Minor (elaborated)

1. **`markPublished` is deliberately unguarded** (`WHERE id IN …`, no `published_at IS NULL`).
   Marking is idempotent, and in the overlap scenario (lease expired while a peer still sends)
   BOTH relays mark the same row — the later mark just overwrites `published_at` with a slightly
   newer timestamp. Harmless churn; a guard would change nothing (the row is published either
   way). Kept unguarded on purpose — it is not a bug, it is the idempotent-by-design path.
2. **The outer catch-all swallows programming errors** into "Relay drain failed" and the loop
   retries forever. Deliberate: the relay's contract is "never die" — the failure becomes
   visible through the per-second log lines and the `messenger:stats` healthcheck flipping
   unhealthy, not through a crash. The log spam IS the signal; if it ever becomes noise,
   the fix is the deferred Option A from the DB-outage discussion (backoff + transition
   logging in the command), not a type-based catch split.
3. **`TIMESTAMP(0)` second-precision leases**: `claimed_at` has whole-second granularity, so the
   expiry comparison and the lease-renewal stamps are accurate to ±1s. Margins are comfortable
   (guard worst gap 14s vs 30s expiry) — the granularity only surfaces in tests, which must
   sleep >1s across lease boundaries. If millisecond leases ever matter (sub-second expiries),
   the column becomes `TIMESTAMP(3)` and the tests can sleep less.

## Verdict

No correctness holes in the claim → publish → mark flow, the lease renewal, or the fail-fast
semantics. The actionable items are operational: the claim-query scan (F1), missing metrics
(F2), and the guard drift (F3). F4/F5 are documentation/tuning, F6 cosmetic.

## Proposed follow-up plan

1. **F1**: migration adding the two partial indexes (BitmapOr-friendly) + explain in
   `docs/tmp/outbox-relay-publish-ordering.md`.
2. **F2**: inject `CounterInterface` into `OutboxRelay`; emit
   `ingestion.relay.{published,failed,dropped}` per drain; test assertions.
3. **F3**: move the two timeouts into env vars used by both the DSN strings (compose) and the
   guard (env-processor in `services.yaml`).
4. **F4/F5**: document the shutdown bound and the crash-stall tuning in
   `docs/tmp/outbox-relay-publish-ordering.md`; no code (unless a mid-batch `shouldStop` break is
   wanted).
5. Verify: lint, unit, functional, rebuild, live smoke.

---

## Scaling to multiple relays (2026-11-27)

Decision: the relay will run as **N processes** (`docker compose up -d --scale supplier-ingestion=N`).
This changes two verdicts from the review above, and F1 was fixed.

### Verdict flip 1: lease renewal is no longer dead insurance — KEPT

The single-relay argument for dropping renewal was: one process drains sequentially, so no
concurrent claimer exists and a mid-batch lease expiry is harmless. With N relays that argument
dies: a peer CAN reclaim rows whose 60s lease expires while the first relay is still sending —
and with a degraded-but-alive broker (~300ms/send) a 200-message batch takes ~60s, exactly the
overlap window. Overlap produces duplicate publishes; the idempotent consumer absorbs them, but
at N relays the wasted delivery work (full `prepare()` + gate probe per duplicate) multiplies.

Renewal's real value under scaling: it decouples two forces that want opposite expiries —
**crash recovery wants a short expiry** (peers reclaim a dead relay's backlog fast), **mutual
exclusion wants a long one** (no mid-batch reclaim). With renewal, the expiry can be short
(**30s**, applied) while overlap stays impossible. Without it you must pick: slow recovery or
accepted duplicates.

### Verdict flip 2: F1 (claim-query scan) escalates — FIXED with a BitmapOr index pair

**The problem (interview-grade version).** The claim query is:

```sql
WHERE published_at IS NULL
  AND (claimed_at IS NULL OR claimed_at < now() - expiry)
ORDER BY created_at ASC LIMIT :limit
FOR UPDATE SKIP LOCKED
```

The old index `(created_at) WHERE published_at IS NULL` could serve the first predicate, but
`claimed_at` was NOT in the index — so the planner walked the index in `created_at` order and
**filtered each row individually** for the OR. Healthy state (outbox unclaimed): the first rows
pass, the scan stops after the batch — fast. Degraded state: a relay crash or broker outage
leases a large backlog, and leased rows are the OLDEST — they sit at the front of the index.
Every claim then walked past the whole backlog, row by row, looking for claimable rows:
**O(leased backlog) per claim**. With N relays polling every ~1s: N scans/sec over the backlog.
`SKIP LOCKED` does not help — the crashed relay's locks died with its connection; the cost is
pure filtering, not lock waiting.

**The fix.** One partial index per half of the OR, so each branch is answered in its own order
and the planner combines them with a BitmapOr:

1. `(created_at) WHERE published_at IS NULL AND claimed_at IS NULL` — the "never claimed" branch,
   in FIFO order;
2. `(claimed_at) WHERE published_at IS NULL AND claimed_at IS NOT NULL` — the "lease expired"
   branch, oldest leases first (crash recovery order).

Claim now touches only claimable rows; the leased backlog is never walked. The old
`idx_outbox_pending` was dropped — its only consumer was the claim query. (Write amplification
is negligible: outbox rows are inserted once, updated once or twice.)

### New findings recorded with scaling

- **Idle polling**: N relays each poll claim every ~1s on an empty outbox — N trivial queries/s;
  fine locally, worth a note if the fleet grows (notification-style waking is the future lever).
- **Broker-outage churn**: with fail-fast, every expiry window (now 30s) sees each relay claim a
  batch, fail one send, leave the rest leased → bounded churn of failed send attempts, not a
  storm; the small `write_timeout` (2s) keeps each attempt short.
- **Fairness**: `ORDER BY created_at` + `SKIP LOCKED` gives roughly FIFO across N relays.
- **Crash recovery**: a dead relay's backlog is reclaimed by peers within `claim_expiry` (30s)
  — the shortening is what renewal bought us.

### Guard status

The startup guard (lease gap vs expiry) still passes with the new values: worst gap
`10s + 4s = 14s < 30s`.

---

## Second pass (2026-11-28): highload / reliability / edge cases

Deep re-examination of the whole subsystem after the readability split. Verdict: the
architecture holds — the claim/publish/mark invariants, the lease semantics, the fail-fast
behavior and the duplicate-absorbing consumer all re-verified as correct. Three new findings
were fixed:

### N1 — Relay self-recycling memory limit (reliability) — FIXED

The consumer had `--time-limit/--memory-limit`; the relay (a custom command) had neither and
would run forever — a slow per-drain leak would end as a 128M ini *crash* instead of a clean
recycle. Now `RELAY_MAX_MEMORY_BYTES` (default 64M, below the 128M ini): the command checks
`memory_get_usage(true)` after each drain and exits **0** with a signal line when exceeded; the
restart policy brings a fresh relay up gracefully.

### N2 — Payload size bound at decode (edge case) — FIXED

The pull caps sizes, but outbox rows are DB data — a single fat row (direct insert) would be
claimed and unserialized into an `Envelope`, spiking memory past the ini before any guard
reacted. Now `RELAY_MAX_PAYLOAD_BYTES` (default 1MB): `OutboxPayloadDecoder` rejects oversized
payloads as `corrupt('payload exceeds size limit')` before decoding; the publisher drops them
with the signal log.

### N3 — Reclaimed-send visibility (observability) — FIXED

Duplicate sends from lease expiry (the pathological event under N relays) were unmeasurable.
`claimLocked` now returns a `ClaimedBatch` (items + how many were RECLAIMED vs first-claimed,
via the `claimed_at IS NOT NULL` flag in the claim SELECT); the count flows through
`DrainBatchResult` into the `ingestion.relay.reclaimed` metric.

### Re-verified as correct (no action)

- Claim predicate + BitmapOr indexes; SKIP LOCKED + lease mutual exclusion; time-only renewal;
  guard 14s < 30s expiry.
- Fail-fast semantics; tx2 proven-ids marking; corrupt-drop-never-retry; stop-callback between
  sends (worst stop latency = one send ≤2s + mark, inside docker's 10s grace).
- Duplicate-absorbing consumer; broker flow control backpressures via write_timeout → rows stay
  leased → retried after expiry.
- Notes carried forward: idle polling × N relays (fine locally; notification wake is the future
  lever); `message_type` written but unread (integrity-check candidate); broker-outage churn
  bounded by the 30s expiry window.
