# AGENTS.md — Project context & handoff

> Read this first. It is a self-contained brief so any fresh agent session can regain full context without re-deriving it from the conversation history.

---

## 1. What this project is

A **hotel booking aggregator** — an educational pet project demonstrating distributed-systems patterns. It sources hotel/room inventory from **multiple heterogeneous suppliers**, unifies it into a **canonical model**, exposes a search API, and orchestrates bookings across supplier boundaries.

**Top-level goal (the "general task"):** build the aggregator side (search API + booking SAGA) that absorbs three very different supplier contracts and makes them look like *one* supplier to the product.

## 2. Current state (what exists vs what doesn't)

| Piece | Status |
|---|---|
| `supplier1-sim`, `supplier2-sim`, `supplier3-sim` | **DONE**, fully implemented + tested |
| `supplier4-sim` (tiered-scale jsonl, ingestion-only) | **DONE** (Phase B) — booking endpoints are a documented follow-up |
| `app/` — aggregator + gateway (in-process) + ingestion, **Symfony 7.4 modular monolith** | **Phase 1 (skeleton) + Phase 2 (ingestion + canonical) + Phase B (S4 + tiered blobs) + pull/relay hardening DONE** — three runtimes (web / worker / relay), `/health`, DDD+Hexagonal+Clean |
| `docs/` (requirements, build plan, suppliers contract, design framework) | **DONE**, kept in sync |
| `compose.yaml`, `postgres/init`, `postman/` | **DONE** |

The **next milestone** (per `docs/build-plan.md`) is **Phase 3 — Search + cache + SQL** (`GET /hotels`,
`GET /hotels/{id}/rooms` from canonical data; tag-aware Redis cache; covering indexes).

## 3. Directory map

```
.
├── compose.yaml                     # Postgres(s) + Redis(es) + RabbitMQ + MinIO + 4 sims + aggregator + aggregator-worker + supplier-ingestion
├── app/                             # Symfony 7.4 modular monolith: aggregator (web) + aggregator-worker (consume) + supplier-ingestion (relay); gateway folded in as in-process ports
├── supplier1-sim/                   # large supplier: jsonl dump + real-time offers + sync booking
├── supplier2-sim/                   # small supplier: XML dump + async booking via webhook
├── supplier3-sim/                   # medium supplier: scroll API + async booking via polling
├── supplier4-sim/                   # tiered-scale supplier: jsonl with ~10% 5-10 MiB records (Phase B; ingestion-only)
├── postgres/init/                   # creates supplier1/supplier2/supplier3/supplier4 databases
├── postman/suppliers.postman_collection.json
└── docs/                            # permanent docs live here; plans & reviews live in tmp/
    ├── suppliers.md                 # THE supplier contracts (source of truth)
    ├── aggregator-requirements.md   # FR/NFR + canonical data model (golden record)
    ├── build-plan.md                # Phase 0–7 roadmap + transport decision
    ├── design-framework.md          # the thinking method (how we approach design)
    ├── decision-log.md              # timestamped decisions + triggers to reopen them (consult before revisiting)
    ├── healthchecks.md              # the two health layers: container healthchecks + role-filtered /health probes
    ├── runtime-supervision-explainer.md # how the three app containers are started/supervised in prod
    ├── shell-scripts-explained.md   # noob-friendly walkthrough of every app/docker script
    ├── runtime-and-infrastructure-guide.md  # everything outside src/: Docker/FrankenPHP/Caddy/Runtime/env/healthchecks (interview-prep)
    └── tmp/                         # TEMPORARY: plans + reviews of done/pending work (moved here 2026-12-10)
        ├── phase1-skeleton-plan.md      # Phase 1 plan (IMPLEMENTED)
        ├── phase2-ingestion-plan.md     # Phase 2 plan (implemented & verified)
        ├── phase2-review.md             # exhaustive walkthrough (self-review/interview)
        ├── phase2-review-findings.md    # plan v1 gaps vs service-design notes (APPLIED)
        ├── phaseB-implementation.md     # Phase B narrative + troubleshooting record
        ├── raw-payload-policy-and-tiering-plan.md # Phase A/B plan (IMPLEMENTED)
        ├── pull-optimization-plan.md    # batching the write path (IMPLEMENTED)
        ├── outbox-relay-publish-ordering.md # relay design, Option B + lease (IMPLEMENTED)
        ├── relay-critical-review.md     # outbox relay critical review (2026-11-27)
        ├── supplier-adapters-review.md  # pull adapters critical review
        ├── ingestion-deep-review.md     # whole-pipeline review (2026-12-08)
        ├── rabbitmq-and-db-split-plan.md # PENDING: DB split still open (broker axis done)
        └── load-test-readiness-plan.md  # PENDING: R1-R4 + harness still open
```

This whole folder is **one private monorepo** (`white-paprika/hotel-aggregator` on GitHub). `app/` was originally its own repo; its history was imported intact via `git subtree add --prefix app` (the older commits show up in `git log` under `app/`), so changes vs. the pristine Symfony skeleton remain reviewable as a diff.

## 4. The four suppliers (contract summary — details in `docs/suppliers.md`)

All four are **PHP 8.5 + FrankenPHP** HTTP simulators, each with an **admin panel** (`/admin/simulate`, `/admin/state`, `/admin/reset`) for failure injection, and structured JSON logs to stderr (`supplier_id`, `endpoint`, `outcome`). All require `Authorization: Bearer <token>` on business routes; admin routes are unauthenticated.

| | Supplier 1 | Supplier 2 | Supplier 3 | Supplier 4 |
|---|---|---|---|---|
| Scale | millions | tens of thousands | tens of thousands | ~10% of records are 5–10 MiB |
| Catalog delivery | incremental `jsonl` dump (`since`/`limit`, `X-Next-Since`) + point lookup `GET /api/hotels/{id}` | full `xml` dump (no pagination) | **scroll API** `GET /api/hotels?cursor&limit` (no dump) | incremental `jsonl` dump (`since`/`limit`, `X-Next-Since`) — **chunked-streamed**, byte-bounded pages (~64 MiB media) |
| Transport quirk | **buffered** + `Content-Length` (by design) | streamed XML | plain JSON | **chunked streaming**, no `Content-Length` + `truncate_dump_after_lines` failure injection |
| Prices | **not in dump** — real-time `POST /api/offers` (TTL 30 min, `offer_id`) | **in dump** (room types + `price_per_night`) | **in scroll** (room types + `price_per_night`) | **not in dump** (offers are a follow-up) |
| Rooms | specific rooms (`supplier_room_id`) | **types only** (no room ids, `rooms_count`) | **types only** | specific rooms |
| Booking | `POST /api/bookings` by `offer_id` + named guests — **synchronous `201`** | `POST /api/booking` by `hotel_id+room_type+nights` + `callback_url` — **`202` + webhook** | `POST /api/booking` by `hotel_id+room_type+nights` — **`202` + status polling** | **none yet — follow-up** |
| Cancellation | `POST /api/bookings/{ref}/cancel` (body `{reason}`) — sync `200` | `DELETE /api/booking/{ref}?reason&callback_url` — **`202` + webhook** | `POST /api/cancellations` (body `{booking_ref, reason}`) — **`202` + poll** | **none yet — follow-up** |
| Availability | offer-time filter + booking-time `409` | booking-time only, count-based `409` | booking-time only, count-based `409` | — |
| Cancellation reasons | `price_changed, client_requested, expired, saga_compensation` | `price_changed, client_requested, saga_compensation` (no `expired`) | same as S2 (no `expired`) | — |
| Idempotency | `Idempotency-Key`, 24h TTL, `201/202` replay → `200` | same | same | — |
| Port (Compose) | 8081 | 8082 | 8083 | 8085 |

**Key asymmetries the aggregator must absorb:**
1. S1 books a **frozen-price `offer_id`** synchronously; S2 re-derives price at booking (drift possible) and delivers the result via **webhook**; S3 re-derives price and delivers via **polling**.
2. S2/S3 have **no pre-booking availability signal** — availability is only `201/202` vs `409 ROOM_UNAVAILABLE` at booking.
3. Cancellation is also async for S2/S3, with **three different HTTP shapes** (method + param location + resource).
4. Room types use three vocabularies (`Standard Double` / `Standard Twin` / `Classic Room`) that must be matched via a persisted link table.
5. S1 serves **buffered** jsonl with `Content-Length`; S4 serves the *same protocol* **chunked-streamed** with 5–10 MiB records and can cut the stream mid-record — the ingestion buffers where bounded and known, streams otherwise, and treats truncation as a loud failure. S4's snapshots get **tiered**: inline ≤ 256 KiB, zstd blob in minio above.

## 5. Storage & runtime (all 4 sims — refactored + S4 added)

Sims are treated as **third parties** with isolated infra. Runtime state was moved **out of PHP process memory** (to avoid leaks under load testing) into:

- **PostgreSQL** (durable): hotel catalog, `bookings`, `reservations` (availability), and S2's `webhooks` outbox.
- **Redis** (TTL-bounded): idempotency keys, rate-limit buckets, S1 offers. Keys namespaced `s1:`/`s2:`/`s3:`/`s4:`.
- **PHP memory**: only admin flags + counters (small, fixed).

Compose has **two Postgres** (`supplier-db` for sims, `app-db` for our services) and **two Redis** (`supplier-redis` shared by sims, `redis` for our services). Each sim uses `DATABASE_URL` + `SUPPLIER{n}_REDIS_URL`.

Redis client = **`predis/predis`** (pure PHP, no extension). `num 1` workers kept for simplicity but state is external so scaling is possible now.

## 6. The task (v1 plan — see `docs/build-plan.md` + `docs/aggregator-requirements.md`)

Build the app services in **one Symfony 7.4 codebase** (`app/`) with **three runtimes** (modular monolith, DDD + Hexagonal + Clean Architecture):

1. **aggregator** (FrankenPHP web runtime) — canonical model (golden record + provenance bridge), search API, booking SAGA, outbox/inbox, idempotency, caching. The **gateway is folded in** as in-process ports (`SupplierClient`, `CancellationClient`) + per-supplier adapters.
2. **supplier-ingestion** (relay runtime) — resident `ingestion:relay` moves outbox rows to RabbitMQ (claim → publish → mark with lease + renewal; no network call inside a DB transaction). The **one-shot** `ingestion:pull {s1|s2|s3|s4}` pulls the 4 catalogs (jsonl/xml/scroll), gates each record against the supplier contract, quarantines rejects, and writes raw snapshots + normalized events in one transaction (the outbox table).
3. **aggregator-worker** (`messenger:consume ingestion`) — consumes `NormalizedHotelEvent` from AMQP → canonical write (golden record + provenance bridge) with `message_id` inbox dedupe and LWW.

**Canonical data model (agreed):** golden record + provenance bridge —
- `canonical_hotels` (`BIGSERIAL id`, city, name, coords, star_rating, …) + `supplier_hotel_links` (FK, `match_method`, `confidence_score`, `is_locked`, `raw_payload JSONB` — **nullable when tiered**, `raw_payload_ref JSONB` — exactly one of the two is non-null, DB CHECK).
- `canonical_room_types` + `supplier_room_type_links` (same pattern).
- **No `supplier_rooms` table** — supplier rooms/types live in `raw_payload`.
- **Tiered storage (Phase B):** snapshots > 256 KiB become zstd blobs in minio (`supplier-blobs`, content-addressed `{sha256}.zst`), written **write-ahead** (before the page transaction — a crash leaves an orphan, never a dangling ref); the hot path never touches blobs; `ingestion:blob-gc` sweeps orphans, `ingestion:raw-snapshot` reads them back.
- **Contract gate + quarantine (Phase A):** every record is validated at the normalization point against the per-supplier contract (S1–S3: 256 KiB max record; S4: 16 MiB + field caps). Violations are **rejected, never truncated**: identified records land in `raw_quarantine` with a machine-readable `RejectionReason`; transport/page-level corruption (no record identity) fails the pull loudly.
- `HotelMatcher` / `RoomTypeMatcher` ports isolate v1 deterministic matching from v2 fuzzy matching.

**Booking SAGA:** `RESERVE_LOCAL → CALL_SUPPLIER → CONFIRM / COMPENSATING`. Because S2/S3 are async, the client contract is **uniform `202` + `GET /bookings/{id}` status**, and `CALL_SUPPLIER` completes synchronously (S1), via webhook receiver `AWAIT_WEBHOOK` (S2, with `message_id` inbox dedupe), or via polling batch `AWAIT_POLL` (S3). Cancellation is async too and compensation must await its terminal event.

## 7. Key design decisions & open threads (landmarks)

- **Architecture = Symfony 7.4 + DDD + Hexagonal + Clean** for `app/` (NOT the sims' hand-rolled router/middleware). Each feature module (`CatalogFeature`, `IngestionFeature`; `BookingFeature` lands with Phase 5) has `API` (ports) / `Application` / `Domain` (zero framework deps) / `Infrastructure`; the API port is folded inside each feature (blog "Additional Info" variant).
- **Gateway = in-process ports** (DECIDED): `SupplierClient` + `CancellationClient` ports + per-supplier adapters live inside the aggregator (no separate service). Kept behind ports so it can be extracted later.
- **The "bookable unit" is a canonical offer** (aggregator-minted `offer_id`), not a room or room type. S1 wraps the native `offer_id`; S2/S3 offers are synthetic (`hotel_id + room_type + nights`).
- **Matching is deterministic in v1, fuzzy-ready** (`confidence`, `is_locked`, offline matchers) — no fuzzy on the hot path.
- **"from" price** = min per-night across suppliers; S1's contribution is a cached/representative price (no live call per hotel in city list).
- **Transport (ingestion → aggregator) = Postgres outbox + RabbitMQ relay** (REOPENED 2026-11-22 — supersedes the earlier "Postgres queue, no RabbitMQ" decision; entries in `docs/decision-log.md` 2026-11-22 → 2026-12-08): the pull writes raw snapshots + normalized events to an outbox table **in one transaction**; the resident `ingestion:relay` publishes them to AMQP (claim → publish → mark, lease + renewal, fail-fast on send errors); `aggregator-worker` consumes. Publishing is at-least-once — the `message_id` inbox absorbs duplicates. The per-service **DB split is still not done** (see `docs/tmp/rabbitmq-and-db-split-plan.md`).
- **Tests:** the unit suite runs with no infra; the functional suite needs real Postgres + Redis (+ minio for blob paths) and runs in Docker against `app_test`; on the host `.env.test` falls back to SQLite for local-only runs (Postgres-specific behavior is exercised in Docker).

## 8. How to run & test

Fresh clone (second PC):
```bash
git clone git@github.com:white-paprika/hotel-aggregator.git
cd hotel-aggregator
docker compose up -d --build
# optional local php -S dev of one sim (needs Postgres+Redis on the host):
#   cp supplierN-sim/.env.example supplierN-sim/.env
```

```bash
# everything (sims + infra)
docker compose up -d

# seed a catalog (each sim)
docker compose exec supplier1-sim php bin/generate-fixtures supplier1 --hotels=100
docker compose exec supplier2-sim php bin/generate-fixtures supplier2 --hotels=100
docker compose exec supplier3-sim php bin/generate-fixtures supplier3 --hotels=5000
docker compose exec supplier4-sim php bin/generate-fixtures supplier4 --hotels=200   # 20 rich (~5-10 MiB each)

# pull each supplier into the canonical store (one-shot; the relay inside supplier-ingestion
# ships the events to RabbitMQ, aggregator-worker consumes them)
docker compose exec supplier-ingestion php bin/console ingestion:pull s1   # s2, s3, s4 likewise
# outbox: the relay runs inside supplier-ingestion; run by hand only for debugging
docker compose exec supplier-ingestion php bin/console ingestion:relay -vv
docker compose exec supplier-ingestion php bin/console ingestion:outbox-purge --dry-run   # retention sweep report
docker compose exec supplier-ingestion php bin/console ingestion:outbox-purge              # delete published rows older than 7 days
# tiered blobs: inspect / garbage-collect
docker compose exec supplier-ingestion php bin/console ingestion:raw-snapshot s4 S4-H-000010        # fetch the blob body
docker compose exec supplier-ingestion php bin/console ingestion:raw-snapshot s4 S4-H-000010 --info # just the pointer
docker compose exec supplier-ingestion php bin/console ingestion:blob-gc --dry-run                   # report orphans
docker compose exec supplier-ingestion php bin/console ingestion:blob-gc                             # sweep them (7-day grace)
```

App (`app/`) — Symfony 7.4, **requires PHP 8.5** (`XMLReader::fromStream()`):
```bash
# health check (aggregator on :8084)
curl localhost:8084/health    # -> 200 {"status":"ok","checks":{...}}; 503 {"status":"degraded",...} when a probe fails (role-filtered probes)

# tests — run in the 8.5 image (the host may still be on 8.3, where
# XMLReader::fromStream does not exist; the image is the source of truth)
docker run --rm -v "$(pwd)":/app -w /app hotels-aggregator-pet-project-aggregator-worker:latest php vendor/bin/phpstan analyse --no-progress --memory-limit=1G
docker run --rm -v "$(pwd)":/app -w /app hotels-aggregator-pet-project-aggregator-worker:latest php bin/phpunit --testsuite unit

# on a PHP 8.5 host these also work directly:
cd app && composer test        # phpstan + full suite
cd app && composer test-unit   # unit only (no DB/Redis)
```

Functional suite needs real Postgres + Redis + minio (Docker):
```bash
docker run --rm --network hotels-aggregator-pet-project_default -v "$(pwd)":/app -w /app \
  -e APP_ENV=test -e DATABASE_URL="postgresql://app:app@app-db:5432/app_test?serverVersion=16&charset=utf8" \
  -e REDIS_URL=redis://redis:6379 -e LOCK_DSN=redis://redis:6379 \
  hotels-aggregator-pet-project-aggregator-worker:latest php bin/phpunit --testsuite functional
```

Local dev of one sim (needs Postgres + Redis on the host):
```bash
cd supplierN-sim
composer install
php bin/migrate
php bin/generate-fixtures supplierN --hotels=100
php -S 0.0.0.0:808N -t public public/index.php
```

Tests (unit = no infra; E2E = Postgres + Redis in Docker):
```bash
# unit only (no infra needed)
cd supplierN-sim && composer test-unit

# full suite — E2E needs Postgres + Redis; run via Docker (host has no pdo_pgsql)
docker network create st && docker run -d --name st-pg --network st -e POSTGRES_USER=suppliers -e POSTGRES_PASSWORD=suppliers -e POSTGRES_DB=suppliers postgres:16-alpine \
  && docker run -d --name st-rd --network st redis:7-alpine \
  && docker exec st-pg psql -U suppliers -d suppliers -c "CREATE DATABASE supplierN OWNER suppliers;" \
  && docker run --rm --network st -v "$(pwd)":/app -w /app \
       -e DATABASE_URL=postgresql://suppliers:suppliers@st-pg:5432/supplierN \
       -e SUPPLIER{n}_REDIS_URL=tcp://st-rd:6379 \
       php:8.5-cli bash -lc "apt-get update -qq && apt-get install -y -qq libpq-dev && docker-php-ext-install pdo_pgsql && php vendor/bin/phpunit"
```

Test counts at last full run: **S1 = 42, S2 = 54, S3 = 45, S4 = 21** (all green).

## 9. Conventions & gotchas

**App (`app/`):** Symfony 7.4, PHP 8.5, `declare(strict_types=1)`, PSR-4 `App\` → `src/`. DDD layering per feature (`API`/`Application`/`Domain`/`Infrastructure`); Domain must have zero framework deps. Doctrine entities live in `Infrastructure/Persistence/Doctrine/Entity` (not `src/Entity`).
- Messenger: no `doctrine_transaction` middleware — atomicity is owned by the writer/handler through the explicit `UnitOfWork` port; the ingestion transport retries 6× (2 s start, ×2, 60 s cap ≈ 2 min) before the `failed` DLQ.

**Sims (hand-rolled, NOT reused by `app/`):**

- PHP 8.5, `declare(strict_types=1)`, no framework — hand-rolled Router/Request/Response + middleware pipeline.
- Deterministic fixtures via `crc32` (ids, names, stars, capacity, `rooms_count`, prices, `updated_at`, coordinates). Booking refs are random (`S1-BK-`/`S2-BK-`/`S3-BK-` + hex).
- Money = decimal strings (`"8500.00"`), currency `RUB`; instants = ISO-8601 UTC; dates `YYYY-MM-DD`.
- Middleware order (all sims): `Error → Auth → ErrorSim → Deadline → RateLimit → handler`. Admin bypasses auth/error-sim/deadline/rate-limit.
- `X-Deadline-Ms` (optional) → `504 DEADLINE_EXCEEDED`; `mode:down` → `503`; `error_rate` → `500`.
- Idempotency `201/202` replay → `200` (24h TTL).
- S2's webhook delivery is **lazy** (flushed at the start of any subsequent request); S3's status flips after `confirm_after_seconds` (default 5).
- All sims share `supplier-db` + `supplier-redis`; never touch the sims' Postgres/Redis from our app services (HTTP only).

## 10. Docs index (read for depth)

- `docs/suppliers.md` — authoritative supplier contracts (endpoints, errors, rate limits, differences, aggregation challenges).
- `docs/aggregator-requirements.md` — FR-1..FR-7, NFR-1..NFR-7, canonical data model, traceability.
- `docs/build-plan.md` — Phase 0–7, transport note (superseded: Postgres outbox + RabbitMQ relay).
- `docs/design-framework.md` — the 8-step design method (requirements → source-of-truth → invariants → normalization point → service boundaries → sync/concurrent/cache/degradation → schema-from-queries → stress questions).
- `docs/tmp/phase1-skeleton-plan.md` — Phase 1 implementation plan (Symfony 7.4 / DDD / Hexagonal / Clean, two runtimes).
- `docs/tmp/phase2-ingestion-plan.md` — Phase 2 implementation plan (pull adapters → `NormalizedHotelEvent` → canonical golden-record + provenance bridge).
- `docs/tmp/phase2-review.md` — exhaustive walkthrough: every file/call in Stage A+B, the message types, the Doctrine transport lifecycle, and the full failure taxonomy (retries, `ingestion_failures`, `poisoned_messages`, `failed`).
- `docs/tmp/phase2-review-findings.md` — decision-log: each finding of the critical review (now APPLIED into the phase2 plan) + honest `app/` critique + what was validated; use it to explain decisions to interviewers.
- `docs/decision-log.md` — timestamped decisions with rationale + the triggers that would reopen each one (e.g. "keep Doctrine queue until separate DBs / throughput / broker features").
- **Plans & reviews of done/pending phases live in `docs/tmp/`** — see `docs/tmp/README.md` for the folder rules; listed below for discoverability.
- `docs/tmp/rabbitmq-and-db-split-plan.md` — proposal: broker + separate databases; the broker axis is now implemented via the outbox relay, the DB split is still open.
- `docs/tmp/supplier-adapters-review.md` — critical review of the four pull adapters (findings severity-tagged).
- `docs/tmp/raw-payload-policy-and-tiering-plan.md` — Phase A (contract gate + quarantine) + Phase B (tiered storage) plan; IMPLEMENTED.
- `docs/tmp/outbox-relay-publish-ordering.md` — relay design: publish-in-transaction, Option B + lease renewal (IMPLEMENTED).
- `docs/tmp/relay-critical-review.md` — critical review of the outbox relay (2026-11-27) + second-pass findings.
- `docs/tmp/pull-optimization-plan.md` — batching the ingestion write path, page-level transactions (IMPLEMENTED).
- `docs/tmp/ingestion-deep-review.md` — whole-pipeline review: pull + relay + handle (2026-12-08).
- `docs/healthchecks.md` — the two health layers: container healthchecks + role-filtered `/health` probes.
- `docs/runtime-supervision-explainer.md` — how the three app containers are started/supervised in prod, restarts, memory.
- `docs/shell-scripts-explained.md` — noob-friendly line-by-line walkthrough of every `app/docker` script.
- `docs/runtime-and-infrastructure-guide.md` — everything outside `src/`: Docker/Compose/FrankenPHP/Caddy/Symfony Runtime/env & config/healthchecks/three runtimes + interview Q&A bank.
