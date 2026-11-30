# supplier2-sim

Stateful HTTP simulator of Supplier 2.

It stands in for a small-scale supplier: tens of thousands of hotels, **one XML dump with prices inside**, **no real-time offers API**, **asynchronous booking** by `(hotel_id, room_type, nights, guests)` with the terminal result delivered via **webhook** to a client-supplied `callback_url`, cancellation with a penalty, and an admin panel that injects failures. The Gateway adapters, SAGA, and payment flow are out of scope. This is a deterministic test double, not a production supplier.

Three invariants shape the whole contract:

1. **Prices are inside the dump.** The catalog stores `price_per_night` per room type. The dump is a stale snapshot whose freshness is marked by `generated_at`.
2. **No real-time offers.** There is no `/api/offers`. Booking is the only price source of truth.
3. **Booking is asynchronous.** `POST /api/booking` answers `202` (`pending`); the final status (`confirmed` / `rejected`) arrives later as a webhook to the `callback_url` supplied in the request. The webhook's `total_price` is the source of truth and may differ from the dump (price drift).

## Storage

| Data | Where | Survives restart |
|---|---|---|
| Hotel catalog (with prices) + `generated_at` | PostgreSQL `supplier2_hotels` + `supplier2_meta` | Yes |
| Bookings, reservations, outbound webhooks | PostgreSQL `supplier2_bookings`, `supplier2_reservations`, `supplier2_webhooks` | Yes |
| Idempotency keys, rate-limit buckets | Redis (TTL-bounded; keys `s2:*`) | Yes (TTL) |
| Admin flags, counters | PHP memory (process-local) | No |

Runtime state is external (Postgres + Redis), so it no longer leaks or grows in the FrankenPHP process. Admin flags/counters are the only in-memory state — small, fixed, process-local test controls. `num 1` is kept for simplicity; the shared state is external so multiple workers are possible.

Under `php -S`, admin flags/counters reset between requests (process re-runs); bookings/webhooks/idempotency/rate-limits survive because they live in Postgres/Redis.

## Run

From the repository root:

```bash
docker compose up supplier2-sim
```

The simulator listens on port **8080** inside the container and is published on **8082**. Postgres is published on **5432**. The entrypoint applies `db/schema.sql` and does not seed hotels.

Locally, against a Postgres you already have:

```bash
cd supplier2-sim
composer install
export SUPPLIER2_TOKEN=supplier2-dev-token
export SUPPLIER2_PORT=8082
export DATABASE_URL=postgresql://suppliers:suppliers@127.0.0.1:5432/supplier2
export SUPPLIER2_REDIS_URL=tcp://127.0.0.1:6379
php bin/migrate
php bin/generate-fixtures supplier2 --hotels=20000
php -S 0.0.0.0:8082 -t public public/index.php
```

`php -S` needs the `pdo_pgsql` extension. The image used by Compose installs it.

## Config

| Variable | Role |
|---|---|
| `SUPPLIER2_TOKEN` | Bearer token for every non-admin route. Default `supplier2-dev-token` when unset. |
| `SUPPLIER2_PORT` | Listen port. `8082` for a local PHP server, `8080` inside Compose. The app does not bind the port itself; the server does. |
| `DATABASE_URL` | `postgresql://user:pass@host:5432/dbname` or a `pgsql:` DSN. Required. |
| `SUPPLIER2_REDIS_URL` | Redis DSN for idempotency/rate-limits, e.g. `tcp://127.0.0.1:6379`. Defaults to `tcp://127.0.0.1:6379`. |

## Seed

```bash
php bin/migrate
php bin/generate-fixtures supplier2 --hotels=20000 --rooms-per-hotel=2
```

`--rooms-per-hotel` defaults to 2. Re-running **truncates** `supplier2_hotels` and inserts again. Rows are streamed in batches of 2000 (`INSERT ... ON CONFLICT DO NOTHING`) so a large seed does not build the whole catalog in memory. PDO has no COPY protocol; the batch insert is the supported path.

Ids, names, stars, capacities, and `updated_at` are pure functions of the index (`crc32`). Nothing random is stored:

- Hotel id: `S2-H-%05d`. Supplier 2 has **no room ids** — the dump lists room *types*.
- Name: `Ibis {city}` with city cycled from a fixed list.
- `stars`: `1 + crc32(hotel_id) % 5`.
- Room type values, keyed by `hotel_id:room_type`:
  - `capacity`: `1 + crc32(key) % 4` (max guests).
  - `rooms_count`: `1 + crc32(key:count) % 10` (physical rooms of this type).
  - Base `price_per_night`: `crc32(key) % 15000 + 5000` rubles.
- `updated_at`: `2026-01-01T00:00:00Z` plus `crc32(hotel_id) % 86400` seconds.

The seed stamps `supplier2_meta.generated_at` and clears `supplier2_meta.price_salt`, so bookings use the base (unsalted) price until a regenerate.

## Endpoints

Base URL on the host is `http://127.0.0.1:8082` (Compose publishes container port 8080 there).

```bash
BASE=http://127.0.0.1:8082
AUTH="Authorization: Bearer supplier2-dev-token"
```

Every non-admin route requires `Authorization: Bearer <SUPPLIER2_TOKEN>`. A missing or wrong token is `401 UNAUTHORIZED`. Admin routes ignore that header.

Middleware order: auth, failure simulation, deadline, rate limit, handler. Admin routes skip auth, failure simulation, the deadline, and the rate limit. `X-Deadline-Ms` is optional on non-admin routes; elapsed time past the deadline is `504 DEADLINE_EXCEEDED`.

Every error body is JSON:

```json
{"code": "HOTEL_NOT_FOUND", "message": "Hotel not found"}
```

Money amounts are decimal strings (`"8500.00"`). Instants are ISO-8601 UTC. Each response includes `X-Request-Id`. Stderr gets one JSON log line per request: `request_id`, `endpoint`, `supplier_id` (`supplier2`), `outcome`.

These failures come from middleware, before the handler, and do not increment counters:

| Status | Code | When |
|---|---|---|
| 401 | `UNAUTHORIZED` | Bearer token mismatch. Admin routes are exempt. |
| 429 | `RATE_LIMITED` | Token bucket for that token and endpoint is empty. `Retry-After` is in seconds. |
| 500 | `INTERNAL_ERROR` | `error_rate` roll failed, or an unexpected exception. |
| 503 | `SUPPLIER_DOWN` | `mode` is `down`. |
| 504 | `DEADLINE_EXCEEDED` | Elapsed time is greater than `X-Deadline-Ms`. |

Rate limits are a token bucket per bearer token and endpoint.

| Endpoint | Limit |
|---|---|
| `GET /dump/hotels.xml` | 1 request / 10 min (`Retry-After: 600`) |
| `POST /api/booking` | 3 rps |
| `DELETE /api/booking/{ref}` | 3 rps |

Counters (`dump_requests`, `offers_requests`, `booking_requests`, `cancel_requests`) increment when that handler starts, including business errors and idempotent replays. `offers_requests` is always `0` — there is no real-time lookup. End-to-end tests read `GET /admin/state` to see those counts.

### `GET /dump/hotels.xml`

Full snapshot, one XML file, no pagination, no `since`, no `limit`. `Content-Type: application/xml`. The document is streamed: rows are pulled in bounded batches ordered by `supplier_hotel_id`, so a 50 MB dump is never held in memory.

```xml
<?xml version="1.0" encoding="UTF-8"?>
<hotels generated_at="2026-11-07T03:00:00Z">
  <hotel id="S2-H-00001" stars="4" updated_at="2026-01-01T00:10:03Z">
    <name>Ibis Moscow</name>
    <city>Moscow</city>
    <address>12 Moscow Street</address>
    <coordinates lat="55.7558" lng="37.6173" />
    <rooms>
      <room>
        <type>Standard Twin</type>
        <capacity>2</capacity>
        <rooms_count>10</rooms_count>
        <price_per_night currency="RUB">8500.00</price_per_night>
        <cancellation_policy>
          <type>free_until</type>
          <free_until></free_until>
          <penalty_percent>0</penalty_percent>
        </cancellation_policy>
      </room>
    </rooms>
  </hotel>
</hotels>
```

When `regenerate_dump` is on, a random ~5% of hotels get fresh `price_per_night` (re-derived with the new `generated_at` as salt) and `updated_at = now()`; then `supplier2_meta.generated_at` is updated. Counter: `dump_requests`.

```bash
curl -sS -H "$AUTH" "$BASE/dump/hotels.xml"
```

### `POST /api/booking` (async webhook)

Book by hotel and room type, with no `offer_id` (and no client dates — the stay is "N nights starting now"). Header `Idempotency-Key` is required. The key is remembered for 24 hours; the same key returns the stored body (`202` replayed as `200`). The booking is **asynchronous**: the endpoint answers `202` with a `pending` booking, and the **terminal result arrives later as a webhook** to the `callback_url` supplied in the request.

```json
{
  "hotel_id": "S2-H-00001",
  "room_type": "Standard Twin",
  "nights": 4,
  "guests": [{"first_name": "Ada", "last_name": "Lovelace", "passport": "P123456"}],
  "callback_url": "http://aggregator:8080/internal/suppliers/supplier2/booking-status"
}
```

`callback_url` is required and must be an absolute `http(s)` URL, else `400 INVALID_REQUEST`. Synchronous validation stays: unknown hotel → `404 HOTEL_NOT_FOUND`, unknown room type → `404 ROOM_TYPE_NOT_FOUND`, guests > capacity → `422 CAPACITY_EXCEEDED`, the type's `rooms_count` exhausted → `409 ROOM_UNAVAILABLE`.

The supplier has no specific-room identity: booking by type means "give me any of the type's physical rooms for N nights". The final price is computed at call time: `price_per_night = crc32(hotel_id:room_type:salt) % 15000 + 5000`, where `salt` is the current `supplier2_meta.price_salt` (set by `regenerate_dump`). This is the source of truth — it can differ from what the client saw in the dump.

Availability is **count-based**: one unit of the type's `rooms_count` is reserved per night while the booking is `pending`; it is released if the booking is rejected or cancelled.

**Webhook delivery (lazy):** the terminal result is POSTed to `callback_url` as `application/json` when the booking's due time arrives (admin flag `webhook_delay_seconds`, default 0 — i.e. the next request to the simulator). Failed deliveries stay queued and retry on later requests. The payload is the booking body with the final status:

```json
{
  "booking_ref": "S2-BK-39623b52d81a",
  "status": "confirmed",
  "hotel_id": "S2-H-00001",
  "room_type": "Standard Twin",
  "check_in": "2026-06-01",
  "check_out": "2026-06-05",
  "nights": 4,
  "total_price": "34000.00",
  "price_per_night": "8500.00",
  "currency": "RUB",
  "cancellation_policy": { "type": "free_until", "free_until": "2026-05-31T00:00:00Z", "penalty_percent": 0 },
  "created_at": "2026-06-01T12:00:00Z"
}
```

The final status is **`confirmed`**, or **`rejected`** when the admin `booking_reject` flag is set at booking time.

| Status | Code | When |
|---|---|---|
| 202 | | Accepted. `pending` body below. |
| 200 | | Idempotent replay of an acceptance. |
| 400 | `IDEMPOTENCY_KEY_REQUIRED` | Header missing or blank. |
| 400 | `INVALID_REQUEST` | Missing field, malformed value, or bad `callback_url`. |
| 404 | `HOTEL_NOT_FOUND` | Unknown `hotel_id`. |
| 404 | `ROOM_TYPE_NOT_FOUND` | Unknown `room_type`. |
| 409 | `ROOM_UNAVAILABLE` | Every physical room of the type is booked on some night of the stay. |
| 422 | `CAPACITY_EXCEEDED` | More guests than the room capacity. |

`202` body:

```json
{
  "booking_ref": "S2-BK-39623b52d81a",
  "status": "pending",
  "hotel_id": "S2-H-00001",
  "room_type": "Standard Twin",
  "check_in": "2026-06-01",
  "check_out": "2026-06-05",
  "nights": 4,
  "total_price": "34000.00",
  "price_per_night": "8500.00",
  "currency": "RUB",
  "cancellation_policy": {
    "type": "free_until",
    "free_until": "2026-05-31T00:00:00Z",
    "penalty_percent": 0
  },
  "created_at": "2026-06-01T12:00:00Z"
}
```

Counter: `booking_requests`.

```bash
curl -sS -H "$AUTH" -H "Content-Type: application/json" \
  -H "Idempotency-Key: book-1" \
  -d '{"hotel_id":"S2-H-00001","room_type":"Standard Twin","nights":4,"guests":[{"first_name":"Ada","last_name":"Lovelace","passport":"P123456"}],"callback_url":"http://localhost:9999/hook"}' \
  "$BASE/api/booking"
```

### `DELETE /api/booking/{booking_ref}` (async)

Cancel a pending or confirmed booking, **asynchronously** — the endpoint answers `202` and the terminal result (`cancelled` / `cancelled_with_penalty`) arrives via webhook, exactly like booking. Header `Idempotency-Key` is required (replay of a stored `202` → `200`). **No request body** — the parameters are query parameters: `?reason=<…>&callback_url=<…>`. `reason` is one of `price_changed`, `client_requested`, `saga_compensation`; `callback_url` must be an absolute `http(s)` URL.

- **Pending** booking → the booking's confirmation webhook is dropped; the cancellation webhook delivers `cancelled` with `penalty = "0.00"`.
- **Confirmed** booking → the penalty is computed when the cancellation is accepted, using the simulator clock:
  - `now - created_at` ≤ 5 minutes: `penalty` is `"0.00"`, status `cancelled`.
  - otherwise: `penalty` is 30% of `total_price`, status `cancelled_with_penalty`.

Because `check_in` is anchored to "now", `free_until = check_in − 1 day` is always in the past, so in practice only the 5-minute grace and the 30% branch apply.

`202` body: `{"booking_ref":"…","status":"cancel_pending"}`. The terminal webhook payload:

```json
{
  "booking_ref": "S2-BK-…",
  "status": "cancelled",
  "cancelled_at": "2026-06-01T12:00:00Z",
  "penalty": "0.00"
}
```

Room/date reservations are released when the cancellation webhook is delivered.

| Status | Code | When |
|---|---|---|
| 202 | | Cancellation accepted (`cancel_pending`). |
| 200 | | Idempotent replay of a cancellation. |
| 400 | `IDEMPOTENCY_KEY_REQUIRED` | Header missing or blank. |
| 400 | `INVALID_REQUEST` | `reason`/`callback_url` missing or invalid. |
| 404 | `BOOKING_NOT_FOUND` | Unknown `booking_ref`. |
| 409 | `ALREADY_CANCELLED` | A new key after a successful cancel, a `rejected` booking, or an in-flight cancellation. |
| 422 | `CANCELLATION_NOT_ALLOWED` | Admin flag `cancel_reject` is true. |

Counter: `cancel_requests`.

```bash
curl -sS -X DELETE -H "$AUTH" \
  -H "Idempotency-Key: cancel-1" \
  "$BASE/api/booking/S2-BK-REPLACE_ME?reason=client_requested&callback_url=http%3A%2F%2Flocalhost%3A9999%2Fhook"
```

### `POST /admin/simulate`

Patch failure-injection flags. Any subset of the fields below. Unknown fields are `400 INVALID_REQUEST`. No bearer token.

| Field | Meaning |
|---|---|
| `mode` | `up`, `down` (`503 SUPPLIER_DOWN` on non-admin routes), or `slow` (`usleep` of `latency_ms` before the handler). |
| `latency_ms` | Integer ≥ 0. Used when `mode` is `slow`. |
| `error_rate` | Number from 0 to 1. Chance of `500 INTERNAL_ERROR` before the handler. `1` always fails. |
| `cancel_reject` | Boolean. `true` makes cancel return `422 CANCELLATION_NOT_ALLOWED`. |
| `regenerate_dump` | Boolean. Before each dump, re-derive ~5% of room prices with a new `generated_at` salt. |
| `webhook_delay_seconds` | Integer ≥ 0. How long the terminal result waits before the webhook is delivered. Default 0 (delivered on the next request to the simulator). |
| `booking_reject` | Boolean. `true` makes the async outcome `rejected` instead of `confirmed` (delivered via webhook). |

`200` `{"ok": true}`. Flags survive `POST /admin/reset`.

### `GET /admin/state`

Current flags, counters, and sizes of in-memory runtime state, plus the catalog `generated_at`. No bearer token. Works while `mode` is `down`.

```json
{
  "mode": "up",
  "latency_ms": 0,
  "error_rate": 0,
  "cancel_reject": false,
  "regenerate_dump": false,
  "webhook_delay_seconds": 0,
  "booking_reject": false,
  "counters": {
    "dump_requests": 1,
    "offers_requests": 0,
    "booking_requests": 1,
    "cancel_requests": 1
  },
  "active_idempotency_keys": 2,
  "active_bookings": 0,
  "pending_bookings": 1,
  "pending_webhooks": 1,
  "generated_at": "2026-11-07T03:00:00Z"
}
```

`active_bookings` counts `confirmed` bookings. `active_idempotency_keys` counts keys younger than 24 hours. `offers_requests` is always `0`.

### `POST /admin/reset`

Clear runtime state: bookings, calendar locks, idempotency keys, rate-limit buckets, and the four counters. Admin flags and the Postgres catalog stay. No bearer token. `200` `{"ok": true}`.

## Tests

Unit tests do not need Postgres. End-to-end tests boot the same kernel in-process against `DATABASE_URL` and move `FrozenClock` instead of sleeping, except `test_mode_slow_deadline_504`, which really waits 500 ms. They truncate `supplier2_hotels`.

```bash
cd supplier2-sim
composer install
composer test-unit

export DATABASE_URL=postgresql://suppliers:suppliers@127.0.0.1:5432/supplier2
export SUPPLIER2_REDIS_URL=tcp://127.0.0.1:6379
composer test
```

Without `DATABASE_URL`, or if Postgres cannot be reached, the end-to-end suite skips.
