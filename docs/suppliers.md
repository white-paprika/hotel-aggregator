# Supplier Contracts Reference

> A ground-truth reference for the four simulated suppliers (`supplier1-sim` … `supplier4-sim`) that the aggregator must integrate with. It captures behaviour, wire contracts, failure surfaces, and — most importantly — the differences that the canonical layer, the Gateway, and the booking SAGA have to absorb.
>
> Source of truth: the simulator source in `supplier1-sim/` … `supplier4-sim/`. This doc mirrors those implementations, not the wishful thinking of the plan.

---

## 1. How to read this

All four suppliers are **stateful HTTP simulators**. They are deliberately different on purpose: Supplier 1 models a *large, batch-fed, real-time-priced* supplier; Supplier 2 a *small, file-fed, webhook-booking* supplier; Supplier 3 a *medium, scroll-api, polling-booking* supplier; Supplier 4 a *tiered-scale, chunked-stream* supplier with huge (5–10 MiB) records and ingestion-only endpoints. Every difference below is a deliberate teaching seam for the aggregator.

They share a **common skeleton** (same middleware, same admin surface shape, same idempotency semantics, same single-worker runtime model) but a **different contract surface** (delivery mode, price model, booking signature *and outcome mode*, error codes, rate limits).

Everything you need to integrate lives in four layers per supplier:

| Layer | Supplier 1 | Supplier 2 | Supplier 3 | Supplier 4 |
|---|---|---|---|---|
| **Delivery / ingestion** | `GET /dump/hotels.jsonl` (+ `GET /api/hotels/{id}` point lookup) | `GET /dump/hotels.xml` (single file, no pagination) | `GET /api/hotels?cursor&limit` (scroll, no dump) | `GET /dump/hotels.jsonl` (incremental, **chunked-streamed**, byte-bounded pages) |
| **Real-time / offer** | `POST /api/offers` (prices, TTL 30 min) | **none** — price lives in the dump | **none** — price lives in the scroll pages | **none** — offers are a follow-up |
| **Booking** | `POST /api/bookings` (by `offer_id`, **sync** `201`) | `POST /api/booking` (by `hotel_id+room_type+nights`, **`202` + webhook**) | `POST /api/booking` (by `hotel_id+room_type+nights`, **`202` + status polling**) | **none yet — follow-up** |
| **Cancellation** | `POST /api/bookings/{ref}/cancel` (body `{reason}`) | `DELETE /api/booking/{ref}` (query `?reason&callback_url`) | `POST /api/cancellations` (body `{booking_ref, reason}`) | **none yet — follow-up** |
| **Control (test-only)** | `/admin/*` | `/admin/*` | `/admin/*` | `/admin/*` |

---

## 2. Shared fundamentals

These hold for **all three** suppliers unless a section says otherwise.

### 2.1 Runtime & storage model

- **Language/runtime:** PHP 8.3 on FrankenPHP, **one worker** (`num 1`) by default. State is external, so multiple workers are possible.
- **Durable (PostgreSQL):** the hotel catalog, plus bookings and room/type/date reservations (and S2's outbound webhooks).
- **Redis (TTL-bounded):** idempotency keys and rate-limit buckets (and S1's offers). Namespaced per supplier (`s1:` / `s2:` / `s3:`).
- **In-memory (process-local, lost on restart):** only the admin failure flags and request counters — small, fixed test controls.
- **Consequence for the aggregator:** the sims are ordinary HTTP services backed by their own Postgres + a shared Redis; nothing depends on a single-process heap. Restarting a sim no longer wipes bookings/idempotency.

> Under `php -S` (which re-runs the script per request) only the in-memory admin flags/counters reset between requests; bookings/idempotency/rate-limits survive because they live in Postgres/Redis. Use FrankenPHP (Compose) for the real runtime.

### 2.2 Auth & middleware

- Non-admin routes require `Authorization: Bearer <token>` (`SUPPLIER1_TOKEN` / `SUPPLIER2_TOKEN`). Wrong/missing → `401 UNAUTHORIZED`.
- Admin routes (`/admin/*`) skip auth entirely.
- Middleware order: **Error → Auth → ErrorSim → Deadline → RateLimit → handler**.
- Admin requests also skip **ErrorSim, Deadline, and RateLimit** (the control plane always works, even while the supplier is "down").

### 2.3 Error shape & logging

- Every error body is JSON: `{"code": "...", "message": "..."}` (sometimes `+ extra`).
- `X-Request-Id` header on every response (echoes inbound `X-Request-Id` if it matches `[A-Za-z0-9._-]{1,128}`, else random).
- One structured JSON log line per request to stderr: `request_id`, `endpoint`, `supplier_id` (`supplier1`/`supplier2`), `outcome` (`ok` or the error `code`). → This is what powers **per-supplier observability (P12)**.

### 2.4 Failure simulation (shared control plane)

Both expose the same control surface, differing only in one flag (see below):

| Field | Effect |
|---|---|
| `mode: "down"` | non-admin routes → `503 SUPPLIER_DOWN` |
| `mode: "slow"` + `latency_ms` | `usleep(latency_ms)` before handling |
| `error_rate` (0..1) | probability of `500 INTERNAL_ERROR` before the handler (`1.0` = always) |
| `cancel_reject` (bool) | `true` → cancel returns `422 CANCELLATION_NOT_ALLOWED` |
| Supplier 1: `mutate_dump` (bool) | before each dump, stamp `updated_at = now` on ~5% of rows (incremental delta) |
| Supplier 2: `regenerate_dump` (bool) | before each dump, re-derive ~5% of prices with a new salt + bump `generated_at` (price drift) |

`GET /admin/state` reports flags, counters, and runtime sizes. `POST /admin/reset` clears runtime state + counters (keeps flags and catalog).

**These middleware failures happen *before* the handler and therefore do NOT increment counters.** Counters increment only when the handler body starts (including business errors and idempotent replays).

### 2.5 Idempotency (identical semantics)

- Required header `Idempotency-Key` on booking and cancel.
- Stored for **24 h**; a replay returns the stored response body.
- A stored **`201` is replayed as `200`** (same body); other statuses replay unchanged.
- Keys are scoped (`booking:` vs `cancel:`), so the same key can be reused for a booking and a later cancel.
- Missing/blank header → `400 IDEMPOTENCY_KEY_REQUIRED`.

### 2.6 Cancellation penalty (identical logic)

On cancel, using the simulator clock (`created_at`, `free_until = check_in − 1 day at 00:00Z`):

1. `now − created_at ≤ 5 min` → `penalty = "0.00"`, status `cancelled`.
2. `now ≤ free_until` → `penalty = "0.00"`, status `cancelled`.
3. otherwise → `penalty = 30% of total_price`, status `cancelled_with_penalty`.

Cancelling releases all room/date calendar locks. A second cancel (new key) → `409 ALREADY_CANCELLED` (this is treated as a **success signal** for compensation idempotency).

### 2.7 Money & dates

- Money is a **decimal string** (`"8500.00"`), currency `RUB`.
- Instants are ISO-8601 UTC (`2026-11-10T21:39:06Z`).
- Dates (`check_in`/`check_out`) are `YYYY-MM-DD`; nights are the half-open interval `[check_in, check_out)`.

---

## 3. Supplier 1 — large scale, batch + real-time API

**Persona:** millions of hotels; a full `jsonl` dump (no prices) plus a real-time offers API; booking keyed by `offer_id`.

### 3.1 Catalog & data model

- Table `supplier1_hotels`: `supplier_hotel_id`, `name`, `city`, `address`, `stars` (1–5), `amenities` (JSONB), `rooms` (JSONB — **no price fields**), `updated_at`.
- Index on `(updated_at, supplier_hotel_id)` for the incremental cursor.
- **Prices are not stored.** They are computed at `/api/offers` time as `crc32(room_id) % 15000 + 5000` rubles/night (deterministic per room, not random).
- Fixture ids/derivation: `S1-H-%06d` hotels, `S1-R-%06d` rooms (`index*10 + roomIndex`), name `"Hotel {index} {city}"`, `stars = 1 + crc32(hotel_id) % 5`, `capacity = 1 + crc32(room_id) % 4`, `updated_at = 2026-01-01T00:00:00Z + crc32(hotel_id) % 86400 s`.
- Hotel-level `coordinates`, `description`, `check_in_time` (`14:00`), `check_out_time` (`12:00`), and `photos` are deterministic and present in the dump/scroll (derived from id/city, not stored as columns). Each room carries a per-room `amenities` list (stored in the `rooms` JSONB).

### 3.2 Endpoints

| Method & path | Rate limit | Counter | Purpose |
|---|---|---|---|
| `GET /dump/hotels.jsonl` | 1 rps | `dump_requests` | Incremental catalog pull (no prices) |
| `GET /api/hotels/{supplier_hotel_id}` | none | — | Scroll one hotel by id (same shape as a dump line) |
| `POST /api/offers` | 20 rps | `offers_requests` | Real-time price + availability for one hotel |
| `POST /api/bookings` | 5 rps | `booking_requests` | Book by `offer_id` |
| `POST /api/bookings/{ref}/cancel` | 3 rps | `cancel_requests` | Cancel |
| `POST /admin/simulate`, `GET /admin/state`, `POST /admin/reset` | none | — | Control plane |

#### `GET /dump/hotels.jsonl`

- `Content-Type: application/x-ndjson`, one hotel per line. **Prices are absent.**
- **Transport: BUFFERED.** The whole page body is built server-side and sent
  with `Content-Length` — the opposite of S4's chunked streaming. The
  aggregator's ingestion absorbs both modes (decision log 2026-12-02).
- Query: `since` (optional ISO-8601, strict `updated_at > since`), `limit` (default 1000, max 10000).
- Order: `updated_at ASC, supplier_hotel_id ASC`.
- A full page sets `X-Next-Since` (last row's `updated_at`); a short page omits it. Pass it back as `since`.
- **Cursor caveat:** rows sharing the cutoff `updated_at` that didn't fit the page are silently skipped.
- `mutate_dump` on → before serving, ~5% of rows get `updated_at = now` so the next incremental pull sees a delta.
- Hotel line shape (rooms have `capacity`, `photos`, `amenities`, `description`; **no `price`**):
  ```json
  {"supplier_hotel_id":"S1-H-000001","name":"Hotel 1 Moscow","city":"Moscow",
   "address":"12 Moscow Street","coordinates":{"lat":"55.7558","lng":"37.6173"},
   "description":"A comfortable hotel located in Moscow.",
   "check_in_time":"14:00","check_out_time":"12:00","stars":4,
   "amenities":["wifi","pool"],"photos":["https://cdn.supplier1.test/hotels/S1-H-000001/exterior-1.jpg"],
   "rooms":[{"supplier_room_id":"S1-R-000010","room_type_name":"Standard Double",
             "capacity":2,"photos":["..."],"amenities":["wifi","ac"],"description":"..."}],
   "updated_at":"2026-01-01T00:10:03Z"}
  ```

#### `GET /api/hotels/{supplier_hotel_id}`

- One hotel in the same shape as a dump line. `404 HOTEL_NOT_FOUND` if unknown. Not rate-limited, no counter.

#### `POST /api/offers`

- Body: `{"hotel_id", "check_in", "check_out", "guests"}` (`guests` is an **integer ≥ 1**).
- Rooms are filtered to those with `capacity ≥ guests` **and** no locked night (already booked). Each surviving room becomes an offer with a **30-minute TTL**.
- Response `200 {"offers":[...]}`. Empty list is a **success** (hotel exists but no qualifying room).
- Offer fields: `offer_id`, `hotel_id`, `room_id`, `room_type_name`, `capacity`, `check_in`, `check_out`, `guests`, `price_total`, `price_per_night`, `currency`, `expires_at` (`now+1800`), `created_at`, `cancellation_policy` (`{type:"free_until", free_until:"<check_in−1d>", penalty_percent:0}`).
- `404 HOTEL_NOT_FOUND` for unknown hotel; `400 INVALID_REQUEST` for malformed input.

#### `POST /api/bookings`

- Requires `Idempotency-Key`.
- Body: `{"offer_id", "guests"}` where `guests` is a **list of `{first_name, last_name, passport}`** (each non-empty string).
- Validation order: offer exists → `404 OFFER_NOT_FOUND`; offer not expired → `410 OFFER_EXPIRED`; guest count ≤ offer capacity → `422 CAPACITY_EXCEEDED`; no locked night → `409 OFFER_ALREADY_BOOKED`.
- On success: locks all nights `[check_in, check_out)` for that room, returns `201`:
  ```json
  {"booking_ref":"S1-BK-...","status":"confirmed","offer_id":"...",
   "total_price":"46080.00","currency":"RUB",
   "cancellation_policy":{...},"created_at":"..."}
  ```
- **Price is frozen from the offer** — the booking response's `total_price` equals the offer's `price_total` (no re-derivation, no drift within the offer's lifetime).

#### `POST /api/bookings/{booking_ref}/cancel`

- Requires `Idempotency-Key`. Body `{"reason": "..."}` where reason ∈ `{price_changed, client_requested, expired, saga_compensation}` (**note `expired` is valid here**).
- Response `200`: `{"booking_ref","status","cancelled_at","penalty"}`.
- `404 BOOKING_NOT_FOUND`, `409 ALREADY_CANCELLED`, `422 CANCELLATION_NOT_ALLOWED` (flag), `400 INVALID_REQUEST`.

### 3.3 Supplier 1 failure/error matrix

| Status | Code | Trigger |
|---|---|---|
| 401 | `UNAUTHORIZED` | bad/missing Bearer |
| 429 | `RATE_LIMITED` | token bucket empty (`Retry-After` seconds) |
| 500 | `INTERNAL_ERROR` | `error_rate` roll / unexpected exception |
| 503 | `SUPPLIER_DOWN` | `mode: down` |
| 504 | `DEADLINE_EXCEEDED` | elapsed > `X-Deadline-Ms` |
| 404 | `HOTEL_NOT_FOUND` | unknown hotel (offers/scroll) |
| 404 | `OFFER_NOT_FOUND` | unknown offer |
| 410 | `OFFER_EXPIRED` | offer past `expires_at` |
| 409 | `OFFER_ALREADY_BOOKED` | a night already locked |
| 422 | `CAPACITY_EXCEEDED` | guests > capacity |
| 404 | `BOOKING_NOT_FOUND` | unknown booking ref |
| 409 | `ALREADY_CANCELLED` | cancel after cancel |
| 422 | `CANCELLATION_NOT_ALLOWED` | `cancel_reject` flag |

---

## 4. Supplier 2 — small scale, file + async-webhook booking

**Persona:** tens of thousands of hotels; a single **XML dump with prices inside**; **no real-time offers API**; **asynchronous booking** keyed by `(hotel_id, room_type, nights, guests)` with the terminal result delivered via **webhook** to a client-supplied `callback_url`.

### 4.1 Catalog & data model

- Table `supplier2_hotels`: `supplier_hotel_id`, `name`, `city`, `address`, `stars`, `rooms` (JSONB — **with `price_per_night`**), `updated_at`.
- Table `supplier2_meta` (key/value): `generated_at` (dump freshness, always set), `price_salt` (set only by `regenerate_dump`, drives booking price).
- **Prices ARE stored** — the dump is the price source.
- **No specific rooms — only room types.** The dump's `rooms` JSONB lists types: `room_type_name`, `capacity` (max guests), `rooms_count` (physical rooms of this type, 1–10), `price_per_night`, `currency`, `cancellation_policy`. No photos, no room ids.
- Fixture ids/derivation: `S2-H-%05d` hotels, name `"Ibis {city}"`, `stars = 1 + crc32(hotel_id) % 5`; type values keyed by `hotel_id:room_type` — `capacity = 1 + crc32(key) % 4`, `rooms_count = 1 + crc32(key:count) % 10`, base `price_per_night = crc32(key) % 15000 + 5000`; `updated_at = 2026-01-01T00:00:00Z + crc32(hotel_id) % 86400 s`.
- Hotel `coordinates` (lat/lng) are deterministic and present in the dump (derived from id, not stored as columns).

### 4.2 Endpoints

| Method & path | Rate limit | Counter | Purpose |
|---|---|---|---|
| `GET /dump/hotels.xml` | 1 / 10 min (`Retry-After: 600`) | `dump_requests` | Full snapshot XML (with prices) |
| `POST /api/booking` | 3 rps | `booking_requests` | Async book by hotel+type+nights → `202` + webhook |
| `DELETE /api/booking/{ref}` | 3 rps | `cancel_requests` | Async cancel (query `?reason&callback_url`) → `202` + webhook |
| `POST /admin/simulate`, `GET /admin/state`, `POST /admin/reset` | none | — | Control plane |

There is **no** `/api/offers` and **no** scroll-hotel endpoint. `offers_requests` counter exists but is always `0` (kept for parity).

#### `GET /dump/hotels.xml`

- `Content-Type: application/xml`. Streamed (bounded batches, `ORDER BY supplier_hotel_id`) — never buffered whole.
- **No pagination, no `since`, no `limit`.** One file, full snapshot each time.
- Root carries freshness: `<hotels generated_at="...">`.
- Each `<room>` entry is a **room type**: `<type>`, `<capacity>`, `<rooms_count>`, `<price_per_night currency="RUB">8500.00</price_per_night>`, and a `cancellation_policy` (the dump has no `free_until`; a booking derives it). No room ids, no photos.
- `regenerate_dump` on → before serving, ~5% of hotels get fresh `price_per_night` (re-derived with the new `generated_at` as salt) and `updated_at = now`; then `supplier2_meta.generated_at` (and `price_salt`) are bumped.

#### `POST /api/booking` (async, webhook result)

- Requires `Idempotency-Key` (replay of a stored `202` → `200`).
- Body: `{"hotel_id", "room_type", "nights", "guests", "callback_url"}` (`guests` is a **non-empty list**; only its **count** matters; `nights` is a **positive integer**; `callback_url` must be an absolute `http(s)` URL).
- The stay is anchored to the simulator clock: `check_in = clock's date`, `check_out = check_in + nights`.
- Validation order (synchronous): missing fields → `400 INVALID_REQUEST`; `nights` not a positive integer → `400 INVALID_REQUEST`; bad `callback_url` → `400 INVALID_REQUEST`; unknown hotel → `404 HOTEL_NOT_FOUND`; unknown room type → `404 ROOM_TYPE_NOT_FOUND`; `count(guests) > capacity` → `422 CAPACITY_EXCEEDED`; on any night, active bookings of the type ≥ `rooms_count` → `409 ROOM_UNAVAILABLE`.
- **Books by type — there is no specific-room identity.** Availability is **count-based**: the supplier reserves one of the type's `rooms_count` physical units per night while the booking is `pending`; it never reports which one.
- **Price is re-derived at call time**: `price_per_night = crc32(hotel_id:room_type : price_salt) % 15000 + 5000`; `total_price = price_per_night × nights`. This is the source of truth and may differ from what the client saw in the dump.
- Returns **`202 Accepted`** with a `pending` booking:
  ```json
  {"booking_ref":"S2-BK-...","status":"pending","hotel_id":"S2-H-00001",
   "room_type":"Standard Twin","check_in":"2026-06-01",
   "check_out":"2026-06-05","nights":4,"total_price":"34000.00","price_per_night":"8500.00",
   "currency":"RUB","cancellation_policy":{...},"created_at":"..."}
  ```
- **The terminal result is delivered by webhook** — a JSON POST to `callback_url` with the same body but the final status:
  - `status: "confirmed"` — normally.
  - `status: "rejected"` — when the admin flag `booking_reject` was set at booking time (the calendar reservation is then released).
- **Webhook delivery is lazy**: the result is sent when the booking's due time passes (`webhook_delay_seconds`, default 0) — i.e. on any subsequent request to the simulator. Failed deliveries stay queued and retry. A cancellation while `pending` drops the webhook entirely.
- Because `check_in` is anchored to "now", `free_until = check_in − 1 day` is in the past → cancellation is effectively "5-min grace, then 30%".

#### `DELETE /api/booking/{booking_ref}` (async)

- Requires `Idempotency-Key` (replay of a stored `202` → `200`). **No request body** — the parameters are query parameters: `?reason=<...>&callback_url=<...>` where reason ∈ `{price_changed, client_requested, saga_compensation}` (**no `expired`**) and `callback_url` is an absolute `http(s)` URL.
- **Cancellation is asynchronous, symmetric with booking:** `202` `{"booking_ref","status":"cancel_pending"}`, then a **webhook** delivers the terminal result `{"booking_ref","status":"cancelled"|"cancelled_with_penalty","cancelled_at","penalty"}` to `callback_url` (same lazy-flush delivery).
- **Pending** booking → the confirmation webhook is dropped; the cancellation webhook delivers `cancelled`, `penalty = "0.00"`.
- **Confirmed** booking → penalty is computed at acceptance time (5-min grace / 30%), delivered by the webhook.
- `404 BOOKING_NOT_FOUND`, `409 ALREADY_CANCELLED` (also for `rejected` and in-flight `cancel_pending`), `422 CANCELLATION_NOT_ALLOWED` (flag), `400 INVALID_REQUEST`.

### 4.3 Supplier 2 failure/error matrix

| Status | Code | Trigger |
|---|---|---|
| 401 | `UNAUTHORIZED` | bad/missing Bearer |
| 429 | `RATE_LIMITED` | token bucket empty (`Retry-After` seconds; `600` for dump) |
| 500 | `INTERNAL_ERROR` | `error_rate` roll / unexpected exception |
| 503 | `SUPPLIER_DOWN` | `mode: down` |
| 504 | `DEADLINE_EXCEEDED` | elapsed > `X-Deadline-Ms` |
| 404 | `HOTEL_NOT_FOUND` | unknown hotel |
| 404 | `ROOM_TYPE_NOT_FOUND` | unknown room type |
| 400 | `INVALID_REQUEST` | `nights` not a positive integer |
| 409 | `ROOM_UNAVAILABLE` | on some night, bookings of the type reached `rooms_count` |
| 422 | `CAPACITY_EXCEEDED` | guests > capacity |
| 404 | `BOOKING_NOT_FOUND` | unknown booking ref |
| 409 | `ALREADY_CANCELLED` | cancel after cancel |
| 422 | `CANCELLATION_NOT_ALLOWED` | `cancel_reject` flag |

---

## 5. Supplier 3 — medium scale, scroll API + async polling booking

**Persona:** tens of thousands of hotels; **no dump file** — the catalog is walked with a **scroll API**; room types with prices; **asynchronous booking with status polling**; cancellation with a penalty.

### 5.1 Catalog & data model

- Table `supplier3_hotels`: `supplier_hotel_id`, `name`, `city`, `address`, `stars`, `rooms` (JSONB — room **types** with `price_per_night`), `updated_at`. No meta table: no dump freshness, no price-salt regeneration.
- Room types: `room_type_name`, `capacity` (max guests), `rooms_count` (physical rooms, 1–10), `price_per_night`, `currency`, `cancellation_policy`. No photos, no room ids.
- Fixture ids/derivation: `S3-H-%05d` hotels, name `"Grand {city}"`, `stars = 1 + crc32(hotel_id) % 5`; type values keyed by `hotel_id:room_type` — `capacity = 1 + crc32(key) % 4`, `rooms_count = 1 + crc32(key:count) % 10`, `price_per_night = crc32(key) % 15000 + 5000`; `updated_at = 2026-01-01T00:00:00Z + crc32(hotel_id) % 86400 s`.
- Hotel `coordinates` deterministic, present in the scroll output.

### 5.2 Endpoints

| Method & path | Rate limit | Counter | Purpose |
|---|---|---|---|
| `GET /api/hotels` | 1 req / 60 s | `scroll_requests` | Scroll catalog (pages + `next_cursor`) — slow-cadence pagination seam: the aggregator's per-page cursor persistence is what converges a multi-page catalog across scheduled pulls |
| `POST /api/booking` | 3 rps | `booking_requests` | Async book → `202` |
| `GET /api/booking/{ref}/status` | 20 rps | `status_requests` | Poll the terminal result |
| `POST /api/cancellations` | 3 rps | `cancel_requests` | Async cancel (body `{booking_ref, reason}`) → `202` + poll |
| `POST /admin/simulate`, `GET /admin/state`, `POST /admin/reset` | none | — | Control plane |

No `/api/offers` (`offers_requests` stays `0` for parity).

#### `GET /api/hotels` (scroll)

- Query: `cursor` (opaque token from `next_cursor`, optional) and `limit` (default 100, max 1000).
- Order `supplier_hotel_id` ascending; a full page returns `next_cursor` (last hotel's id); the final page returns `next_cursor: null`.
- Response: `{"hotels":[...], "next_cursor": "S3-H-00100"}`; hotel shape = id / name / city / address / coordinates / stars / rooms (types) / updated_at.

#### `POST /api/booking` (async)

- Requires `Idempotency-Key` (replay of a stored `202` → `200`). Body `{"hotel_id", "room_type", "nights", "guests"}`.
- Same synchronous validation as S2 (`400 INVALID_REQUEST`, `404 HOTEL_NOT_FOUND`, `404 ROOM_TYPE_NOT_FOUND`, `422 CAPACITY_EXCEEDED`, `409 ROOM_UNAVAILABLE` on `rooms_count` exhaustion) and the same anchored dates + count-based availability.
- Returns **`202 Accepted`** with a `pending` booking (full conditions, `status: "pending"`).

#### `GET /api/booking/{booking_ref}/status` (polling)

- The **only** way to learn the terminal result: `pending` until `created_at + confirm_after_seconds` (admin flag, default 5) passes the simulator clock, then **`confirmed`** — or **`rejected`** when the admin `booking_reject` flag is set at poll time (rejection releases the reservation).
- Terminal responses include the full conditions (room type, nights, prices, cancellation policy). `404 BOOKING_NOT_FOUND` for unknown refs.

#### `POST /api/cancellations` (async)

- Body `{"booking_ref": "...", "reason": "..."}` (the booking ref is **in the body**, not the path). `Idempotency-Key` required.
- **Cancellation is asynchronous, symmetric with booking:** `202` `{"booking_ref","status":"cancel_pending"}`; the terminal result is revealed by polling `GET /api/booking/{ref}/status` (after `confirm_after_seconds`), which returns `cancelled` / `cancelled_with_penalty` + `cancelled_at` + `penalty`.
- Pending → `cancelled` (`penalty = "0.00"`); confirmed → within 5-min grace `cancelled`, otherwise `cancelled_with_penalty` (30%).
- `404 BOOKING_NOT_FOUND`, `409 ALREADY_CANCELLED` (terminal / `rejected` / in-flight), `422 CANCELLATION_NOT_ALLOWED`; reason set without `expired`.

### 5.3 Supplier 3 failure/error matrix

| Status | Code | Trigger |
|---|---|---|
| 401 | `UNAUTHORIZED` | bad/missing Bearer |
| 429 | `RATE_LIMITED` | token bucket empty (`Retry-After` seconds) |
| 500 | `INTERNAL_ERROR` | `error_rate` roll / unexpected exception |
| 503 | `SUPPLIER_DOWN` | `mode: down` |
| 504 | `DEADLINE_EXCEEDED` | elapsed > `X-Deadline-Ms` |
| 404 | `HOTEL_NOT_FOUND` | unknown hotel |
| 404 | `ROOM_TYPE_NOT_FOUND` | unknown room type |
| 400 | `INVALID_REQUEST` | malformed input (`nights`, `cursor`, `limit`) |
| 409 | `ROOM_UNAVAILABLE` | on some night, bookings of the type reached `rooms_count` |
| 422 | `CAPACITY_EXCEEDED` | guests > capacity |
| 404 | `BOOKING_NOT_FOUND` | unknown booking ref (status/cancel) |
| 409 | `ALREADY_CANCELLED` | cancel after cancel / after `rejected` |
| 422 | `CANCELLATION_NOT_ALLOWED` | `cancel_reject` flag |

---

## 6. Supplier 4 — tiered-scale jsonl (huge records, ingestion-only)

**Persona:** a catalog whose records are *legitimately huge*: ~10% of hotels
carry a 5–10 MiB `media` payload. S4 exists to exercise the aggregator's
**tiered storage** (small snapshots inline in Postgres, huge ones as blobs in
minio with a ref row). **Ingestion-only for Phase B** — booking/offers
endpoints are a documented follow-up.

### 6.1 Catalog & data model

- Table `supplier4_hotels`: `supplier_hotel_id`, `name`, `city`, `address`,
  `stars` (1–5), `amenities` (JSONB), `rooms` (JSONB), `media` (TEXT, nullable —
  **only rich hotels have it**), `updated_at`.
- Index on `(updated_at, supplier_hotel_id)` for the incremental cursor.
- Fixtures: ids `S4-H-%06d` / `S4-R-%06d`, names `"Hotel {index} {city}"`,
  same deterministic derivations as S1 (`crc32`-based stars/capacity/`updated_at`).
  **Every 10th hotel is rich** (index-based rule → exactly 10% at any seed size):
  its `media` is a deterministic pseudo-random text, 5–10 MiB, unique per hotel.
  Normal hotels have **no `media` key at all** (never `"media": null`).
- **Contract:** records up to **16 MiB** are legal; above that the aggregator
  rejects the record whole into quarantine (same Phase A path).

### 6.2 Endpoints

| Method & path | Rate limit | Counter | Purpose |
|---|---|---|---|
| `GET /dump/hotels.jsonl` | 1 rps | `dump_requests` | Incremental catalog pull (rich records included) |
| `POST /admin/simulate`, `GET /admin/state`, `POST /admin/reset` | none | — | Control plane |

#### `GET /dump/hotels.jsonl`

- `Content-Type: application/x-ndjson`, one hotel per line. **Prices are absent.**
- **Transport: CHUNKED STREAMING, no `Content-Length`** — the opposite of S1's
  buffered dump. The aggregator must read the stream line by line.
- **Byte-bounded pages:** a page stops at `limit` rows OR ~64 MiB of
  accumulated `media`, whichever comes first (a 1000-row page of rich records
  would be ~10 GiB). The full/short cursor logic is unchanged: a page stopped
  by the byte cap still sets `X-Next-Since` (the last included row's
  `updated_at`) because more rows follow.
- **Aggregator-side sub-paging:** the adapter splits one streamed response
  into sub-pages of its own raw-byte budget (~32 MiB) — holding a whole 64 MiB
  page would cost ~2× in memory (raw line + decoded array per record). An
  intermediate sub-page's cursor is its last row's `updated_at` (the value the
  sim would emit); the final sub-page uses the response's `X-Next-Since`. The
  pull sees more, smaller pages — the transaction-per-page machinery is
  unchanged.
- Query: `since` (optional ISO-8601, strict `updated_at > since`), `limit`
  (default 1000, max 10000). Order: `updated_at ASC, supplier_hotel_id ASC`.
- **Failure injection — `truncate_dump_after_lines=N`:** the stream is cut off
  **mid-record** after N lines (no trailing newline). A truncated response must
  make the aggregator fail loudly — a partial page must never look like a
  successful pull. (A cut exactly at a line boundary is indistinguishable from
  a complete page; the sim cuts mid-record on purpose.)
- `mutate_dump` on → before serving, ~5% of rows get `updated_at = now`.

### 6.3 Supplier 4 failure/error matrix

| Lever | Effect |
|---|---|
| `mode: down` | `503 SUPPLIER_DOWN` |
| `mode: slow` + `latency_ms` | response delayed |
| `error_rate` | `500 INTERNAL_ERROR` |
| `truncate_dump_after_lines=N` | dump stream cut mid-record after N lines (transport failure, HTTP 200) |
| `X-Deadline-Ms` | `504 DEADLINE_EXCEEDED` |
| dump > 1 rps | `429 RATE_LIMITED` + `Retry-After` |

## 7. Differences at a glance

| Dimension | Supplier 1 | Supplier 2 | Supplier 3 | Supplier 4 | Aggregator consequence |
|---|---|---|---|---|---|
| **Scale persona** | millions of hotels | tens of thousands | tens of thousands | catalog with ~10% 5–10 MiB records | fixture size + catalog strategy |
| **Delivery mode** | incremental `jsonl` dump (`since`/`limit`) + point lookup | full `xml` snapshot (no pagination) | **scroll API** (`cursor`/`limit`) | incremental `jsonl` dump (`since`/`limit`) | four ingestion adapters |
| **Transport** | **buffered**, `Content-Length` | streamed | plain JSON | **chunked streaming**, no `Content-Length`, byte-bounded pages | two jsonl transport modes to absorb; truncation must fail loudly |
| **Prices in catalog** | **No** | **Yes** (types) | **Yes** (types) | **No** | S1/S4 need `/offers` (S4's is a follow-up); S2/S3 price from catalog |
| **Real-time offers** | `POST /api/offers` (TTL 30 min) | none | none | none yet (follow-up) | search fan-out: S1 only |
| **Booking key** | `offer_id` (from offers) | `hotel_id + room_type + nights` | `hotel_id + room_type + nights` | none yet (follow-up) | three booking adapters |
| **Booking outcome** | **synchronous** (`201` in the request) | **async webhook** (`202` → POST to `callback_url`) | **async polling** (`202` → `GET /status`) | none yet (follow-up) | saga must await webhooks and poll; uniform `202` client contract |
| **Booking price** | frozen from offer | re-derived at call time (drift possible) | static from catalog (no salt) | — | S1 trust offer; S2 re-check on webhook; S3 re-check on status |
| **Availability signal** | offer-time + booking-time `409` | booking-time only, count-based `409` | booking-time only, count-based `409` | — | only S1 has a search-time signal |
| **Guest model** | offers: int; booking: named guests | list (count only) | list (count only) | — | S2/S3 never validate guest identity |
| **Cancellation reasons** | `price_changed, client_requested, expired, saga_compensation` | `price_changed, client_requested, saga_compensation` | `price_changed, client_requested, saga_compensation` | — | `expired` valid only for S1 |
| **Catalog rate limit** | 1 rps | 1 / 10 min | 1 req / 60 s (scroll) | 1 rps | different backoff per supplier |
| **Booking/status rps** | offers 20, bookings 5, cancel 3 | booking 3, cancel 3 | booking 3, status 20, cancel 3 | — | per-supplier rate-limit config |
| **Error vocabulary** | `OFFER_*` | `ROOM_TYPE_NOT_FOUND/ROOM_UNAVAILABLE` | `ROOM_TYPE_NOT_FOUND/ROOM_UNAVAILABLE` | none beyond transport | mapping layer must translate |
| **Freshness flag** | `updated_at` cursor | `generated_at` header | none (scroll is live) | `updated_at` cursor | stale-detection differs per supplier |
| **Admin drift flag** | `mutate_dump` | `regenerate_dump` | — | `mutate_dump`, `truncate_dump_after_lines` | drift levers: S1 timestamps, S2 prices, S4 truncation |

---

## 8. Aggregation challenges (what each seam forces you to build)

Mapped to the plan's `P#` and `Flow` labels.

### 8.1 Ingestion — three formats, one canonical stream (Flow A, P1/P2/P3)

- **S1 `jsonl`** is a paginated cursor (`since`/`limit`/`X-Next-Since`) with an `updated_at` that many rows share → the adapter must implement cursor logic **and** tolerate skipped shared-cutoff rows (or switch to scroll). It also supports a **point lookup** (`GET /api/hotels/{id}`) as a secondary channel.
- **S2 `xml`** is a **full snapshot every time** with no pagination → the adapter must **stream** (never load whole) and do a full-refresh/replace (or diff by `supplier_hotel_id`), keyed off `generated_at`.
- **S3 scroll** is a token-based page walk (`cursor`/`limit`/`next_cursor`) → the adapter just follows `next_cursor` until `null`; it never loads the whole catalog.
- All three must normalize into the same internal events (`NormalizedHotelEvent` / `NormalizedRoomEvent`) so the canonical layer never sees `jsonl` vs `xml` vs `scroll` (P1/P2). Supplier-specific extras go to JSONB (P3).
- **S1's dump has no prices; S2's dump and S3's scroll pages (room types) do.** The canonical `offer`/price flow cannot come from S1's dump — only from S1's `/offers`.

### 8.2 Search & pricing — static vs real-time (Flow B, P4/P5/P6)

- For **S2** and **S3**, price and room data come from the catalog (static snapshot; `generated_at` marks S2's freshness, S3's scroll is live). The Gateway does **not** call them for price — it reports the cached catalog price.
- For **S1**, price is only available via a **real-time `/offers` call** (30-min TTL). The aggregator must cache these offers (TTL) and re-fetch/verify at booking.
- Fan-out to S1 `/offers` is a **real-time dependency**: it needs a deadline, a per-supplier breaker, and a per-supplier rate limiter (P5/P6). S2/S3 contribute nothing to real-time price, so a slow/down S2/S3 must not block the S1 path.
- **Grouping by room type** (P9): three vocabularies (`Standard Double` / `Standard Twin` / `Classic Room`, …). A persisted link table (`supplier_room_type_links` → `canonical_room_types`, with `confidence`) is where they meet; the API reads persisted links only (no fuzzy matching on the hot path).
- **Availability asymmetry:** S1 signals availability at offer time — `POST /api/offers` omits rooms whose nights are already locked — but it **re-checks the lock at booking** (`409 OFFER_ALREADY_BOOKED`). S2 and S3 have **no offer-time signal at all**; availability is only known at booking (`409 ROOM_UNAVAILABLE` once every physical room of the type is booked on some night). Net: **any supplier can `409` at booking**; only S1 gives a search-time hint. Search may show S1 as "currently available" but S2/S3 as "price only, availability unknown".

### 8.3 Booking — one canonical flow, three outcome modes (Flow C, P7/P10)

- **S1 is synchronous**: it requires an `offer_id` produced moments earlier by `/offers`; the booking reuses the frozen offer price. The aggregator stores that `offer_id` and handles `410 OFFER_EXPIRED` by re-fetching offers and retrying.
- **S2 is async via webhook**: `hotel_id + room_type + nights` + a `callback_url` → `202 pending` → the terminal result (`confirmed`/`rejected`) arrives as a webhook POST. The aggregator must run a **webhook receiver** (with `message_id` inbox dedupe) and a **CHECK_PRICE** step on the webhook's `total_price`, compensating on drift.
- **S3 is async via polling**: `hotel_id + room_type + nights` → `202 pending` → the aggregator **polls** `GET /status` (a Phase-6 batch job) until `confirmed`/`rejected`, then checks the price.
- **Uniform client contract**: because S2/S3 cannot answer synchronously, the aggregator's own booking endpoint returns **`202 Accepted` + a booking id**; the client learns the outcome via `GET /bookings/{id}` (and the outbox events power a future notifier). Sync S1 resolves within the request ("async but immediate").
- **Guest-count validation (P10):** S1 checks capacity at `/offers` (int) and again at booking (list); S2/S3 check `count(guests)` against the room type's `capacity`. The aggregator must validate `guests ≤ capacity` **before** calling any supplier.
- **Idempotency (P7):** every supplier honors `Idempotency-Key`, but that only dedupes *within one supplier*. The **cross-system** dedupe (our booking row + outbox + `Idempotency-Key`) is the aggregator's job. Map our key → supplier call, and remember each supplier's returned `booking_ref` for webhook/poll correlation.

### 8.4 Cancellation & compensation (Flow C, P7)

- All three support penalty-based cancellation (`cancelled` vs `cancelled_with_penalty`), and S2/S3 additionally allow cancelling **while pending** (free, no penalty).
- **Cancellation is async for S2/S3 and has three different contract shapes** — the aggregator's cancellation port needs three adapters:
  - **S1**: `POST /api/bookings/{booking_ref}/cancel` with a JSON body `{reason}` → synchronous `200`.
  - **S2**: `DELETE /api/booking/{booking_ref}?reason=…&callback_url=…` (no body) → `202 cancel_pending` + webhook.
  - **S3**: `POST /api/cancellations` with a JSON body `{booking_ref, reason}` → `202 cancel_pending` + polling.
- **Reason vocabulary differs:** S1 accepts `expired`; S2/S3 do **not**. The SAGA's compensation step must pick a reason valid for the supplier it is compensating (`saga_compensation` is valid everywhere — use that).
- `409 ALREADY_CANCELLED` (and S2/S3's `rejected` state) is a **success** from a compensation standpoint — treat it as "already done", don't retry-error.
- For async suppliers, compensation must also cover the **pending window**: timeout the saga, cancel the pending booking (async), and never let a late webhook resurrect it (the inbox dedupes, and the supplier drops the confirmation webhook on pending-cancel).

### 8.5 Failure isolation (P5/P6/P11/P12)

- All three expose the same failure levers (`down`/`slow`/`error_rate`), so the circuit breaker + rate limiter + deadline can be tested identically, but with **different numeric limits** (S1 dump 1 rps vs S2 dump 1/10 min vs S3 scroll 1 req/60 s; booking/status rps differ).
- `slow` + `X-Deadline-Ms` demonstrates the **deadline** budget: a slow S1 `/offers` must not stall the search response. The aggregator's fan-out needs a shared deadline (`allSettled` + per-supplier timeout).
- Structured logs carry `supplier_id`, so "which supplier was slow/down" is answerable from a single `docker compose logs` view (P12).

### 8.6 Rate-limit & breaker config table (what the adapters must encode)

| Supplier | Catalog | Offers | Booking | Status | Cancel |
|---|---|---|---|---|---|
| S1 | dump 1 rps | 20 rps | 5 rps | — | 3 rps |
| S2 | dump 1 / 600 s | — | 3 rps | — (webhook push) | 3 rps |
| S3 | scroll 1 req / 60 s | — | 3 rps | 20 rps (polling) | 3 rps |

### 8.7 Aggregator-side record contract (reject + quarantine)

The aggregator enforces a **per-supplier record contract** at the normalization
point (policy: no silent truncation — a violating record is rejected WHOLE):

| Limit | Value | Violation → reason_code |
|---|---|---|
| max record bytes (wire body or re-encoded snapshot) | 262 144 (256 KiB) | `record_too_large` |
| description chars | 10 000 | `description_too_long` |
| photos per hotel | 20 | `too_many_photos` |
| photo URL chars | 2 048 | `photo_url_too_long` |
| rooms per hotel | 500 | `too_many_rooms` |

A violation is treated as a **supplier bug**: the record is written to
quarantine (full body as a content-addressed object in minio + a slim
`raw_quarantine` index row), counted (`ingestion.quarantined`) and logged
(`raw_rejected`), and nothing of it is ingested — no link row, no outbox
event, no canonical record. The rest of the page continues.

---

## 9. Gotchas & edge cases

1. **S1 dump cursor skips rows sharing the cutoff timestamp.** If the aggregator re-uses `X-Next-Since` naively, it can miss rows. Prefer the point lookup (`GET /api/hotels/{id}`) for refreshes, or account for the shared-timestamp skip.
2. **S2 booking price drift is by design.** Never assume the webhook's `total_price` equals the cached dump price. Always compare and compensate.
3. **Availability is a booking-time property for every supplier.** S2/S3 have no offer-time signal — `409 ROOM_UNAVAILABLE` (all of the type's `rooms_count` units booked on some night) only surfaces at booking. S1 *does* filter locked rooms at offer time, but still re-checks at booking (`409 OFFER_ALREADY_BOOKED`). Treat booking-time `409` as a normal, retryable outcome.
4. **S1 offers expire in 30 min.** Cache them with TTL < 30 min, and handle `410 OFFER_EXPIRED` at booking by re-fetching.
5. **S2's webhook is lazy.** The terminal result is delivered on the next request to the simulator (`webhook_delay_seconds`). The aggregator's webhook receiver must tolerate late arrivals; the saga timeout + compensation covers the "never arrived" case. A webhook for a *cancelled-while-pending* booking is never sent.
6. **S3's status polls are the only outcome channel.** Poll with backoff; the result flips after `confirm_after_seconds`, and `booking_reject` can turn it into `rejected` — a poll-driven saga must treat `rejected` like a failure (compensate).
7. **Different `guests` shapes.** S1 booking wants named guests; S2/S3 only count. The aggregator should send the richer shape to S1 and a (possibly reduced) list to S2/S3.
8. **Bookings/idempotency are now durable in the sims** (Postgres/Redis), but only admin flags/counters are in-memory. The aggregator's own durable booking row (and outbox) is still the source of truth — never trust a simulator's state as the cross-system record.
9. **Admin routes bypass auth and failure simulation.** `/admin/simulate` is unauthenticated; keep the sims on an internal network and don't expose `/admin/*` publicly.
10. **`RATE_LIMITED` vs `SUPPLIER_DOWN` vs `INTERNAL_ERROR` all happen before the handler** — they don't bump counters. Don't use counters to infer attempted requests under failure; use the Gateway's own logs.
11. **S2 `Retry-After: 600`** on the dump means a second dump within 10 minutes is rejected — the ingestion scheduler must respect this window.
12. **All sims return decimal-string money.** Parse with a decimal type, never float; penalties round half-up to cents.
13. **S4's dump is chunked streaming and byte-bounded.** Never read it with `getContent()`; a page can carry ~64 MiB of media. And a **truncated stream is a transport failure, not an empty page** — the aggregator must fail loudly on an incomplete record.
14. **S4's `media` key is absent (not null) for normal hotels.** Tiering decisions must check presence, not null-ness.

---

## 10. Quick reference cheat sheet

### Supplier 1

```
Base: http://host:8081   Auth: Bearer SUPPLIER1_TOKEN

GET  /dump/hotels.jsonl?since=<iso>&limit=<1..10000>   → ndjson (no prices), X-Next-Since
GET  /api/hotels/{supplier_hotel_id}                    → one hotel (no prices)
POST /api/offers            {hotel_id,check_in,check_out,guests:int} → {offers:[{offer_id,...}]}
POST /api/bookings          {offer_id,guests:[{first_name,last_name,passport}]} → 201 booking_ref
POST /api/bookings/{ref}/cancel  {reason: price_changed|client_requested|expired|saga_compensation} → {penalty,status}

Admin: POST /admin/simulate {mode,latency_ms,error_rate,cancel_reject,mutate_dump}
       GET  /admin/state    {mode,...,counters,active_offers,active_bookings,active_idempotency_keys}
       POST /admin/reset

Errors: HOTEL_NOT_FOUND, OFFER_NOT_FOUND, OFFER_EXPIRED, OFFER_ALREADY_BOOKED,
        CAPACITY_EXCEEDED, BOOKING_NOT_FOUND, ALREADY_CANCELLED, CANCELLATION_NOT_ALLOWED,
        IDEMPOTENCY_KEY_REQUIRED, UNAUTHORIZED, RATE_LIMITED, SUPPLIER_DOWN,
        DEADLINE_EXCEEDED, INTERNAL_ERROR, INVALID_REQUEST, NOT_FOUND
```

### Supplier 2

```
Base: http://host:8082   Auth: Bearer SUPPLIER2_TOKEN

GET  /dump/hotels.xml                                    → XML (prices + generated_at)
POST /api/booking          {hotel_id,room_type,nights,guests:[],callback_url} → 202 pending booking_ref
      then webhook POST to callback_url → {booking_ref,status: confirmed|rejected,total_price,...}
DELETE /api/booking/{ref}?reason=<r>&callback_url=<url>  → 202 cancel_pending; then webhook {status:cancelled|cancelled_with_penalty,penalty}

Admin: POST /admin/simulate {mode,latency_ms,error_rate,cancel_reject,regenerate_dump,webhook_delay_seconds,booking_reject}
       GET  /admin/state    {mode,...,counters,active_bookings,pending_bookings,pending_webhooks,generated_at}
       POST /admin/reset

Errors: HOTEL_NOT_FOUND, ROOM_TYPE_NOT_FOUND, ROOM_UNAVAILABLE,
        CAPACITY_EXCEEDED, BOOKING_NOT_FOUND, ALREADY_CANCELLED, CANCELLATION_NOT_ALLOWED,
        IDEMPOTENCY_KEY_REQUIRED, UNAUTHORIZED, RATE_LIMITED, SUPPLIER_DOWN,
        DEADLINE_EXCEEDED, INTERNAL_ERROR, INVALID_REQUEST, NOT_FOUND
```

### Supplier 3

```
Base: http://host:8083   Auth: Bearer SUPPLIER3_TOKEN

GET  /api/hotels?cursor=<tok>&limit=<1..1000>            → {hotels:[...],next_cursor}
POST /api/booking          {hotel_id,room_type,nights,guests:[]} → 202 pending booking_ref
GET  /api/booking/{ref}/status                           → {booking_ref,status: pending|confirmed|rejected,...}
POST /api/cancellations      {booking_ref,reason} → 202 cancel_pending; then GET /status → cancelled|cancelled_with_penalty

Admin: POST /admin/simulate {mode,latency_ms,error_rate,cancel_reject,booking_reject,confirm_after_seconds}
       GET  /admin/state    {mode,...,counters,active_bookings,pending_bookings,hotel_count}
       POST /admin/reset

Errors: HOTEL_NOT_FOUND, ROOM_TYPE_NOT_FOUND, ROOM_UNAVAILABLE,
        CAPACITY_EXCEEDED, BOOKING_NOT_FOUND, ALREADY_CANCELLED, CANCELLATION_NOT_ALLOWED,
        IDEMPOTENCY_KEY_REQUIRED, UNAUTHORIZED, RATE_LIMITED, SUPPLIER_DOWN,
        DEADLINE_EXCEEDED, INTERNAL_ERROR, INVALID_REQUEST, NOT_FOUND
```

### Supplier 4

```
Base: http://host:8085   Auth: Bearer SUPPLIER4_TOKEN

GET  /dump/hotels.jsonl?since=<iso>&limit=<1..10000>
       → ndjson, CHUNKED STREAMING (no Content-Length), byte-bounded pages
         (~64 MiB media), X-Next-Since on full pages; ~10% of records carry a
         5-10 MiB `media` field (absent — never null — on normal hotels)

Admin: POST /admin/simulate {mode,latency_ms,error_rate,truncate_dump_after_lines,mutate_dump}
       GET  /admin/state    {mode,...,counters,hotel_count}
       POST /admin/reset

Errors: UNAUTHORIZED, RATE_LIMITED, SUPPLIER_DOWN, DEADLINE_EXCEEDED,
        INTERNAL_ERROR, INVALID_REQUEST, NOT_FOUND
```

---

## 11. One-line mental model

- **S1** = *pull catalog → ask for offers → book the offer (synchronously).* Price is real-time and ephemeral; availability is known at offer time; booking is a frozen-price handoff.
- **S2** = *pull catalog (types + prices) → book the room type → await the webhook.* Price is static-but-drifting; availability is count-based and unknown until you book; the webhook is the final word on status and price.
- **S3** = *scroll the catalog (types + prices) → book the room type → poll the status.* Price is static from the catalog; the poll result is the final word on status and price.
- **S4** = *pull the jsonl dump and tier its snapshots.* ~10% of records are 5–10 MiB and stream in chunked; the aggregator streams them line by line, fails loudly on truncation, and stores huge snapshots as blobs in minio (inline below 256 KiB) — the hot path never notices.

The aggregator's job is to make these four look like **one** supplier to the product: one canonical model, one search API, one booking SAGA with a **uniform `202` client contract** — with the heterogeneity confined to the ingestion adapters (inbound) and the booking adapters + webhook receiver + polling batch (outbound).
