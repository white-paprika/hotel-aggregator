# supplier1-sim

Stateful HTTP simulator of Supplier 1.

It stands in for a large supplier: a hotel catalog that can grow to millions of rows, a JSONL dump **without prices**, a real-time offers API, booking by `offer_id`, cancellation with a penalty, and an admin panel that injects failures. The Gateway, SAGA, and payment flow are out of scope. This is a deterministic test double, not a production supplier.

Two invariants shape the whole contract:

1. **No prices in the dump.** The catalog describes hotels and rooms only. Price and availability exist only on `POST /api/offers`.
2. **An `offer_id` expires in 30 minutes.** Booking after `expires_at` returns `410 OFFER_EXPIRED`. The caller refetches offers and tries again.

## Storage

| Data | Where | Survives restart |
|---|---|---|
| Hotel catalog | PostgreSQL `supplier1_hotels` (rooms as JSONB, no prices) | Yes |
| Bookings, room/date reservations | PostgreSQL `supplier1_bookings`, `supplier1_reservations` | Yes |
| Offers, idempotency keys, rate-limit buckets | Redis (TTL-bounded; keys `s1:*`) | Yes (TTL) |
| Admin flags, counters | PHP memory (process-local) | No |

Runtime state is external (Postgres + Redis), so it no longer leaks or grows in the FrankenPHP process. Admin flags/counters are the only in-memory state — they are small, fixed, process-local test controls. `num 1` is kept for simplicity, but nothing prevents running multiple workers now that the shared state is external.

The PHP built-in server re-runs the script on every request; admin flags/counters reset between requests under `php -S`. Bookings/offers/idempotency/rate-limits survive because they live in Postgres/Redis.

## Run

From the repository root, with the Compose file next to this directory:

```bash
docker compose up supplier1-sim
```

The simulator listens on port **8080** inside the container and is published on **8081**. Postgres is published on **5432**. The entrypoint applies `db/schema.sql` and does not seed hotels.

Locally, against a Postgres you already have:

```bash
cd supplier1-sim
composer install
export SUPPLIER1_TOKEN=supplier1-dev-token
export SUPPLIER1_PORT=8081
export DATABASE_URL=postgresql://suppliers:suppliers@127.0.0.1:5432/supplier1
export SUPPLIER1_REDIS_URL=tcp://127.0.0.1:6379
php bin/migrate
php bin/generate-fixtures supplier1 --hotels=1000
php -S 0.0.0.0:8081 -t public public/index.php
```

`php -S` needs the `pdo_pgsql` extension. The image used by Compose installs it.

## Config

| Variable | Role |
|---|---|
| `SUPPLIER1_TOKEN` | Bearer token for every non-admin route. Default `supplier1-dev-token` when unset. |
| `SUPPLIER1_PORT` | Listen port. `8081` for a local PHP server, `8080` inside Compose. The app does not bind the port itself; the server does. |
| `DATABASE_URL` | `postgresql://user:pass@host:5432/dbname` or a `pgsql:` DSN. Required. |
| `SUPPLIER1_REDIS_URL` | Redis DSN for offers/idempotency/rate-limits, e.g. `tcp://127.0.0.1:6379`. Defaults to `tcp://127.0.0.1:6379`. |

## Seed

```bash
php bin/migrate
php bin/generate-fixtures supplier1 --hotels=2000000 --rooms-per-hotel=3
```

`--rooms-per-hotel` defaults to 3. Re-running **truncates** `supplier1_hotels` and inserts again. Rows are streamed in batches of 2000 (`INSERT ... ON CONFLICT DO NOTHING`) so a multi-million seed does not build the whole catalog in memory. PDO has no COPY protocol; the batch insert is the supported path.

Ids, names, stars, capacities, and `updated_at` are pure functions of the index (`crc32`). Nothing random is stored. **Price is not stored.** At offer time it is `crc32(room_id) % 15000 + 5000` rubles per night. The hotel's `coordinates`, `description`, `check_in_time`/`check_out_time`, `photos`, and each room's `amenities` are also deterministic (derived from the id/city), present in the dump but not stored as columns.

`updated_at` is `2026-01-01T00:00:00Z` plus `crc32(hotel_id) % 86400` seconds, so many hotels share a timestamp. The dump cursor is `updated_at > since` as specified. A full page that ends in the middle of a shared timestamp will not return the rest of that timestamp on the next page.

## Endpoints

Base URL on the host is `http://127.0.0.1:8081` (Compose publishes container port 8080 there).

```bash
BASE=http://127.0.0.1:8081
AUTH="Authorization: Bearer supplier1-dev-token"
```

Every non-admin route requires `Authorization: Bearer <SUPPLIER1_TOKEN>`. A missing or wrong token is `401 UNAUTHORIZED`. Admin routes ignore that header.

Middleware order: auth, failure simulation, deadline, rate limit, handler. Admin routes skip auth, failure simulation, the deadline, and the rate limit. `X-Deadline-Ms` is optional on non-admin routes. The timer starts when the request is accepted, so a `slow` delay counts. Elapsed time past the deadline is `504 DEADLINE_EXCEEDED`.

Every error body is JSON:

```json
{"code": "HOTEL_NOT_FOUND", "message": "Hotel not found"}
```

Money amounts are decimal strings (`"48000.00"`). Instants are ISO-8601 UTC. Each response includes `X-Request-Id`. Stderr gets one JSON log line per request: `request_id`, `endpoint`, `supplier_id` (`supplier1`), `outcome` (`ok` or the error code).

These failures come from middleware, before the handler, and do not increment counters:

| Status | Code | When |
|---|---|---|
| 401 | `UNAUTHORIZED` | Bearer token mismatch. Admin routes are exempt. |
| 429 | `RATE_LIMITED` | Token bucket for that token and endpoint is empty. `Retry-After` is in seconds. |
| 500 | `INTERNAL_ERROR` | `error_rate` roll failed, or an unexpected exception. |
| 503 | `SUPPLIER_DOWN` | `mode` is `down`. |
| 504 | `DEADLINE_EXCEEDED` | Elapsed time is greater than `X-Deadline-Ms`. |

Rate limits are a token bucket per bearer token and endpoint. The clock ticks in whole seconds: the bucket allows its limit immediately and refills on the next second.

| Endpoint | Limit |
|---|---|
| `GET /dump/hotels.jsonl` | 1 rps |
| `POST /api/offers` | 20 rps |
| `POST /api/bookings` | 5 rps |
| `POST /api/bookings/{ref}/cancel` | 3 rps |

`GET /api/hotels/{id}` and `/admin/*` are not rate limited. Counters (`dump_requests`, `offers_requests`, `booking_requests`, `cancel_requests`) increment when that handler starts, including business errors and idempotent replays. End-to-end tests read `GET /admin/state` to see those counts.

### `GET /dump/hotels.jsonl`

Incremental catalog pull. One hotel per line, `Content-Type: application/x-ndjson`. Prices are absent. When `mutate_dump` is on, a random ~5% of rows get `updated_at` set to the simulator clock before the query.

| Query | Meaning |
|---|---|
| `since` | Optional ISO-8601 timestamp. Rows with `updated_at` strictly after this value. |
| `limit` | Page size. Default 1000. Minimum 1, maximum 10000. |

Order is `updated_at`, then `supplier_hotel_id`. A full page sets `X-Next-Since` to the last row's `updated_at`. A short page omits that header: the cursor is exhausted. Pass `X-Next-Since` back as `since`. Rows that share the cutoff timestamp and did not fit in the page are skipped.

Each line:

```json
{"supplier_hotel_id":"S1-H-000001","name":"Hotel 1 Moscow","city":"Moscow","address":"12 Moscow Street","coordinates":{"lat":"55.7558","lng":"37.6173"},"description":"A comfortable hotel located in Moscow.","check_in_time":"14:00","check_out_time":"12:00","stars":4,"amenities":["wifi","pool"],"photos":["https://cdn.supplier1.test/hotels/S1-H-000001/exterior-1.jpg"],"rooms":[{"supplier_room_id":"S1-R-000010","room_type_name":"Standard Double","capacity":2,"photos":["https://cdn.supplier1.test/hotels/S1-H-000001/S1-R-000010.jpg"],"amenities":["wifi","ac"],"description":"Room S1-R-000010 at S1-H-000001"}],"updated_at":"2026-01-01T00:10:03Z"}
```

`400 INVALID_REQUEST` when `since` is not ISO-8601 or `limit` is outside 1..10000. Counter: `dump_requests`.

```bash
curl -sS -D - -H "$AUTH" "$BASE/dump/hotels.jsonl?limit=10"

curl -sS -D - -H "$AUTH" \
  "$BASE/dump/hotels.jsonl?limit=10&since=2026-01-01T00:10:03Z"
```

### `GET /api/hotels/{supplier_hotel_id}`

One hotel in the same shape as a dump line.

`404 HOTEL_NOT_FOUND` when the id is missing. No counter.

```bash
curl -sS -H "$AUTH" "$BASE/api/hotels/S1-H-000001"
```

### `POST /api/offers`

Real-time price and availability for one hotel. The body is JSON:

| Field | Meaning |
|---|---|
| `hotel_id` | Supplier hotel id, such as `S1-H-000001`. |
| `check_in`, `check_out` | `YYYY-MM-DD`. Checkout is after check-in. Nights are `[check_in, check_out)`. |
| `guests` | Integer ≥ 1. Rooms with a smaller capacity are left out. |

A room is also left out when any night in the stay is locked by a confirmed booking. Each remaining room becomes an offer stored for 30 minutes:

- `offer_id` is `S1-OFFER-` plus random hex. Unstable on purpose.
- `price_per_night` is `crc32(room_id) % 15000 + 5000` rubles. `price_total` is that times the number of nights. `currency` is `RUB`.
- `expires_at` is now + 1800 seconds.
- `cancellation_policy` is `{ "type": "free_until", "free_until": "<check_in minus 1 day at 00:00:00Z>", "penalty_percent": 0 }`.

`200` with `{"offers":[...]}`. An unknown hotel is `404 HOTEL_NOT_FOUND`. A hotel with no qualifying room is `200` and `{"offers":[]}`, which is a success. `400 INVALID_REQUEST` covers a missing field, a bad date, `check_out` that is not after `check_in`, or a non-integer `guests`. Counter: `offers_requests`.

```bash
curl -sS -H "$AUTH" -H "Content-Type: application/json" \
  -d '{"hotel_id":"S1-H-000001","check_in":"2026-12-01","check_out":"2026-12-05","guests":1}' \
  "$BASE/api/offers"
```

### `POST /api/bookings`

Confirm an offer. Header `Idempotency-Key` is required. The key is remembered for 24 hours. The same key returns the stored body. A stored `201` is replayed as `200`, with the original `booking_ref`.

```json
{
  "offer_id": "S1-OFFER-REPLACE_ME",
  "guests": [
    {"first_name": "Ada", "last_name": "Lovelace", "passport": "P123456"}
  ]
}
```

`guests` is a non-empty list. Each person needs non-empty `first_name`, `last_name`, and `passport`.

| Status | Code | When |
|---|---|---|
| 201 | | Created. Body below. |
| 200 | | Idempotent replay of a create. |
| 400 | `IDEMPOTENCY_KEY_REQUIRED` | Header missing or blank. |
| 400 | `INVALID_REQUEST` | Bad `offer_id` or `guests`. |
| 404 | `OFFER_NOT_FOUND` | Unknown `offer_id`. |
| 409 | `OFFER_ALREADY_BOOKED` | A night in the stay is already locked. |
| 410 | `OFFER_EXPIRED` | `expires_at` is before now. Call `/api/offers` again. |
| 422 | `CAPACITY_EXCEEDED` | More guests than the offer capacity. |

Success body:

```json
{
  "booking_ref": "S1-BK-39623b52d81a",
  "status": "confirmed",
  "offer_id": "S1-OFFER-REPLACE_ME",
  "total_price": "46080.00",
  "currency": "RUB",
  "cancellation_policy": {
    "type": "free_until",
    "free_until": "2026-11-30T00:00:00Z",
    "penalty_percent": 0
  },
  "created_at": "2026-11-10T21:39:06Z"
}
```

The simulator locks every night `[check_in, check_out)` for that room. Counter: `booking_requests`.

```bash
curl -sS -H "$AUTH" -H "Content-Type: application/json" \
  -H "Idempotency-Key: book-1" \
  -d '{"offer_id":"S1-OFFER-REPLACE_ME","guests":[{"first_name":"Ada","last_name":"Lovelace","passport":"P123456"}]}' \
  "$BASE/api/bookings"
```

### `POST /api/bookings/{booking_ref}/cancel`

Cancel a confirmed booking. Header `Idempotency-Key` is required. A repeat of the same key returns the stored `200` body. The key is scoped to cancel, so it can match the key used to book.

Body: `{"reason":"..."}`. `reason` is one of `price_changed`, `client_requested`, `expired`, `saga_compensation`.

Penalty, using the simulator clock:

- `now - created_at` ≤ 5 minutes: `penalty` is `"0.00"`, `status` is `cancelled`. This applies even after `free_until`.
- `now` ≤ `free_until`: same, no penalty.
- Otherwise: `penalty` is 30% of `total_price`, `status` is `cancelled_with_penalty`.

Room/date locks for this booking are released.

| Status | Code | When |
|---|---|---|
| 200 | | Cancelled. |
| 400 | `IDEMPOTENCY_KEY_REQUIRED` | Header missing or blank. |
| 400 | `INVALID_REQUEST` | `reason` is missing or not in the set above. |
| 404 | `BOOKING_NOT_FOUND` | Unknown `booking_ref`. |
| 409 | `ALREADY_CANCELLED` | A new key after a successful cancel. Body includes `booking_ref` and `"status": "cancelled"`. |
| 422 | `CANCELLATION_NOT_ALLOWED` | Admin flag `cancel_reject` is true. The booking stays confirmed. |

```json
{
  "booking_ref": "S1-BK-39623b52d81a",
  "status": "cancelled",
  "cancelled_at": "2026-11-10T21:39:06Z",
  "penalty": "0.00"
}
```

Counter: `cancel_requests`.

```bash
curl -sS -H "$AUTH" -H "Content-Type: application/json" \
  -H "Idempotency-Key: cancel-1" \
  -d '{"reason":"client_requested"}' \
  "$BASE/api/bookings/S1-BK-REPLACE_ME/cancel"
```

### `POST /admin/simulate`

Patch failure-injection flags. Any subset of the fields below. Unknown fields are `400 INVALID_REQUEST`. No bearer token.

| Field | Meaning |
|---|---|
| `mode` | `up`, `down` (`503 SUPPLIER_DOWN` on non-admin routes), or `slow` (`usleep` of `latency_ms` before the handler). |
| `latency_ms` | Integer ≥ 0. Used when `mode` is `slow`. |
| `error_rate` | Number from 0 to 1. Chance of `500 INTERNAL_ERROR` before the handler. `1` always fails. |
| `cancel_reject` | Boolean. `true` makes cancel return `422 CANCELLATION_NOT_ALLOWED`. |
| `mutate_dump` | Boolean. Before each dump, stamp `updated_at` with the simulator clock on a random ~5% of hotels. |

`200` `{"ok": true}`. Flags survive `POST /admin/reset`.

```bash
curl -sS -H "Content-Type: application/json" \
  -d '{"mode":"slow","latency_ms":200,"error_rate":0.05,"cancel_reject":false,"mutate_dump":false}' \
  "$BASE/admin/simulate"
```

### `GET /admin/state`

Current flags, counters, and sizes of in-memory runtime state. No bearer token. Works while `mode` is `down`.

```json
{
  "mode": "up",
  "latency_ms": 0,
  "error_rate": 0,
  "cancel_reject": false,
  "mutate_dump": false,
  "counters": {
    "dump_requests": 1,
    "offers_requests": 1,
    "booking_requests": 2,
    "cancel_requests": 2
  },
  "active_idempotency_keys": 2,
  "active_offers": 3,
  "active_bookings": 0
}
```

`active_offers` counts offers with `expires_at` still in the future. `active_bookings` counts `confirmed` bookings. `active_idempotency_keys` counts keys younger than 24 hours.

```bash
curl -sS "$BASE/admin/state"
```

### `POST /admin/reset`

Clear runtime state: offers, bookings, room/date locks, idempotency keys, rate-limit buckets, and the four counters. Admin flags and the Postgres catalog stay. No bearer token. `200` `{"ok": true}`.

```bash
curl -sS -X POST "$BASE/admin/reset"
```

## Tests

Unit tests do not need Postgres. End-to-end tests boot the same kernel in-process against `DATABASE_URL` and move `FrozenClock` instead of sleeping, except `test_mode_slow_deadline_504`, which really waits 500ms. They truncate `supplier1_hotels`.

```bash
cd supplier1-sim
composer install
composer test-unit

export DATABASE_URL=postgresql://suppliers:suppliers@127.0.0.1:5432/supplier1
export SUPPLIER1_REDIS_URL=tcp://127.0.0.1:6379
composer test
```

Without `DATABASE_URL`, or if Postgres cannot be reached, the end-to-end suite skips.
