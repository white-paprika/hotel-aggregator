# Supplier 4 simulator

Stateful HTTP simulator of **Supplier 4**: a jsonl catalog supplier whose
records are *legitimately huge* — every 10th hotel carries a deterministic
5–10 MiB `media` payload. S4 exists to exercise the aggregator's **tiered
storage**: normal snapshots stay inline in Postgres, huge ones become blobs
in minio with a ref row.

This sim is **ingestion-only** for Phase B: the jsonl dump, the failure
injection admin, and nothing else. Booking/offers endpoints are a documented
follow-up (see `docs/tmp/raw-payload-policy-and-tiering-plan.md`).

## Endpoints

| Route | Auth | Description |
|---|---|---|
| `GET /dump/hotels.jsonl?since=&limit=` | Bearer | **Chunked-streamed** jsonl page (no `Content-Length`), bounded by `limit` rows AND ~64 MiB of media. `X-Next-Since` when the page is full. |
| `POST /admin/simulate` | none | Failure injection: `mode`, `latency_ms`, `error_rate`, `truncate_dump_after_lines`, `mutate_dump` |
| `GET /admin/state` | none | Flags, counters, `hotel_count` |
| `POST /admin/reset` | none | Reset counters and rate-limit buckets |

**Deliberate divergences the aggregator must absorb** (see the decision log):
- S4 **streams** chunked jsonl; S1 serves **buffered** jsonl with
  `Content-Length`. Two transport modes, one protocol.
- `truncate_dump_after_lines=N` cuts the stream **mid-record** after N lines
  — a truncated response must make the aggregator fail loudly, never accept
  a partial page.
- The dump is rate-limited to **1 request/second** (token bucket in Redis).

## Run

```bash
cp .env.example .env
composer install
php bin/migrate
php bin/generate-fixtures supplier4 --hotels=200   # 20 rich hotels, ~150 MiB media
php -S 0.0.0.0:8085 -t public public/index.php
```

## Tests

```bash
composer test-unit          # no infra
# E2E needs Postgres + Redis (DATABASE_URL, SUPPLIER4_REDIS_URL)
composer test
```
