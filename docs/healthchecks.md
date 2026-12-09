# Healthchecks — how they work in this project

Two layers answer "is the system healthy", and they are deliberately different in scope.

## Layer 1: container health (compose)

Each long-running service declares a Docker healthcheck in the compose file. This is the
*runtime-specific* gate — it decides whether a container is `healthy` for `depends_on` and the
`(healthy)` badge in `docker compose ps`.

| Service | Probe | Why this probe |
|---|---|---|
| `aggregator` | `docker/healthcheck.sh` — HTTP GET `/health`, healthy iff **200** | the web runtime's own health surface (Layer 2) |
| `aggregator-worker` | `php bin/console messenger:stats` every 30s | proves the kernel boots AND the broker/DB are reachable for the consumer |
| `supplier-ingestion` | `php bin/console messenger:stats` every 30s | same for the relay runtime |

Container healthchecks **never restart** anything — restarts are driven only by the process exit +
`restart: unless-stopped`. Healthchecks feed `depends_on` and observability.

`docker/healthcheck.sh` checks the **HTTP status line**, not the JSON body:

```sh
php -r '
    $ctx = stream_context_create(["http" => ["ignore_errors" => true]]);
    @file_get_contents("http://localhost/health", false, $ctx);
    exit(str_starts_with($http_response_header[0] ?? "", "HTTP/1.1 200") ? 0 : 1);
'
```

- `ignore_errors` makes `file_get_contents` return the body even on 503 (instead of returning
  `false` on the HTTP error).
- `$http_response_header[0]` is the raw status line after any http-wrapper request.
- **200 = healthy, anything else (including connection refused → no headers) = unhealthy.**
- The status code is the machine contract; the JSON body is for humans/dashboards — so this
  probe is payload-agnostic and never needs updating when the body shape evolves.
- Line-by-line explanation of the script itself (shebang, `set -eu`, `php -r`, exit codes):
  `docs/shell-scripts-explained.md`.

## Layer 2: the app-level `/health` endpoint (feature-contributed probes)

`GET /health` (in `src/Presentation/Controller/HealthController.php`) is the *system-level*
health surface. It knows nothing about dependencies — features contribute probes, and the
endpoint aggregates them.

### The pieces

| Piece | Location | Role |
|---|---|---|
| `HealthCheckInterface` | `Shared/Domain/Port/` | one probe: `roles()`, `isCritical()`, `check(): HealthCheckResult` |
| `HealthCheckResult` | `Shared/Domain/Port/` | outcome DTO: `name`, `healthy`, `detail` |
| `HealthReport` | `Shared/Domain/Port/` | aggregated report: `healthy` + wire-shaped `checks` list |
| `CanonicalDbHealthCheck` | `CatalogFeature/Infrastructure/Health/` | the Postgres probe (`SELECT 1`), tagged `health.check` |
| `HealthCheckRegistry` | `Shared/Infrastructure/Health/` | role filter: keeps only checks whose `roles()` include the current `APP_ROLE` |
| `HealthCheckRunner` | `Shared/Infrastructure/Health/` | runs checks, computes overall health from severities |

### The contract every check must honor

- **Never throw.** `check()` catches everything and returns `HealthCheckResult::down(name, detail)`.
  A hung dependency must not stall the endpoint.
- **Cheap and timeout-bounded.** DB probe = bare `SELECT 1`; a future Redis probe = `PING`;
  a future broker probe = short-timeout connect. No heavy queries, no queue drains.
- **Schema-less.** `SELECT 1` (not a table read) so `/health` passes even before migrations ran.

### Roles: why `APP_ROLE` exists

The same kernel boots in three containers (`APP_ROLE=web|worker|relay`, set in the compose
files). A check is registered only for runtimes whose `roles()` include the current role —
e.g. a future `BrokerHealthCheck` declares `['worker', 'relay']`, because the web runtime never
talks to RabbitMQ. A broker outage then degrades only the runtimes that care.

### Why only `db` exists today (and where redis/broker checks actually live)

Only one check is registered in Phase 2, deliberately:

- **Redis** — no runtime uses it *yet* (Phase 2 ingestion has no cache code; `REDIS_URL`/`LOCK_DSN`
  are configured for Phase 3). A probe for an unused dependency would report "ok" while saying
  nothing — or worse, fail `/health` for a service the runtime doesn't need. The check gets
  contributed by the feature that starts using Redis (Phase 3 search cache) — that's the
  owner-contribution rule in action, not an omission.
- **RabbitMQ** — it IS used, but by the runtimes that don't serve HTTP: the worker and the
  relay. The web `aggregator` (the only runtime exposing `/health`) never touches the broker, so
  a `BrokerHealthCheck` in the app registry would be filtered out by `APP_ROLE` anyway. Broker
  reachability is already enforced at the **container layer**: the worker/relay healthchecks run
  `messenger:stats`, which calls the transport's `getMessageCount()` — an AMQP connection — so a
  broker outage fails those containers' healthchecks directly. A `BrokerHealthCheck` becomes
  relevant only if a runtime that serves `/health` starts using the broker.
- **The `failed` DLQ** — not a liveness probe; it's an ops check. Messages land there after the
  ~2-minute retry window (see `messenger.yaml`), and no worker consumes it by design (an
  auto-replaying DLQ consumer would loop poison). Recovery is manual: `messenger:failed:show`
  to inspect, `messenger:failed:retry` after the cause is fixed. Alert on a non-zero count:
  `php bin/console messenger:stats` in the worker container (the `failed` queue is listed when
  non-empty).

Rule of thumb: **register a probe where the dependency is used; use the container healthcheck
where the dependency has no HTTP surface.**

### Severity: critical vs non-critical

- A **critical** failure → overall `status: degraded` + **HTTP 503** (e.g. Postgres).
- A **non-critical** failure → reported as `down` in the body, but overall `status: degraded`
  with **HTTP 200** (e.g. a supplier sim down — the aggregator still serves stale data).
- All checks passing → `status: ok` + **HTTP 200**.

### The payload

```json
{
  "status": "ok",
  "checks": [
    {"name": "db", "status": "ok", "detail": null}
  ]
}
```

`status` is computed; `checks` is a stable array of `{name, status, detail}` — adding a
dependency just adds an entry. `detail` is `null` when healthy and carries the failure reason
when down.

### Adding a new check (the recipe)

1. Implement `HealthCheckInterface` in the feature that owns the dependency, tag it
   `#[AutoconfigureTag('health.check')]`.
2. Declare `roles()` (runtimes that use the dependency) and `isCritical()` (503 vs degraded-200).
3. Nothing else — the registry, runner, controller, payload, and `healthcheck.sh` all adapt
   automatically (only the *container* healthcheck might need updating if you change the 200/503
   contract itself).
