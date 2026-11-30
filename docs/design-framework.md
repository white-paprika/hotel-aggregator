# Design framework — how to approach an integration/aggregation task

A thinking process, not an architecture template. Tasks change; a memorized "correct architecture" doesn't transfer. What transfers is a sequence of questions that *produces* the design.

**Formula:** *invariants dictate the checks → queries dictate the schema → failures dictate async/degradation → source heterogeneity dictates the normalization point.* Everything else follows.

---

## Step 0 — Requirements first

Before any boxes or tables, write down functional and non-functional requirements.

- **Functional:** what operations exist? (search hotels by city, list rooms grouped by type with per-supplier offers, create a booking).
- **Non-functional:** latency budget, throughput, availability (partial success), consistency (exactly-once), acceptable staleness, observability, scaling axes.

**Why first:** the NFRs decide Steps 6 and 7. "Synchronous or async?", "what TTL?", "which indexes?" are all answers to NFRs.

---

## Step 1 — Separate the complexity axes

Ask: **"What *different kinds* of complexity exist here, that are independent of each other?"**

| Axis | Question |
|---|---|
| **Data** (what we store) | how to hold heterogeneous entities |
| **Flow** (how data arrives) | dump / scroll / push; sync / async |
| **Behavior** (what we do) | search, listing, booking |

**Why first:** if you start from "which tables do I create", you fuse all three axes and drown. Solve each separately, then compose.

---

## Step 2 — Source of truth

Ask, for each piece of data: **"who is the source of truth, and who is a copy?"**

| Data | Source of truth | Our role |
|---|---|---|
| Static hotel description | Supplier | long-lived copy |
| Live price for dates | Supplier | short-lived cache (TTL) |
| Room capacity | Supplier | copy + re-validate at booking |
| Booking | **distributed** | reconciled truth |

A booking is not "we are the truth, the supplier merely executes." During the ambiguity window (a timeout after the supplier may have committed), neither side is cleanly the truth:

- the **supplier** is truth for "did the room actually get booked";
- **you** are truth for "what I told the user / what state my saga is in".

They are reconciled with idempotency keys + the saga, not by declaring yourself the sole owner.

**Rule:** for every field, ask *"if this field is stale, what breaks?"* — "nothing" → cache long; "we'd sell the wrong thing" → re-verify at the moment of the operation.

---

## Step 3 — Invariants

Ask: **"What business rules can never be violated, under any failure?"** Invariants are boundaries, not features.

- Cannot sell a room with guests > capacity.
- Cannot create two active bookings for the same room over the same dates.
- Cannot show a price that is already gone.

Express invariants **canonically**, not in supplier vocabulary. "One active booking per (room, date range)" is the canonical invariant; it maps to Supplier 1's `offer_id` uniqueness *and* Supplier 2's `(hotel_id, room_type, nights)` — which have no shared concept.

**Rule:** an invariant is checked at the **latest** point where you can still back out (server-side, at the operation), and ideally also **early** (filter in search) so you don't mislead the user.

---

## Step 4 — Single normalization point

Ask: **"Where is the one gate at which all format diversity ends?"**

```
[Source A] ─┐
[Source B] ─┼─► [adapter] ─► [one internal event] ─► [queue] ─► [ingest] ─► [DB]
[Source C] ─┘
```

Everything from outside (jsonl, xml, scroll, push) becomes **one internal format** and flows down the same pipe. A new supplier = a new adapter on the left; nothing right of the gate changes.

---

## Step 5 — Service boundaries & write ownership

Ask: **"How many services, where are the boundaries, and who may write what?"**

Boundaries are decided by four independent axes:

| Axis | Splits |
|---|---|
| **Direction** | inbound batch (ingestion) vs outbound interactive (gateway) |
| **Latency budget** | minutes (ingestion) vs milliseconds (search/booking) |
| **Scaling** | per-supplier batch workers vs per-supplier concurrency pools |
| **Failure handling** | retry batch vs breaker + fallback |

**Single-writer per table** is the rule that follows from boundaries: the Aggregator is the *only* writer of canonical data; the Gateway is stateless and writes nothing durable; the Ingestion writes raw + queue only. This is what decides **where the outbox/inbox/saga live** — in the service that owns the state.

---

## Step 6 — Per-endpoint: sync / concurrent / cache / degradation

For each endpoint, ask: **"What if the slowest supplier takes 5s? What if it's down?"** Then answer four questions explicitly:

1. What is **synchronous** (cheap, local)?
2. What is **concurrent** (external calls, fanned out under a deadline)?
3. What is **cached**, and for how long?
4. What do we **return on failure** (partial, stale, 503)?

Fan-out is **concurrent with a deadline**, *not necessarily queued async*. Interactive search/booking is **synchronous with a deadline**; only ingestion and batch jobs are async.

| Endpoint | Sync | Concurrent | Cache | Failure |
|---|---|---|---|---|
| `GET /rooms` | assemble from DB + mapping | supplier price fan-out (deadline) | search result TTL 1–2 min; "from" price | partial success; stale; 503 if all fail |

---

## Step 7 — Schema from queries

Ask: **"What queries hit this data on the hot path?"** — then design the schema for those queries, not for "the shape of the world".

- Hotels in city → index `city_id`.
- Rooms of a hotel on dates → index `hotel_id` + dates.
- Group offers by room type → `offer → room_type` join.
- Match a supplier hotel to canonical → `(provider_id, external_id) → hotel_id`.

The rule: **normalize what you query/join/filter on; JSONB what you only store; keep the join count fixed regardless of supplier count.** You're picking the one design that breaks neither onboarding (schema churn) nor hot-path latency.

---

## Step 8 — Stress questions

Before calling it done, answer six; each maps back to a step:

| # | Question | Checks |
|---|---|---|
| 1 | What if a supplier adds a field? | schema flexibility (Step 7) |
| 2 | What if a supplier is down for 10 min? | degradation (Step 6) |
| 3 | What if the client double-clicks "book"? | idempotency (Step 3) |
| 4 | What if suppliers grow 10×? | scaling (Steps 5, 6) |
| 5 | What if supplier data is wrong? | invariant validation (Step 3) |
| 6 | How do I know supplier X is slow? | observability (`supplier_id`) |

---

## Self-training

1. Run any integration task (not just hotels) through these steps on paper — 10–15 min.
2. At every step ask **"what if…"** — design comes from stress questions, not from knowing patterns.
3. **Queries before tables, always.**
4. Don't seek "the right architecture" — seek **the one option that doesn't break** under your invariants and load. Usually there's one.
5. After designing, **break it yourself**: invent three failure scenarios and check the design answers them. If not, return to the offending step.
