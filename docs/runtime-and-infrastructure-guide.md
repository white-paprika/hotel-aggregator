# Runtime & Infrastructure Guide — everything outside `src/`

> Purpose: give you **complete command of the non-domain surface** of the `app/` service —
> Docker, Docker Compose, FrankenPHP, Caddy, the Symfony Runtime, env/config plumbing,
> Messenger worker, and healthchecks — so you can defend every line in a technical
> interview with a PHP team lead or a DevOps engineer.
>
> Assumed background: you know PHP and Symfony basics; you are new to FrankenPHP,
> container healthchecks, Caddyfile syntax, and the Runtime component.
>
> Everything below is explained **in the context of this project** (files you can open
> and point at), plus the "must-know" fundamentals an interviewer will probe.

---

## 0. The one picture that explains the whole system

```
host (your laptop)
│
│  curl http://localhost:8084/health
▼
docker publish 8084:80  ──►  container "aggregator"
                              │  Caddy (PID 1)  listens on :80
                              │  ├── static files?  serve from /app/public
                              │  └── otherwise ──► FrankenPHP worker thread (1 of N)
                              │                      │  PHP already running, kernel already booted
                              │                      ▼
                              │                    public/index.php (front controller)
                              │                      │  returns a closure, NOT a response
                              │                      ▼
                              │                    Symfony Runtime (APP_RUNTIME=FrankenPhpSymfony)
                              │                      │  calls the closure → App\Kernel
                              │                      │  worker loop: $kernel->handle($request)
                              │                      ▼
                              │                    HealthController → CatalogFeature → Doctrine
                              │                      │  SELECT 1
                              │                      ▼
                              └──────────────────── 200 {"status":"ok","checks":{"db":"ok"}}
                                       ▲
                                       │ TCP 5432, service name "app-db" (Docker DNS)
                                 container "app-db" (PostgreSQL 16)
```

Three things to notice immediately:

1. **There is no nginx, no PHP-FPM, no FastCGI socket.** One process (Caddy) *is* the web server and hosts PHP in-process.
2. **The kernel is booted once and reused** (worker mode), not rebuilt per request like PHP-FPM.
3. **Containers talk to each other by service name** (`app-db`, `redis`), not by IP — that's Docker's embedded DNS.

---

## 1. Docker fundamentals (the layer an interviewer drills first)

### 1.1 Image vs container vs layer

- **Image** — an immutable, read-only filesystem snapshot + metadata (env, exposed ports, default command). Built from a `Dockerfile`.
- **Container** — a running instance of an image: the image's filesystem + a writable overlay + its own process tree, network namespace, etc.
- **Layer** — every `RUN`/`COPY`/`ADD` instruction in a `Dockerfile` produces a layer. Layers are **content-addressed and cached globally**: if a step's inputs (files + previous layer) are unchanged, Docker reuses the cached result and skips the step entirely.

Practical consequence: `docker compose build aggregator` after changing one `src/` file rebuilds in ~1 second because only the last layers are re-executed.

### 1.2 Our Dockerfile, line by line

```dockerfile
FROM dunglas/frankenphp:1-php8.3
```
The base image: Caddy + PHP 8.3 in one. Debian-based. Runs as **root** by default (fine for a dev pet project; a hardened prod image would add a non-root `USER`).

```dockerfile
WORKDIR /app
```
Sets the working directory for all subsequent `RUN`/`COPY`/`CMD`.

```dockerfile
RUN install-php-extensions pdo_pgsql intl @composer
```
`install-php-extensions` is the helper script from the official Docker PHP images (it decides between apt package / PECL / compiling depending on the extension):
- `pdo_pgsql` — the PDO driver for PostgreSQL. **Doctrine DBAL cannot reach `app-db` without it.** If you ever see `could not find driver` — this is the cause.
- `intl` — ICU/i18n extension; Symfony logs a perf deprecation without it.
- `@composer` — installs the Composer binary (the `@` marks it as a tool, not an extension).

```dockerfile
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts
```
This is the **dependency-layer caching trick**, a classic interview answer:
- Copy **only the manifests** first, run `composer install`, so the resulting `vendor/` layer is cached. It is invalidated *only* when `composer.json`/`composer.lock` change — not on source edits.
- `--no-dev`: skip `require-dev` (phpunit, browser-kit, maker). The image is a runtime, not a test rig.
- `--no-interaction`: never prompt.
- `--prefer-dist`: download zip distributions rather than git clones.
- `--no-scripts`: skip Composer's `post-install-cmd` hooks. Our `composer.json` has `auto-scripts` (`cache:clear`, `assets:install`) that would boot Symfony **during the build**, needing env/DB that don't exist yet. Boot is deferred to runtime.

```dockerfile
COPY . /app
RUN composer dump-autoload --no-dev --no-interaction
```
Copy the real codebase, then regenerate the autoloader now that `src/` is complete. (PSR-4 `App\ => src/` is a directory mapping so autoloading would work anyway; `dump-autoload` finalizes the map and drops dev autoload rules.)

```dockerfile
EXPOSE 80
```
**Documentation only.** `EXPOSE` publishes no port — the actual mapping `8084:80` is in `compose.yaml`.

```dockerfile
CMD ["frankenphp", "run", "--config", "/app/Caddyfile"]
```
The default process. This is **exec form** (a JSON array): no shell wrapper, so `frankenphp` is **PID 1**. PID 1 matters: the kernel routes signals (SIGTERM on `docker stop`, SIGINT on Ctrl-C) directly to it, and it's PID 1's job to forward them. With shell form (`CMD frankenphp run …`), `/bin/sh` would be PID 1 and often *swallows* signals → 10-second forced-kill delays on stop.

> **Interview question:** "Why is the worker service running the same image with a different command?"
> **Answer:** one image, three entry points — the aggregator runs Caddy's `CMD`; `aggregator-worker` overrides it with `worker-entrypoint.sh` → `messenger:consume ingestion`; `supplier-ingestion` overrides it with `ingestion-entrypoint.sh` → the resident `ingestion:relay`. Same codebase (modular monolith), three *runtimes* (web / worker / relay).

### 1.3 `.dockerignore`

```dockerignore
.git/  vendor/  var/  tests/  .phpunit.cache/  .env.local  .env.*.local
```

- `vendor/` **must** be excluded: otherwise `COPY . /app` would overwrite the freshly installed, correctly-architected vendor layer with the host's (possibly different arch, dev deps).
- `var/` — cache/logs from the host build; image should start clean.
- `.git/`, `.phpunit.cache/`, `tests/` — never needed at runtime.
- `.env.local` / `.env.*.local` — secrets; they must not leak into images (good hygiene even here).

### 1.4 Docker Compose (root `compose.yaml`)

**The default network.** Compose creates one network per project; every service joins it and resolves every other service **by name** (Docker's embedded DNS). That's why our app can use `app-db:5432` instead of an IP.

**Ports (`"8084:80"`).** Publish host port 8084 → container port 80. The sims use 8081/8082/8083, Postgres gets 5432/5433, Redis 6380/6381 — all chosen so nothing collides on the host.

**Volumes (named) vs bind mounts.**
- `app-pg:/var/lib/postgresql/data` — a **named volume**: Docker-managed disk that survives container recreation. Postgres data lives here; deleting the container doesn't delete data.
- `./postgres/init:/docker-entrypoint-initdb.d` — a **bind mount** of a host directory into the sims' Postgres. The official Postgres image runs any `.sql`/`.sh` in that dir **only on first init** (when the data dir is empty) — that's how `supplier1/2/3` databases are created.

**Environment.** `environment:` sets process env vars (equivalent to `docker run -e`). Values here **win over** everything in `.env` files (see §5).

**`depends_on` with `condition: service_healthy`** (Compose v2 long syntax):

```yaml
depends_on:
  app-db:
    condition: service_healthy
  redis:
    condition: service_healthy
```

Old Compose v1 `depends_on` only waited for "container started" — which for Postgres means "process exists", not "accepting connections". The `service_healthy` condition blocks our app until the **healthcheck** of `app-db` (`pg_isready`) and `redis` (`redis-cli ping`) actually passes. This is the correct way to order infrastructure and application startup.

**`restart: unless-stopped`** (on `supplier-ingestion`): Docker restarts the worker if it crashes or the daemon restarts, unless you explicitly `docker compose stop` it. The aggregator doesn't set it (Caddy rarely crashes; if it does you'd investigate, not hide it). Not a deep principle — a pragmatic choice.

**Two Postgres, two Redis.** The sims are third parties: their data (`supplier-db`, `supplier-redis`) is walled off from ours (`app-db`, `redis`). Our services **never** touch the sims' infra (HTTP only) — that's the isolation boundary the whole project demonstrates.

---

## 2. FrankenPHP & the Caddyfile

### 2.1 What FrankenPHP actually is

FrankenPHP = **Caddy web server** + **PHP compiled in as a Go↔PHP bridge module** (a custom SAPI). The `php` runs *inside* the server process — no FastCGI, no separate daemon, no socket. It ships a modern HTTP stack (HTTP/2, HTTP/3, automatic HTTPS via Let's Encrypt when you give it a domain).

**Why it beats nginx+PHP-FPM for this project:**
1. One container instead of two.
2. **Worker mode** (below) keeps the Symfony kernel resident in memory — PHP-FPM re-executes `index.php` and re-boots the kernel for every request.
3. Fewer moving parts to explain in a demo.

### 2.2 The Caddyfile

```caddy
{
	frankenphp
}

:80 {
	root * /app/public
	php_server {
		worker {
			file /app/public/index.php
		}
	}
}
```

**Global options block `{ … }`** — configures Caddy itself:
- `frankenphp` — activates the FrankenPHP module, making the `php`/`php_server` directives available.

**Site block `:80 { … }`** — one "server" (vhost):
- `:80` — listen on port 80 on all interfaces, **no hostname matcher** → accepts any `Host` header. (Docker already mapped 8084→80.)
- `root * /app/public` — set the document root for every request matcher (`*`).
- `php_server { … }` — serve PHP "like the built-in dev server": if the URL maps to a real static file, serve it; otherwise route the request to the **front controller** (`index.php`). This is exactly the behavior a front-controller framework needs. (Plain `php` is the lower-level directive where *you* decide what executes what; `php_server` does the sensible default.)
- `worker { file /app/public/index.php }` — switch FrankenPHP from classic mode into **worker mode**.

### 2.3 Classic mode vs worker mode (a must-answer question)

| | Classic mode | Worker mode |
|---|---|---|
| Per request | re-executes `index.php`: autoload → kernel → container compile → route → response | reuses a long-lived PHP process |
| Kernel | booted **every request** | booted **once**, held in memory |
| Latency | ~ms overhead each time | near-zero after warmup |
| Analogy | PHP-FPM | ReactPHP/Swoole-style resident loop |

`worker { file … }` starts a **pool of persistent threads**, each of which executes `index.php` once and then enters a loop waiting for requests. We deliberately **omit `num`** (worker count): FrankenPHP then sizes the pool to the CPU count. The sims pin `num 1` because *they* keep state in process memory; **we don't** — everything durable lives in `app-db`/`redis`, so our app is stateless and can scale across many workers. If you ever hear "why can't I scale workers?", the answer is: you can, iff the app holds no per-process state (no in-memory sessions, no file-based locks, no static mutable globals).

**Memory-safety valve:** the FrankenPHP runtime restarts each worker after `frankenphp_loop_max` requests (default **500**, overridable via `APP_RUNTIME_OPTIONS`) to shed slow memory leaks — a standard long-running-PHP mitigation.

### 2.4 How the worker reaches the Symfony kernel — the Runtime component

`public/index.php` is only 9 lines:

```php
require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
```

It does **not** boot anything. It returns a *closure*. `autoload_runtime.php` (generated by `symfony/runtime`) then:

1. Reads `APP_RUNTIME` from env — we set `Runtime\FrankenPhpSymfony\Runtime` in compose. (Default would be the generic `SymfonyRuntime`.)
2. Instantiates that runtime and calls its **resolver** with the closure → builds `App\Kernel` using `$context` (which carries `APP_ENV`/`APP_DEBUG`).
3. Calls the runtime's **runner**.

The FrankenPHP runtime's `getRunner()` has exactly one decision:

```php
if ($application instanceof HttpKernelInterface && ($_SERVER['FRANKENPHP_WORKER'] ?? false)) {
    return new Runner($application, $this->options['frankenphp_loop_max']);
}
return parent::getRunner($application);
```

- In **worker mode**, FrankenPHP sets `FRANKENPHP_WORKER=1` inside the worker process → the runtime returns a loop that repeatedly calls `$kernel->handle($request)`.
- For `bin/console`, the closure returns a `Console\Application` (not an `HttpKernelInterface`) → falls through to the parent runner → normal CLI execution. **That is why the same image serves web traffic and runs `messenger:consume`.**

> **Interview gold:** "What does `APP_RUNTIME` do and why did you set it?" — It decouples *how the app boots* from *where it runs*. Without it, the default runtime would boot the kernel **once and exit** — useless in a worker loop. The Runtime component is the abstraction that lets one codebase run under CLI, PHP-FPM, and FrankenPHP workers unchanged.

> Caddyfile placement gotcha we actually hit: `worker` is a sub-directive of `php_server`, **not** a Caddy global option. `{ worker … }` at global level → `unrecognized global option: worker`. (The runtime README's `FRANKENPHP_CONFIG="worker ./public/index.php"` is an env-var equivalent — it sets the same thing without a Caddyfile.)

---

## 3. Environment variables & the `.env` chain

### 3.1 Precedence (top wins)

1. **Real environment variables** (compose `environment:`, the shell, CI secrets)
2. `.env.$APP_ENV.local` (uncommitted, per-environment overrides)
3. `.env.$APP_ENV` (committed, per-environment defaults — e.g. `.env.dev` holds a dev-only `APP_SECRET`)
4. `.env.local` (uncommitted)
5. `.env` (committed defaults)

Symfony's Dotenv loads these with `overrideExistingVars=false` — **real env vars are never overwritten by files**. That's why in the container, compose's `APP_ENV=prod` beats `.env`'s `APP_ENV=dev`, while on the host (no compose), `.env` applies.

### 3.2 Who loads `.env`? (surprising answer)

Not the Kernel — **the Symfony Runtime** (via `SymfonyRuntime`, parent of the FrankenPHP runtime) calls `Dotenv::bootEnv()` during bootstrap. In tests, `tests/bootstrap.php` does the same explicitly. One side effect worth knowing: `bootEnv` picks the environment from the existing `APP_ENV` (or defaults to `dev`) and then loads the matching files — that's the mechanism behind the whole chain.

### 3.3 Our variables

| Var | Meaning | Where set |
|---|---|---|
| `APP_ENV` | `dev`/`prod`/`test` — selects `when@…` config blocks, cache dir, log dir | `.env`=dev; compose=prod; phpunit=test |
| `APP_DEBUG` | debug mode: profiler, verbose errors, container cache revalidation | compose=0 |
| `APP_SECRET` | salt for CSRF/session signatures. **Required non-empty in prod** — the kernel refuses to boot without it | `.env` (placeholder), compose (real-ish) |
| `APP_RUNTIME` | which Runtime class bootstraps the app | compose only (aggregator) |
| `DATABASE_URL` | Doctrine DSN: `postgresql://app:app@app-db:5432/app?serverVersion=16&charset=utf8` — `serverVersion` tells DBAL the server's capabilities (it can't be detected reliably), `charset` sets client encoding | compose |
| `REDIS_URL` | `tcp://redis:6379` (predis accepts `tcp://`) — reserved for cache/idempotency later | `.env` + compose |
| `MESSENGER_TRANSPORT_DSN` | leftover template — our real transport is hardcoded in `messenger.yaml` | `.env` |
| `DEFAULT_URI` | base URL used when generating absolute URLs **outside HTTP context** (CLI commands, console messages) | `.env` |

### 3.4 Env processors in config

In YAML, `'%env(VAR)%'` reads an env var; **processors** transform it:
- `'%env(resolve:DATABASE_URL)%'` — resolves Symfony `%param%` placeholders *inside* the env value. (Our test DSN `sqlite:///%kernel.project_dir%/var/test.db` contains `%kernel.project_dir%` — only `resolve` expands it.)
- `'%env(int:…)%'`, `'%env(bool:…)%'`, `'%env(json:…)%'`, `'%env(default:fallback:VAR)%'` — type casting and defaults.

---

## 4. Symfony configuration anatomy (`config/`)

### 4.1 `bundles.php`

Registers bundles per environment: `FrameworkBundle`, `DoctrineBundle`, `DoctrineMigrationsBundle`, `MonologBundle` in **all** envs; `MakerBundle` in **dev only** (it's a code generator — you don't ship it).

### 4.2 `packages/*.yaml` + `when@env` blocks

Each file configures one bundle/component. The `when@dev` / `when@prod` / `when@test` keys are a Symfony 6.2+ convention: those blocks are **only loaded when the kernel boots in that environment**. Examples in our app:

- `framework.yaml`: `when@test: framework: {test: true}` — this one line is what makes `WebTestCase::createClient()` possible (it registers the `test.client` service). We learned this the hard way when the kernel silently booted as `dev` and tests died with *"framework.test is not set to true"*.
- `doctrine.yaml`: `when@prod` switches ORM proxy generation to file-based (`proxy_dir`) and points metadata/result caches at pools.
- `monolog.yaml`: different logging per env (below).
- `routing.yaml`: `when@prod: strict_requirements: null` — in prod, missing route params are tolerated instead of throwing.

### 4.3 `services.yaml` — dependency injection wiring

```yaml
services:
    _defaults:
        autowire: true       # resolve constructor args by type, automatically
        autoconfigure: true  # apply tags by convention (event subscribers, controllers, commands…)

    App\:
        resource: '../src/'
        exclude:
            - '../src/Kernel.php'
            - '../src/CatalogFeature/Domain/Entity/'
            - '../src/CatalogFeature/Domain/ValueObject/'

    App\CatalogFeature\API\Service\HotelCatalogInterface:
        alias: App\CatalogFeature\Application\ApiService\HotelCatalogService

    App\CatalogFeature\Domain\Repository\HotelRepositoryInterface:
        alias: App\CatalogFeature\Infrastructure\Repository\DoctrineHotelRepository
```

Line-by-line thinking:
- `resource: '../src/'` registers **every class under src/** as a service (id = FQCN).
- `exclude` keeps entities and value objects **out of the container** — they are instantiated by factories (`new HotelId(...)`), never injected; registering primitives-taking VOs as services would only invite broken autowiring.
- The two `alias:` entries are the **hexagonal seams**: the API port resolves to its Application implementation; the Domain repository port resolves to its Doctrine implementation. This is the modern replacement for writing `$services->set(...)->bind()` by hand. When we add a second implementation later (in-memory, cache decorator), only this alias changes.

> Why `autowire` can resolve an interface at all: exactly one implementation exists; Symfony's autowiring picks it. The explicit alias is documentation + a future-proofing seam (and what the plan promised).

### 4.4 `routes.yaml` + attribute routing (Symfony 7.4 style)

```yaml
controllers:
    resource: routing.controllers
```

`routing.controllers` is a **magic resource** handled by `AttributeServicesLoader`: it collects every service tagged `routing.controller` and loads `#[Route]` attributes from it. Autoconfiguration adds that tag to any class carrying a `Route` attribute (plus `controller.service_arguments`, which unlocks route-param injection). Net effect: **drop a `#[Route]`-annotated controller anywhere in `src/`, it just works** — no per-controller route imports, no `config/routes/` bookkeeping. `bin/console debug:router` is the verification command.

### 4.5 `doctrine.yaml`

```yaml
doctrine:
    dbal:
        url: '%env(resolve:DATABASE_URL)%'
        server_version: '16'
    orm:
        auto_generate_proxy_classes: true
        enable_lazy_ghost_objects: true
        naming_strategy: doctrine.orm.naming_strategy.underscore_number_aware
        auto_mapping: false
        controller_resolver:
            auto_mapping: false
        mappings:
            catalog:
                type: attribute
                is_bundle: false
                dir: '%kernel.project_dir%/src/CatalogFeature/Infrastructure/Persistence/Doctrine/Entity'
                prefix: 'App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity'
                alias: Catalog
```

The two parts that matter for interviews:
- **`mappings.catalog`** — Doctrine entities are **feature-scoped**, not dumped in `src/Entity`. Each feature module (Booking later) will add its own mapping block; the DDD layering holds even at the ORM level.
- **`enable_lazy_ghost_objects: true`** — ORM 3's lazy-loading generates proxy classes that **extend** the entity. That's why our Doctrine entity is *not* `final`: a final class can't be extended, and the build fails with `Cannot generate lazy ghost … is final`. (Domain entities stay `final` — they're never proxied.) The alternative — PHP 8.4 native lazy objects — isn't available on PHP 8.3, hence the non-final entity.

Also: `use_savepoints` was removed and `controller_resolver.auto_mapping` set to `false` because DBAL 4/DoctrineBundle deprecated both (we fixed the deprecation warnings).

### 4.6 `messenger.yaml`

```yaml
framework:
    messenger:
        transports:
            ingestion: '%env(MESSENGER_TRANSPORT_DSN)%'   # amqp://…/canonical
            failed: '%env(FAILED_TRANSPORT_DSN)%'         # amqp://…/failed (DLQ)
            sync: 'sync://'
        routing:
            App\CatalogFeature\API\Event\NormalizedHotelEvent: ingestion
```

- **Transport = RabbitMQ (AMQP)** since 2026-11-22. The pull does **not** write to the broker directly: it writes an **outbox table** in the same transaction as the raw snapshot, and the resident `ingestion:relay` (claim → publish → mark, lease + renewal) ships rows to AMQP — see `tmp/outbox-relay-publish-ordering.md`. The consumer (`aggregator-worker`) reads AMQP; the `message_id` inbox absorbs at-least-once duplicates.
- **No `doctrine_transaction` middleware** — atomicity is owned by the writer/handler through the explicit `UnitOfWork` port (an ambient transaction would silently degrade the raw-SQL steps).
- **Retries:** 6 retries, 2 s start, ×2, 60 s cap ≈ 2 min before the `failed` DLQ; the handler is idempotent, so a DB blip must not dump the backlog into `failed`.
- `sync://` — the "do it in the same process, right now" transport, used by tests (the functional suite swaps `ingestion`/`failed` to `sync://` in `when@test`, so no ext-amqp is needed).
- `routing:` maps message classes → transports: `NormalizedHotelEvent` → `ingestion`.

### 4.7 `monolog.yaml`

- Global `channels: [deprecation]` — a dedicated log channel for deprecations (keeps them out of the main stream; that's the noisy "User Deprecated" JSON you saw in logs).
- `when@dev` — human-readable text to `var/log/dev.log`, plus a console handler.
- `when@prod` — **`fingers_crossed`**: debug/info are *buffered* (up to `buffer_size: 50`) and only flushed if an **error** occurs — you don't pay the I/O cost of debug logging until something breaks. Flushed output goes to **`php://stderr`** with the **JSON formatter**: structured logs for `docker logs`/log shippers, nothing to stdout where it'd corrupt the HTTP stream.

### 4.8 The rest, quickly

- `cache.yaml` — `framework.cache` pools; currently filesystem-backed. The commented Redis block is exactly where Phase 3's tag-aware cache will plug in.
- `validator.yaml` — `when@test` disables the *compromised password* check (it would call the internet in tests).
- `doctrine_migrations.yaml` — migrations classes live in `migrations/` under the `DoctrineMigrations` namespace (deliberately **not** autoloaded as app code).
- `preload.php` — PHP opcache preload of `var/cache/prod/*.preload.php` (the container classes), a prod-only startup optimization. FrankenPHP + preload = the warm kernel is also in the *opcode* cache.
- `config/reference.php` — auto-generated **static-analysis reference** (config schema for IDE/Psalm) from the Symfony 7.4 skeleton; our app uses classic YAML config, so this file is inert at runtime.

---

## 5. Healthchecks (full mechanics)

### 5.1 How Docker healthchecks work

Each service can declare `healthcheck`; Docker runs `test` inside the container every `interval` and maps the exit code: **0 = healthy, 1 = unhealthy, 2 = reserved (never use)**. States: `starting` (during `start_period`) → `healthy` | `unhealthy`. Knobs:

| Knob | Ours (web) | Meaning |
|---|---|---|
| `interval` | 5s | probe cadence |
| `timeout` | 5s | kill a hung probe after this |
| `retries` | 30 | consecutive failures before `unhealthy` |
| `start_period` | 15s | grace window — failures here **don't count** |

The 15s `start_period` is deliberate: a cold FrankenPHP worker must compile the prod container (~seconds) before `/health` answers; without the grace, a slow first boot would flip the container unhealthy for no reason. `retries×interval = 150s` of tolerated DB outage before the status degrades — a business judgment: the aggregator is *coupled* to the DB, so "DB down for 2.5 min = unhealthy" is the correct signal.

### 5.2 Our web probe, line by line

```sh
#!/bin/sh
set -eu
php -r 'exit(str_contains(@file_get_contents("http://localhost/health") ?: "", "\"db\":\"ok\"") ? 0 : 1);'
```

1. `set -eu` — abort on any failing command; error on unset variables (shell hygiene).
2. A **throwaway PHP CLI process** issues a **self-HTTP request** to `http://localhost/health` — i.e., it traverses the entire real path: Caddy → worker → kernel → controller → Doctrine. This is the strongest probe you can write: a `pgrep frankenphp` would only prove the process exists, not that the *stack works*.
3. `@file_get_contents(...)` — `@` suppresses warnings (connection refused during startup); returns the body, or `false` if the connection fails. `?: ""` coerces `false`→`""`.
4. `str_contains(..., "\"db\":\"ok\"")` — the literal substring `"db":"ok"`. This is a **semantic assertion**: the DB probe inside `/health` must have succeeded. If Postgres is down, `/health` answers `503 {"status":"degraded","checks":{"db":"down"}}` — the substring is absent → probe fails → eventually `unhealthy`.
5. `exit(0|1)` — the exit code *is* the health signal.

**Why PHP instead of `curl`/`wget`:** the image guarantees `php` but not curl; and PHP's HTTP wrapper gives us the request without adding a package.

**The graceful degradation contract.** This only works because of a decision deep in the code: `HotelRepositoryInterface::ping()` catches `Throwable` and returns `false` instead of letting the connection exception bubble into a 500. Health endpoints must **degrade, not crash** — the probe turns that into a machine-readable exit code.

### 5.3 The other probes

- `app-db`: `pg_isready -U app -d app` — Postgres's own liveness tool; exit 0 = accepting connections.
- `redis`: `redis-cli ping` → `PONG`.
- `aggregator-worker` and `supplier-ingestion`: `php /app/bin/console messenger:stats` — boots the kernel and asks Messenger for per-transport queue depths (AMQP stats). It proves: PHP runs, kernel compiles, the AMQP config resolves. 30s interval / 5 retries / 20s start_period: both are *batch* processes, so sluggishness tolerance is higher than the web service.

---

## 6. The three-runtime design & the Messenger worker

**One image, three `CMD`s** is the physical realization of the *modular monolith with three runtimes* decision:

- `aggregator` (web) — interactive, latency-sensitive; horizontal scale = more FrankenPHP workers/containers.
- `aggregator-worker` — batch, throughput-oriented; `messenger:consume ingestion --time-limit=3600 --memory-limit=96M` consumes `NormalizedHotelEvent` from AMQP.
- `supplier-ingestion` (relay) — the resident `ingestion:relay` (claim → publish → mark, lease + renewal, cooperative SIGTERM stop, memory-limit recycle); the pull itself is a one-shot command run on demand.

`bin/console` works in the same container because `autoload_runtime.php` + the Runtime component route it to the console runner (§2.4). `APP_RUNTIME` is set only on the aggregator — harmless either way, but it signals intent: worker mode is a web-runtime concern.

---

## 7. Test infrastructure

- `phpunit.dist.xml` declares two suites: `unit` (pure domain, **no kernel, no DB**) and `functional` (boots the kernel). `failOnDeprecation/failOnNotice/failOnWarning: true` — the strictest useful settings.
- `<server name="APP_ENV" value="test" force="true"/>` — forces the kernel into the `test` environment (activating `when@test` config, including `framework.test: true` for `WebTestCase`). **Gotcha we hit:** `$_ENV['APP_ENV']` vs `$_SERVER['APP_ENV']` vs `getenv()` disagree after Dotenv runs — `KernelTestCase` reads `$_ENV` first; the `force="true"` server setting is what keeps all three consistent.
- `.env.test` points `DATABASE_URL` at **SQLite** — the host has no `pdo_pgsql`, so functional tests run fully locally (Postgres-specific behavior is exercised in Docker/CI instead). `sqlite:///%kernel.project_dir%/var/test.db` + `env(resolve:…)` = the `%kernel.project_dir%` placeholder gets expanded by the `resolve` processor (§3.4).
- `tests/bootstrap.php` — autoloader + `Dotenv::bootEnv` + `umask` fix. It's the *only* test-side bootstrap; the kernel is booted by `KernelTestCase`.
- `bin/phpunit` — thin wrapper: `require vendor/phpunit/phpunit/phpunit`.
- `symfony/phpunit-bridge`'s `SymfonyExtension` — adds **clock mocking** and **DNS mocking** for `App\` namespaces (essential once the SAGA tests time-sensitive logic).
- `symfony/browser-kit` — provides `KernelBrowser` (`AbstractBrowser`), which `WebTestCase::createClient()` returns. Without it: `Class "Symfony\Component\BrowserKit\AbstractBrowser" not found`.
- **Stale-cache trap we hit:** with `APP_DEBUG=0` in tests, the kernel used a **cached container without revalidation** — config changes didn't appear until `var/cache/test` was wiped. Tests must run in debug mode (default) so the container is revalidated. (Removed `APP_DEBUG=0` from the phpunit config after debugging this.)

---

## 8. Interview Q&A bank (drill these)

**Docker**
1. *Why is `composer install` before `COPY .`?* → layer caching: vendor rebuilds only when manifests change.
2. *What does `EXPOSE` do?* → nothing but documentation; `ports:` in compose does the publishing.
3. *Exec vs shell form CMD?* → exec = no shell, PID 1, signals work; shell = `/bin/sh -c`, signals swallowed.
4. *`depends_on` v1 vs v2?* → v2 adds `condition: service_healthy`, gating on healthchecks, not just process start.
5. *Named volume vs bind mount?* → named = Docker-managed persistence; bind = host dir (our initdb scripts are the one bind mount).
6. *Why can containers reach each other by name?* → compose's default network + embedded DNS.
7. *Why two Postgres/two Redis?* → supplier infra is third-party; ours is walled off; services never cross the boundary except over HTTP.

**FrankenPHP/Caddy**
8. *What is FrankenPHP?* → Caddy + PHP in-process (custom SAPI), HTTP/2/3, auto-HTTPS.
9. *Why worker mode?* → kernel boots once, stays resident; request = handle(), not full boot.
10. *When can't you scale workers?* → when the app holds process-local state; we're stateless (DB/Redis), so `num` stays default.
11. *What's `frankenphp_loop_max`?* → workers restart after N requests to counter memory leaks (default 500).
12. *What does `php_server` do that `php` doesn't?* → built-in-server semantics: static files served, everything else → front controller.
13. *Where did we put the `worker` directive and why?* → inside `php_server`; global placement errors (`unrecognized global option`).

**Runtime/env**
14. *What does `public/index.php` return?* → a closure; the Runtime component resolves it and runs the kernel.
15. *What does `APP_RUNTIME` do?* → selects the bootstrap strategy; the FrankenPHP runtime adds the worker loop; default runtime boots once and exits.
16. *Why does `bin/console` work with the FrankenPHP runtime set?* → the runner falls back to the console runner for non-HttpKernel apps.
17. *`.env` precedence?* → real env > `.env.$APP_ENV.local` > `.env.$APP_ENV` > `.env.local` > `.env`; files never override real vars.
18. *Who loads `.env`?* → the Runtime (and test bootstrap), via `Dotenv::bootEnv`.

**Symfony config**
19. *What is `when@test`?* → env-conditional config; `framework.test: true` there is what makes `WebTestCase` work.
20. *What do the two aliases in `services.yaml` do?* → bind the hexagonal ports (API port + repo port) to implementations; swap point for future decorators.
21. *How does attribute routing work in 7.4?* → `routing.controllers` loads routes from every service tagged `routing.controller` (auto-tagged by `#[Route]`).
22. *Why is the Doctrine entity not `final`?* → ORM lazy-ghost proxies extend entities; final breaks proxy generation.
23. *Why feature-scoped ORM mappings?* → entities live in each feature's Infrastructure (DDD layering), each mapping block per feature.
24. *What's the transport now?* → RabbitMQ via a Postgres outbox: the pull writes snapshot + event atomically to the outbox table, `ingestion:relay` publishes to AMQP (at-least-once), `aggregator-worker` consumes; `message_id` inbox dedupe absorbs duplicates.
25. *What's `fingers_crossed`?* → buffered debug logs flushed only on error; prod logs = JSON to stderr (structured, shippable, keeps stdout clean).
26. *What does `%env(resolve:…)%` do?* → expands `%params%` inside env values (e.g. `%kernel.project_dir%` in the sqlite test DSN).

**Healthchecks**
27. *Liveness vs semantic probe?* → we assert the *body* contains `"db":"ok"` — the dependency check must pass, not just the HTTP 200.
28. *Why does `/health` return 503 rather than 500 when DB is down?* → `ping()` catches and returns `false`; degradation is a contract, not an accident.
29. *What is `start_period` for?* → grace for kernel boot/container compile so slow first start isn't counted as failure.
30. *Exit codes?* → 0 healthy, 1 unhealthy, 2 reserved.

**Three runtimes**
31. *Why one image, three services?* → modular monolith; same code, three `CMD`s; shared `app-db` hosts the outbox, RabbitMQ carries the events, and the relay decouples "write atomically" from "publish to a broker".
32. *What runs the ingestion worker?* → `aggregator-worker` runs `messenger:consume ingestion`; `supplier-ingestion` runs the resident `ingestion:relay`; both healthchecked via `messenger:stats`.

---

## 9. War stories — the real bugs we hit while building this

Each of these is a perfect interview anecdote (problem → diagnosis → fix):

1. **Symfony 7.2 was EOL and Composer *blocked the install*.** The registry only had ≤7.2.9 and Composer 2.10's security-advisory blocking refused it → switched to the actual LTS, **7.4** (`v7.4.23`). Lesson: "LTS" means the `.4` releases — 7.2 was never LTS, and EOL lines accrue advisories.
2. **`unrecognized global option: worker`** — put the FrankenPHP `worker` directive inside `php_server`, not the Caddyfile global block.
3. **`Cannot generate lazy ghost: … is final`** (prod cache clear) — Doctrine ORM 3 proxies require non-final entities (PHP 8.3 has no native lazy objects).
4. **`You cannot create the client … "framework.test" is not set to true`** — the kernel booted as `dev` because `$_ENV['APP_ENV']` picked up `.env`'s value (Dotenv populates `$_ENV` even when `$_SERVER` says `test`), then a **stale `var/cache/test`** container (compiled before browser-kit existed) masked the real state. Fixed by removing `APP_DEBUG=0` from tests and clearing the test cache.
5. **`Class "Symfony\Component\BrowserKit\AbstractBrowser" not found`** — `WebTestCase` needs `symfony/browser-kit` (dev).
6. **Deprecation: "install intl for best performance"** — added `intl` to `install-php-extensions`; gone.
7. **DoctrineBundle deprecations** (`use_savepoints`, `controller_resolver.auto_mapping`) — removed/set explicitly against DBAL 4.
8. **Flex generated `compose.yaml` + `compose.override.yaml` inside `app/`** (doctrine-bundle recipe adds a database service) — deleted; infra lives in the root compose file, the per-app ones were noise.

---

## 10. If you only memorize ten things

1. Image = immutable layers; container = running instance; caching follows instruction order — **manifests first, then install, then source**.
2. Exec-form `CMD` → PID 1 → signals; shell form breaks that.
3. FrankenPHP = Caddy+PHP in one process; **worker mode = resident kernel**, valid because the app is stateless.
4. `public/index.php` returns a **closure**; `APP_RUNTIME` picks the boot strategy; `FRANKENPHP_WORKER` triggers the worker loop.
5. `.env` files **never** override real env vars; `bootEnv` (from the Runtime) loads them.
6. `when@env` = environment-conditional config; `framework.test: true` enables WebTestCase.
7. Interfaces resolve by autowiring to their single implementation; our **aliases** make the hexagonal ports explicit.
8. Healthcheck exit code is the contract; ours is a **semantic** probe (body must contain `"db":"ok"`); `/health` **degrades (503)** instead of crashing because `ping()` swallows connection errors.
9. Doctrine messenger transport = Postgres table; `auto_setup` creates it; the whole two-runtime design leans on the shared `app-db`.
10. Tests run with debug-mode cache revalidation; a stale `var/cache/test` is the first suspect for "config change didn't take effect".
