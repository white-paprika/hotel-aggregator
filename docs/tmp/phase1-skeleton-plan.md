# Phase 1 — Skeleton: Symfony 7.4 modular monolith (DDD + Hexagonal + Clean)

> Status: **implemented** — Phase 1 shipped and verified; archived plan moved to `docs/tmp/` on 2026-12-10. Written originally for review before implementation.
> Supersedes the "hand-rolled router" skeleton sketched in `../build-plan.md` Phase 1.
> The supplier sims were untouched by this phase.

## 1. Decisions (locked)

| Topic | Decision |
|---|---|
| Stack | Symfony **7.4 LTS**, PHP 8.3, Doctrine ORM, Symfony Messenger (Postgres transport), Predis |
| Codebase | **One Symfony codebase, two runtimes** (modular monolith) |
| Runtimes | `aggregator` = FrankenPHP **worker mode** (web + later saga consumers); `supplier-ingestion` = `messenger:consume` worker |
| Gateway | Folded in as **in-process hexagonal ports** (`SupplierClient`, `CancellationClient`) + per-supplier adapters |
| Persistence | Feature `Infrastructure` implements its Domain repository interface directly via Doctrine (domain↔doctrine mapper). **No DataManager feature.** |
| Conventions | DDD + Hexagonal + Clean Architecture; **not** the sims' hand-rolled router/middleware |
| Scope | **Skeleton only**: boot + `/health` + compose green. No ingestion/canonical/saga logic. |

Reference pattern: `symfony-ddd-clean-architecture-blog` (its `CategoryFeature` / `FrontFeature` layering), modernized to Symfony 7.4, stripped of the DataManager indirection, and using the blog's "Additional Info" variant — the API port lives **inside** each feature (`API/` subfolder) rather than as a separate `*FeatureApi` module.

## 2. Rationale & rejected alternatives

- **Modular monolith (one codebase, two runtimes) vs. three services.** Chosen because aggregator and ingestion share `app-db` and the canonical model, and the build-plan transport note already couples Postgres-as-queue to a shared DB. Two processes (web vs. batch worker) give independent scaling of the hot path from ingestion without a network boundary or duplicated domain.
  - *Rejected:* three separate Symfony apps — duplicates Doctrine/domain/gateway code or forces a shared package.
  - *Rejected:* a standalone gateway service — an extra hop with no benefit at this scale. It stays an in-process port so it can be extracted later without a rewrite.
- **FrankenPHP worker mode vs. nginx+php-fpm.** One container, the kernel stays booted across requests, and Symfony ships `runtime/frankenphp-symfony`.
  - *Rejected:* nginx + php-fpm (matches the blog but adds moving parts we don't need).
- **Drop the DataManager feature vs. the blog's full split.** The blog's `DataManagerFeatureApi → DoctrineDataFeature` chain adds DTO/Factory/Mapper triples for every entity. Here each feature's `Infrastructure` implements its Domain repository interface directly via a domain↔doctrine mapper — still hexagonal (Domain knows nothing of Doctrine), far fewer classes.
  - *Rejected:* replicating the full split.
- **API-inside-feature vs. a separate `*FeatureApi` module.** We are a single monolith, not a bundle/product line, so a top-level API module per feature is pure overhead. The ports live in `Feature/API/` (still the only thing other features may import); the blog itself recommends this when not extracting bundles.
  - *Rejected:* separate `CatalogFeatureApi`, `BookingFeatureApi`, `IngestionFeatureApi` top-level modules.
- **Symfony 7.4 vs. 6.4.** Current LTS, best PHP 8.3 support, modern attributes/messenger.

## 3. Repo layout change

- The Symfony project lives in **`app/`** (neutral top-level dir).
- Delete the now-empty `aggregator/`, `supplier-ingestion/`, `supplier-gateway/`.
- Compose: `aggregator` and `supplier-ingestion` services both `build: ./app` (different command).
- Update `AGENTS.md` (directory map + the "open decision" note about the gateway) and `docs/build-plan.md` Phase 1 wording.

Resulting top-level map:

```
.
├── app/                        # Symfony 7.4 modular monolith (aggregator + gateway + ingestion)
├── supplier1-sim/  supplier2-sim/  supplier3-sim/
├── compose.yaml                # app-db + redis + 3 sims + aggregator + supplier-ingestion
├── postgres/init/  postman/  docs/
└── AGENTS.md
```

## 4. Symfony bootstrap (`app/`)

`composer create-project symfony/skeleton` pinned to `7.4.*`, then require:

**Git baseline first.** Immediately after `create-project` and before any custom change,
`git init` inside `app/` and commit the pristine Symfony defaults:

    cd app && git init && git add -A && git commit -m "chore: pristine symfony 7.4 skeleton"

All custom work (deps, config, `src/` DDD structure, Docker, tests) is landed as a
**single follow-up commit**, so the diff against absolute Symfony defaults stays reviewable.

- runtime: `symfony/framework-bundle`, `symfony/runtime`, `runtime/frankenphp-symfony`
- console / dotenv / yaml / cache / serializer / validator
- persistence: `doctrine/doctrine-bundle`, `doctrine/orm`, `doctrine/doctrine-migrations-bundle`
- messaging: `symfony/messenger`, `symfony/doctrine-messenger`
- outbound / cache: `symfony/http-client`, `predis/predis`
- logging: `symfony/monolog-bundle`
- dev: `phpunit/phpunit`, `symfony/phpunit-bridge`, `symfony/maker-bundle`

## 5. DDD module skeleton

One **real vertical slice** (`CatalogFeature`) proves the layering end-to-end; the
remaining features are ports + stubs to be filled in later phases.

```
app/
  composer.json
  config/
    services.yaml, routes.yaml
    packages/{framework,doctrine,doctrine_migrations,messenger,cache,monolog}.yaml
  migrations/                 # empty (no schema yet)
  public/index.php
  src/
    Kernel.php
    Shared/                   # cross-cutting: JsonProblemNormalizer, Uuid, Money VO, Clock
    CatalogFeature/           # real vertical slice
      API/                    # ports other features depend on
        Service/HotelCatalogInterface.php
        DTO/HotelDto.php, RoomTypeDto.php
      Application/            # ApiService (impl of port), Manager, DTO↔Domain mapper
      Domain/                 # NO framework deps: Hotel entity, ValueObjects (HotelId, City,
                              #   StarRating, GeoPoint), Factory, Interactor (listByCity),
                              #   HotelRepositoryInterface
      Infrastructure/         # DoctrineHotelRepository + HotelDomainMapper + Doctrine entity
    BookingFeature/           # stub: API/ BookingServiceInterface (saga, Phase 5)
    IngestionFeature/         # stub: API/ CatalogSourceInterface (pull adapters, Phase 2)
    Gateway/                  # outbound: ports + per-supplier adapters (stub)
      Port/SupplierClient.php, CancellationClient.php
      Adapter/Supplier1Client.php, ...                    # stub (NotImplemented)
    Presentation/
      Controller/HealthController.php
  tests/
    Unit/CatalogFeature/Domain/...     # Domain has zero framework deps
    Functional/Health/HealthTest.php   # boots kernel, GET /health == 200
```

`HealthController` exercises every layer once: Presentation → `HotelCatalogInterface`
(port) → Application ApiService → Domain Interactor → Infrastructure Doctrine repository
→ `{status: ok, db: ok}`. This deliberately demonstrates the full dependency direction in
the skeleton; it can be thinned later if desired.

## 6. Dependency wiring (container)

`config/services.yaml`: `_defaults autowire + autoconfigure`; per-feature `resource:`
blocks with `Domain` excluded from service registration (Domain is instantiated via
factories, never by the container); explicit interface→impl aliases where autowiring
is ambiguous.

| Port / interface | Bound to | Kind |
|---|---|---|
| `CatalogFeature\API\Service\HotelCatalogInterface` | `CatalogFeature\Application\ApiService\HotelCatalogService` | autowire by interface |
| `CatalogFeature\Domain\Repository\HotelRepositoryInterface` | `CatalogFeature\Infrastructure\Repository\DoctrineHotelRepository` | interface alias |
| `CatalogFeature\Application\*` (Manager, mappers, validators) | concrete classes | autowire |
| `Gateway\Port\SupplierClient` | per-supplier adapter (Phase 4) | tagged iterator / factory |
| `Gateway\Port\CancellationClient` | per-supplier adapter (Phase 4) | tagged iterator / factory |

```yaml
services:
  _defaults:
    autowire: true
    autoconfigure: true

  App\CatalogFeature\Application\:
    resource: '../src/CatalogFeature/Application/'
  App\CatalogFeature\Infrastructure\:
    resource: '../src/CatalogFeature/Infrastructure/'
  # Domain is NOT registered as a service (excluded from resource globs).

  App\CatalogFeature\Domain\Repository\HotelRepositoryInterface:
    alias: App\CatalogFeature\Infrastructure\Repository\DoctrineHotelRepository
```

## 7. HTTP contract

Skeleton route: `GET /health`.

| Route | Method | Success | Failure |
|---|---|---|---|
| `/health` | GET | `200` `{"status":"ok","checks":{"db":"ok"}}` | `503` `{"status":"degraded","checks":{"db":"down"}}` |

The `db` check is a bare `SELECT 1` against `app-db` (no schema required). All later
4xx/5xx responses use a shared JSON problem shape via `Shared\JsonProblemNormalizer`:

```json
{ "type": "about:blank", "title": "Bad Request", "status": 400, "detail": "..." }
```

Routes **reserved but not implemented** this phase (contract anchors, no handlers):
`GET /hotels`, `GET /hotels/{id}/rooms`, `POST /bookings` (→ `202`), `GET /bookings/{id}`,
`POST /bookings/{id}/cancel`, `POST /webhooks/supplier2`.

## 8. Runtimes + Docker

- `Dockerfile`: `dunglas/frankenphp:1-php8.3`, install `pdo_pgsql` + `@composer`,
  `composer install --no-dev`, `composer dump-autoload`.
- **aggregator**: FrankenPHP worker mode (`runtime/frankenphp-symfony`); `Caddyfile`
  serves `public/index.php`; route `/health`; port `8084`.
- **supplier-ingestion**: same image, `command: php bin/console messenger:consume ingestion -vv`
  (idles on an empty Postgres queue).
- `compose.yaml`: add both services (depends on `app-db` healthy + `redis` healthy;
  `DATABASE_URL=postgresql://app:app@app-db:5432/app`, `REDIS_URL`, supplier tokens/URLs).
  Keep the existing `app-db`/`redis`.

## 9. Testing strategy

| Suite | Scope | Infra | Proves |
|---|---|---|---|
| `unit` | pure-PHP Domain tests: entities, value objects, `Interactor` with an in-memory fake repository (implements the Domain interface) | none (no DB/Redis/kernel) | Domain has zero framework deps |
| `functional` | `KernelBrowser`/`WebTestCase` booting the kernel against `app-db`; `GET /health` | Postgres (app-db) | wiring + layers + DB connect |

- `phpunit.xml.dist` declares two suites (`unit`, `functional`).
- `composer test-unit` runs without infra; `composer test` runs both (needs `app-db`).
- Host has no `pdo_pgsql`, so functional tests run in Docker (same pattern as the sims).

## 10. Exit criteria

1. `docker compose up -d --build` → infra + 3 sims + aggregator + ingestion all healthy.
2. `curl localhost:8084/health` → `200 {"status":"ok","checks":{"db":"ok"}}`.
3. `composer test-unit` green with **no** DB/Redis running.
4. `composer test` green (functional boots kernel against `app-db`).

## 11. Assumptions, risks, non-goals

**Assumptions**
- Both runtimes share the same `app-db`/`redis` (build-plan transport note).
- Supplier tokens/URLs arrive via env; suppliers are reachable on the compose network.
- No schema yet: `migrations/` is empty and the health `db` check is a bare `SELECT 1`.

**Risks**
- FrankenPHP worker mode + a long-running consumer in the same image → keep them as **two containers** (done) so the consumer never blocks the web worker.
- `aggregator/`→`app/` consolidation touches `AGENTS.md`/`compose.yaml`; doc sync is deferred until the skeleton lands.
- Over-skeletonization (too many stub modules now) → mitigated by implementing only `CatalogFeature` as a real slice.

**Non-goals (this phase)**
Ingestion adapters, canonical schema, saga/outbox/inbox, idempotency, auth/rate-limiting,
cache invalidation, and any outbound supplier HTTP call.

## 12. Deferred (Phase 2+)

Ingestion adapters (jsonl/xml/scroll), `NormalizedHotelEvent`, Postgres `SKIP LOCKED`
queue consumer, canonical schema + golden-record/bridge tables, `HotelMatcher`/`RoomTypeMatcher`,
search/booking/saga, outbox/inbox, idempotency.
