# Aggregator — Requirements

> Companion to [`suppliers.md`](./suppliers.md) (the four supplier contracts), [`build-plan.md`](./build-plan.md) (phased roadmap), and [`design-framework.md`](./design-framework.md) (the method). This is the functional + non-functional spec the aggregator is built and validated against — **Phase 0** of the build plan.

---

## 1. Context & scope

The aggregator sources hotel/room inventory from four heterogeneous suppliers, unifies it into a canonical model, exposes a search API, and orchestrates bookings. It must absorb supplier differences (delivery format, freshness, booking signature, booking outcome mode) so the API surface and booking flow never leak them.

In scope: canonical model, ingestion, search API, booking saga, per-supplier integration via the Gateway, caching, observability. Out of scope: payment, notification, fuzzy matching.

---

## 2. Functional requirements

### FR-1 — Hotel list by city

`GET /hotels?city=X`

- **Input:** city.
- **Output:** a list of hotels, each with:
  - `name`
  - `address`
  - list of **available room types**
  - `from` price (minimum price per night across all available rooms/offers).
- **Notes:** "available room types" must reflect all suppliers. The "from" price is the cheapest per-night rate across suppliers: S2/S3 from the catalog snapshot, S1 from a **cached/representative** price (TTL-bounded, last observed via `/offers`), not a live call per hotel.

### FR-2 — Room listing grouped by room type

`GET /hotels/{id}/rooms`

- **Output:** rooms **grouped by canonical room type**. Each group has:
  - the room type
  - a **photos** array (sourced from S1 — S2/S3 provide no photos)
  - **offers from all suppliers**, each with its own price.
- **Grouping:** the same physical room type offered by multiple suppliers appears as **one group with several offers** (driven by `supplier_room_type_links` → `canonical_room_types`).
- **Price:** S1 price comes from a live offer; S2/S3 price comes from the catalog snapshot. A supplier with no current price/offer may be omitted or marked stale.
- **Availability:** S2/S3 offers carry **no availability promise** — they have no specific rooms, so `409 ROOM_UNAVAILABLE` (the type's `rooms_count` exhausted) can only surface at booking.
- **Bookable unit:** the client books a canonical **offer** (aggregator-minted `offer_id`), not a room type. S1 offers wrap the supplier's native `offer_id`; S2/S3 offers are synthetic (the aggregator mints the id, wrapping `hotel_id + room_type + nights`). Room type is only a display/grouping axis.

### FR-3 — Booking

`POST /bookings` → **`202 Accepted`** + `GET /bookings/{id}` (status)

- **Uniform async contract:** the booking endpoint always answers `202` with a `booking_id`; the client learns the outcome via `GET /bookings/{id}` (and, later, via outbox-driven notifications). Because S2 (webhook) and S3 (polling) cannot answer synchronously, the contract is async for everyone — S1 resolves within the request ("async but immediate").
- **Input:** a selected canonical offer, guest list, check-in/check-out dates.
- **Idempotency:** `Idempotency-Key` header; a retry returns the same result, exactly one booking row.
- **Persistence:** store a booking record containing:
  - the canonical offer id it was issued against
  - the guest list
  - booking conditions: room type, price, check-in/check-out dates.
- **Flow (event-driven saga):** `RESERVE_LOCAL → CALL_SUPPLIER → CONFIRM / COMPENSATING`. `CALL_SUPPLIER` completes:
  - **S1** — synchronously (adapter call within the request).
  - **S2** — via the **webhook receiver** (`AWAIT_WEBHOOK`): the S2 adapter passes our webhook endpoint as `callback_url`; the receiver dedupes by `message_id` (inbox) and correlates by `booking_ref`, then advances the saga.
  - **S3** — via the **polling batch** (`AWAIT_POLL`): a Phase-6 job polls `GET /status` until terminal.
  - **Timeout** — any `AWAIT_*` past its deadline → `COMPENSATING` (cancel at the supplier).
- **Cancellation is async too (S2/S3) and has three contract shapes** — the `CancellationClient` port (a sibling of `SupplierClient`) needs three adapters:
  - **S1**: `POST /api/bookings/{booking_ref}/cancel` with body `{reason}` → synchronous `200`.
  - **S2**: `DELETE /api/booking/{booking_ref}?reason=…&callback_url=…` (no body) → `202 cancel_pending` + webhook.
  - **S3**: `POST /api/cancellations` with body `{booking_ref, reason}` → `202 cancel_pending` + polling.
  The saga's `COMPENSATING` step cancels via this port and must await the cancellation terminal event; compensation is not complete until the cancellation is terminal.
- **Price drift:** when the terminal result's `total_price` differs from what was shown (S2 webhook, S3 status), re-check and compensate or surface the difference.
- **Supplier calls** go through the in-process `SupplierClient` port + per-supplier adapters + breaker/rate-limiter/deadline decorators.

### FR-4 — Ingestion

- Pull and parse all three catalogs (S1 jsonl, S2 single-line XML, S3 scroll API) into a **normalized event**.
- Deduplicate by supplier + external id (re-ingest is idempotent).
- Write canonical `hotel`, `room_type`, `offer` rows.
- Delivery modes: jsonl/XML/scroll now; **push/webhook** as an additional adapter without changing the core.

### FR-5 — Capacity guard (the required edge case)

When the requested guest count exceeds a room's maximum capacity:

- Reject **before** contacting any supplier (server-side validation on the canonical room type's capacity).
- Return a clear, structured error; do not burn supplier quota; do not create a booking.

### FR-6 — Supplier matching (deterministic v1; fuzzy-ready for hotels only)

- **Room types (vocabulary):** each supplier declares its `room_type_name → canonical type` mapping **before integration** (part of the onboarding contract). The declared mapping is persisted in `supplier_room_type_links` (a permanent table) and looked up deterministically — **never fuzzy, never inferred** — so room-type links carry no `confidence` / `is_locked` seams.
- **Hotels (identity):** golden record + provenance bridge. Each canonical hotel links to its supplier hotels via `supplier_hotel_links`; v1 is 1:1 auto-onboard (`confidence 1.0`, `match_method 'auto'`) plus a small manual seed for demo cross-supplier matches. **Specific rooms are never matched** — they are supplier-internal.
- Fuzzy matching (hotel identity) is a **v2 offline task**: a `FuzzyHotelMatcher` behind the same port writes `confidence < 1.0` candidates and respects `is_locked`. The v1 schema already carries these seams — no migration later.

### FR-7 — Extensibility

- A new supplier or a new delivery mode is an **adapter** addition; canonical model, search API, and booking flow are unchanged.

### Canonical data model (golden record + provenance bridge)

- `canonical_hotels` — `id` (BIGSERIAL), `name`, `city` (indexed for `GET /hotels?city=X`), `address`, `normalized_address`, `latitude`, `longitude`, `star_rating`, `description`, `check_in_time`, `check_out_time`, `photos` (JSONB), `primary_supplier_code`, `updated_at`.
- `supplier_hotel_links` — PK `(supplier_code, supplier_hotel_id)` → `canonical_hotel_id` FK (`ON DELETE RESTRICT`); `match_method` (`auto` / `seed` / `fuzzy` / `manual_override`), `confidence_score` (0..1, default `1.0`), `is_locked` (protects manual overrides from automated jobs), `raw_payload` (JSONB — last-seen supplier snapshot, incl. rooms/types, doubles as the re-ingestion diff source), `linked_at`. Index on `canonical_hotel_id`.
- `canonical_room_types` — `id`, `name` (unique; small fixed vocabulary: standard / superior / deluxe / family).
- `supplier_room_type_links` — PK `(supplier_code, supplier_room_type_name)` → `canonical_room_type_id` FK. **Permanent** store of the supplier-declared room-type vocabulary (populated at onboarding); declarative only, no fuzzy seams.
- **No `supplier_rooms` table.** Specific rooms (S1) and room types (S2) are supplier-internal: they live in `raw_payload` and surface only through canonical offers.
- Matcher ports: `HotelMatcher` isolates v1 deterministic onboarding from the v2 fuzzy identity matcher; `RoomTypeMatcher` is a deterministic lookup over `supplier_room_type_links` (no fuzzy counterpart).

---

## 3. Non-functional requirements

### NFR-1 — Performance

- Search (`FR-1`, `FR-2`) served within a p99 latency budget (target < 300 ms) using canonical indexes + cache.
- Booking uses an explicit supplier **deadline**; a slow supplier cannot hang the request indefinitely.

### NFR-2 — Availability

- **Partial success:** one supplier down/slow never fails the whole search response; return what's available and mark the rest.
- **Fallback:** stale cached price/offers served when a supplier is unavailable.
- Failure isolation via per-supplier circuit breaker + rate limiter.

### NFR-3 — Consistency

- Booking is **exactly-once** (idempotency + saga + compensation).
- Catalog is **eventually consistent** (ingestion is at-least-once, deduplicated by `message_id`).
- Canonical data has a **single writer** (the Aggregator).

### NFR-4 — Scalability

- Adding suppliers must not change core code or degrade hot-path latency (fixed join count; per-supplier workers/breakers/limits).
- Per-supplier independent scaling axes (batch ingestion vs interactive offers vs booking).

### NFR-5 — Data & storage

- PostgreSQL = source of truth (canonical, raw, queue, outbox/inbox, booking, saga).
- Redis = disposable cache/idempotency/rate-limits/breakers.
- Supplier-specific fields live in JSONB; canonical hot fields in normal columns.

### NFR-6 — Observability

- Structured JSON logs with `supplier_id` and `flow` labels on every record.
- Every supplier interaction is attributable (which supplier, latency, outcome).

### NFR-7 — Security & boundaries

- Supplier tokens are secrets; the supplier admin/failure-simulation surface is not exposed publicly.
- The Gateway is the only component making outbound supplier calls.

---

## 4. Traceability

| Requirement | Task source | Supplier contract it absorbs |
|---|---|---|
| FR-1 | "Получение списка отелей в городе" + fields | S1/S2 dump fields → canonical hotel |
| FR-2 | "Получение списка доступных номеров… сгруппирован по типу" | S1 live offers + S2 dump prices |
| FR-3 | "Бронирование… сохранять запись" | S1 `offer_id` (sync) + S2 `room_type`/nights (webhook) + S3 `room_type`/nights (polling) |
| FR-4 | dump delivery + scroll/push variants | S1 jsonl, S2 XML, S3 scroll API |
| FR-5 | "количество постояльцев превышает максимально" | S1/S2 capacity |
| FR-6 | "один и тот же номер у обоих поставщиков → 2 предложения" | `room_type_name` of both (room-type links) + hotel identity links |
| FR-7 | "разные варианты получения информации… scroll-api… push" | adapters |
