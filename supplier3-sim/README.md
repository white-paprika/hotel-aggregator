# supplier3-sim

Stateful HTTP simulator of Supplier 3.

It stands in for a **medium-size, scroll-api, async-booking** supplier: a catalog of tens of thousands of hotels delivered through a **scroll API** (no dump file), room types with prices inside the catalog, **asynchronous booking with status polling** (`202 Accepted` → poll `GET /api/booking/{ref}/status`), cancellation with a penalty, and an admin panel that injects failures. The Gateway adapters, SAGA, and payment flow are out of scope. This is a deterministic test double, not a production supplier.

Three invariants shape the whole contract:

1. **No dump file.** The catalog is walked with a scroll API: `GET /api/hotels?cursor=…&limit=…` returns a page + `next_cursor`.
2. **Booking is asynchronous.** `POST /api/booking` answers `202` with a `pending` booking; the terminal result (`confirmed` / `rejected`) is only observable by **polling** the status endpoint.
3. **The polling result is the source of truth.** The price the client saw in the catalog may differ from the final `total_price` at confirmation (price drift) — the aggregator must re-check.

## Storage

| Data | Where | Survives restart |
|---|---|---|
| Hotel catalog (room types with prices) | PostgreSQL `supplier3_hotels` | Yes |
| Bookings, reservations | PostgreSQL `supplier3_bookings`, `supplier3_reservations` | Yes |
| Idempotency keys, rate-limit buckets | Redis (TTL-bounded; keys `s3:*`) | Yes (TTL) |
| Admin flags, counters | PHP memory (process-local) | No |

Runtime state is external (Postgres + Redis), so it no longer leaks or grows in the FrankenPHP process. Admin flags/counters are the only in-memory state — small, fixed, process-local test controls. `num 1` is kept for simplicity; the shared state is external so multiple workers are possible. Under `php -S`, admin flags/counters reset between requests; bookings/idempotency/rate-limits survive because they live in Postgres/Redis.

## Run

From the repository root:

```bash
docker compose up supplier3-sim
```

The simulator listens on port **8080** inside the container and is published on **8083**.

Locally:

```bash
cd supplier3-sim
composer install
export SUPPLIER3_TOKEN=supplier3-dev-token
export SUPPLIER3_PORT=8083
export DATABASE_URL=postgresql://suppliers:suppliers@127.0.0.1:5432/supplier3
export SUPPLIER3_REDIS_URL=tcp://127.0.0.1:6379
php bin/migrate
php bin/generate-fixtures supplier3 --hotels=10000
php -S 0.0.0.0:8083 -t public public/index.php
```

## Config

| Variable | Role |
|---|---|
| `SUPPLIER3_TOKEN` | Bearer token for every non-admin route. Default `supplier3-dev-token`. |
| `SUPPLIER3_PORT` | Listen port. `8083` locally, `8080` inside Compose. |
| `DATABASE_URL` | `postgresql://user:pass@host:5432/dbname` or a `pgsql:` DSN. Required. |
| `SUPPLIER3_REDIS_URL` | Redis DSN for idempotency/rate-limits, e.g. `tcp://127.0.0.1:6379`. Defaults to `tcp://127.0.0.1:6379`. |

## Seed

```bash
php bin/migrate
php bin/generate-fixtures supplier3 --hotels=10000 --rooms-per-hotel=2
```

`--rooms-per-hotel` defaults to 2 (capped at 4 room types). Re-running truncates `supplier3_hotels`. Deterministic values, keyed by `hotel_id:room_type`:

- Hotel id `S3-H-%05d`; name `"Grand {city}"`; `stars = 1 + crc32(hotel_id) % 5`.
- `capacity = 1 + crc32(key) % 4`; `rooms_count = 1 + crc32(key:count) % 10`; base `price_per_night = crc32(key) % 15000 + 5000`.
- `updated_at = 2026-01-01T00:00:00Z + crc32(hotel_id) % 86400 s`.

Room type vocabulary: `Classic Room`, `Executive Room`, `Junior Suite`, `Presidential Suite`.

## Endpoints

Base URL on the host: `http://127.0.0.1:8083`.

```bash
BASE=http://127.0.0.1:8083
AUTH="Authorization: Bearer supplier3-dev-token"
```

Every non-admin route requires `Authorization: Bearer <SUPPLIER3_TOKEN>`. Admin routes ignore it. Middleware order: auth, failure simulation, deadline, rate limit, handler.

| Endpoint | Rate limit | Counter |
|---|---|---|
| `GET /api/hotels` | 5 rps | `scroll_requests` |
| `POST /api/booking` | 3 rps | `booking_requests` |
| `GET /api/booking/{ref}/status` | 20 rps | `status_requests` |
| `POST /api/cancellations` | 3 rps | `cancel_requests` |

`offers_requests` exists for parity and is always `0` — Supplier 3 has no real-time offers API.

### `GET /api/hotels` (scroll)

Paginated catalog. Query: `cursor` (opaque token from `next_cursor`, optional) and `limit` (default 100, max 1000). Order is `supplier_hotel_id` ascending. A full page returns `next_cursor` (the last hotel's id); the final page returns `next_cursor: null`.

```json
{
  "hotels": [
    {
      "supplier_hotel_id": "S3-H-00001",
      "name": "Grand Moscow",
      "city": "Moscow",
      "address": "12 Moscow Avenue",
      "coordinates": {"lat": "55.7558", "lng": "37.6173"},
      "stars": 4,
      "rooms": [
        {
          "room_type_name": "Classic Room",
          "capacity": 2,
          "rooms_count": 10,
          "price_per_night": "8500.00",
          "currency": "RUB",
          "cancellation_policy": {"type": "free_until", "free_until": null, "penalty_percent": 0}
        }
      ],
      "updated_at": "2026-01-01T00:10:03Z"
    }
  ],
  "next_cursor": "S3-H-00001"
}
```

```bash
curl -sS -H "$AUTH" "$BASE/api/hotels?limit=100"
```

### `POST /api/booking` (async)

Book by `{hotel_id, room_type, nights, guests}`. Header `Idempotency-Key` is required; a replay returns the stored body (`202` replayed as `200`). Synchronous validation: missing fields → `400`; bad `nights` → `400`; unknown hotel → `404 HOTEL_NOT_FOUND`; unknown room type → `404 ROOM_TYPE_NOT_FOUND`; guests > capacity → `422 CAPACITY_EXCEEDED`; the type's `rooms_count` exhausted on a night → `409 ROOM_UNAVAILABLE`.

On acceptance: **`202 Accepted`**, the booking is `pending`, and one unit of the type's `rooms_count` is reserved per night (no specific room is assigned or reported).

```json
{
  "booking_ref": "S3-BK-39623b52d81a",
  "status": "pending",
  "hotel_id": "S3-H-00001",
  "room_type": "Classic Room",
  "check_in": "2026-06-01",
  "check_out": "2026-06-05",
  "nights": 4,
  "total_price": "34000.00",
  "price_per_night": "8500.00",
  "currency": "RUB",
  "cancellation_policy": {"type": "free_until", "free_until": "2026-05-31T00:00:00Z", "penalty_percent": 0},
  "created_at": "2026-06-01T12:00:00Z"
}
```

### `GET /api/booking/{booking_ref}/status` (polling)

The **only** way to learn the terminal result. While pending: `{"booking_ref", "status": "pending"}`. The supplier resolves the booking after `confirm_after_seconds` (admin flag, default 5): before that, polls keep returning `pending`; after it, the result is **`confirmed`** — or **`rejected`** when the admin `booking_reject` flag is set. Terminal responses include the full conditions (room type, nights, prices, cancellation policy). `404 BOOKING_NOT_FOUND` for unknown refs.

```bash
curl -sS -H "$AUTH" "$BASE/api/booking/S3-BK-REPLACE_ME/status"
```

### `POST /api/cancellations` (async)

Cancel a pending or confirmed booking, **asynchronously** — the endpoint answers `202` and the terminal result is revealed by polling `GET /api/booking/{ref}/status`. Header `Idempotency-Key` required (replay `202` → `200`). Body `{"booking_ref":"…","reason":"…"}` (the booking ref is in the body, not the path); `reason` ∈ `price_changed`, `client_requested`, `saga_compensation`.

- `pending` → `cancel_pending`, then `cancelled` with `penalty = "0.00"`.
- `confirmed` → `cancel_pending`, then `cancelled` (within the 5-minute grace) or `cancelled_with_penalty` (30% of `total_price`).

`202` body: `{"booking_ref":"…","status":"cancel_pending"}`. The status endpoint returns `{"booking_ref","status":"cancel_pending"}` until `confirm_after_seconds` passes, then the terminal status with `cancelled_at` and `penalty`. `409 ALREADY_CANCELLED` for terminal/rejected/in-flight; `422 CANCELLATION_NOT_ALLOWED` under `cancel_reject`.

### Admin

- `POST /admin/simulate` — flags: `mode` (`up|down|slow`), `latency_ms`, `error_rate`, `cancel_reject`, `booking_reject`, `confirm_after_seconds`.
- `GET /admin/state` — flags, counters, `active_bookings`, `pending_bookings`, `hotel_count`.
- `POST /admin/reset` — clears runtime state + counters; keeps flags and catalog.

## Tests

```bash
cd supplier3-sim
composer install
composer test-unit

export DATABASE_URL=postgresql://suppliers:suppliers@127.0.0.1:5432/supplier3
export SUPPLIER3_REDIS_URL=tcp://127.0.0.1:6379
composer test
```

Without `DATABASE_URL`, or if Postgres cannot be reached, the end-to-end suite skips.
