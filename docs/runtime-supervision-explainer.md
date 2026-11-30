# Runtime supervision & startup explainer

How the three app containers are started in prod, who restarts them, how memory is handled,
and the three shell scripts that make it work. Written for reading; ask follow-ups freely.

> Line-by-line, noob-friendly breakdown of every script (with sh-vs-bash, `set -eu`,
> `exec`, `$@`, exit codes and signals): see `docs/shell-scripts-explained.md`.

---

## 1. The three shell scripts

### 1.1 `docker/healthcheck.sh` — used by `aggregator` only

```sh
php -r '
    $ctx = stream_context_create(["http" => ["ignore_errors" => true]]);
    @file_get_contents("http://localhost/health", false, $ctx);
    exit(str_starts_with($http_response_header[0] ?? "", "HTTP/1.1 200") ? 0 : 1);
'
```

- `ignore_errors => true` makes `file_get_contents` return the body even on 503 (otherwise it
  emits a warning and returns `false`).
- `$http_response_header` is a PHP built-in variable populated after any HTTP request via the
  http wrapper — `[0]` is the raw status line (`HTTP/1.1 200 OK`).
- The container is healthy ⇔ `/health` answers **200**. The status code is the machine contract
  and the JSON body is for humans, so this probe is payload-agnostic — it survives any future
  body restructure (the old version grepped `"db":"ok"` and broke when the payload changed).

- Compose polls it **every 5s** (timeout 5s, 30 retries, 15s start grace).
- The container is `healthy` only when the app boots and reaches Postgres.
- `/health` itself aggregates the feature-contributed probes (see `docs/healthchecks.md`).

### 1.2 `ingestion-entrypoint.sh` — the outbox-relay runtime

```sh
set -eu

php /app/bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

exec php /app/bin/console ingestion:relay -vv
```

1. **Migrations first**, on every container start. Idempotent — prints
   "Already at the latest version" when nothing is pending.
2. `exec` replaces the shell process with the **resident relay loop**: it claims outbox rows
   under a short transaction, publishes them outside any transaction (with lease renewal), marks
   them, repeats forever. See Q2 for why `exec` matters.
3. The **pull is NOT part of this container**. It is a one-shot command:

   ```bash
   docker compose run --rm supplier-ingestion php bin/console ingestion:pull s1
   ```

   `--rm` removes the throwaway container afterwards.

### 1.3 `worker-entrypoint.sh` — the consumer runtime

```sh
set -eu

php /app/bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

TRANSPORT="${1:-ingestion}"
shift 2>/dev/null || true

exec php /app/bin/console messenger:consume "$TRANSPORT" "$@" -vv
```

Same pattern: migrate → `exec` the consumer. Compose passes
`ingestion --time-limit=3600 --memory-limit=96M` (see Q3 for the line-by-line).

---

## 2. Startup in prod (`compose.prod.yaml`)

| Service | Main process | Limits / recycling | Restart policy | Healthcheck |
|---|---|---|---|---|
| `aggregator` | `frankenphp run` (Caddy) — from the image CMD | none — lives forever | **none** (stays dead; bring back with `up -d`) | `healthcheck.sh` every 5s |
| `aggregator-worker` | `messenger:consume ingestion --time-limit=3600 --memory-limit=96M` | **exits after 1h OR memory ceiling hit** | `unless-stopped` | `messenger:stats` every 30s |
| `supplier-ingestion` | `ingestion:relay -vv` | none — runs until failure | `unless-stopped` | `messenger:stats` every 30s |

The worker container restarts when its PHP consume process exits — **whichever comes first**:
1 hour elapsed (`--time-limit=3600`) or its memory ceiling (`--memory-limit=96M`) — plus on any
crash. Each exit → Docker's `restart: unless-stopped` starts a fresh container → entrypoint runs
migrations again (no-op) → new consumer. Deliberate worker recycling against slow leaks.

---

## 3. Questions & answers

### Q1 — Why implement `ping()` in `DoctrineCanonicalHotelRepository` if it only checks the general Postgres connection?

Because the *health check logic* is not allowed to know about Doctrine. The
`/health` endpoint goes through the CatalogFeature's health interactor, which depends on the
**domain port** `CanonicalHotelRepositoryInterface` — hexagonal: the domain asks "can I reach the
canonical hotel store?", the infrastructure decides *how* to probe. The Doctrine implementation
answers with a bare `SELECT 1` **deliberately schema-less**: the healthcheck must pass even
before migrations ran (the worker entrypoint applies them at start), so it must not touch any
table. So: `ping` lives on the port because that's the seam the health check speaks to; it probes
the raw connection because a schema-aware probe would fail before first migration.

### Q2 — running a command in a shell script, `exec`, and why stopping that process stops the container

**Step 1 — how the container runs the script.** Docker starts a container by executing exactly
one command: for the worker it is the entrypoint script (via compose's `command:`), so that
shell script's process becomes **PID 1** — the container's "main process". Everything a
container does lives under this one process tree.

**Step 2 — a shell running a command normally.** In a script, a bare `php foo` makes the shell
**fork a child** and wait for it:

```
sh (PID 1, blocked in wait) ──> php foo (PID 42, does the work)
```

Two properties of this tree matter:

- **Signals go only to PID 1.** `docker stop` sends SIGTERM to the container's PID 1 — which is
  now the *waiting shell*, not PHP. Plain `sh` does **not** forward signals to its children, so
  the consumer never hears about the stop and keeps working. After Docker's 10s grace period it
  escalates to SIGKILL — mid-message, mid-transaction, ack lost (the message gets redelivered
  later; safe but wasteful).
- **The container lives while PID 1 lives.** If the child crashed, the shell would exit, too —
  but the *shell* decides, not the work process.

**Step 3 — `exec` replaces the shell.** `exec` is a shell built-in that **does not spawn a
child**: it *replaces* the running shell process with the command. Same PID, new program:

```
php foo (PID 1 — the shell is gone; PHP IS the main process now)
```

**Step 4 — why "stopping the process stops the container."** A container's lifecycle is defined
as: *the main process (PID 1) is running*. There is no other definition of "the container is
up". So:

- `docker stop` → SIGTERM → now goes straight to PHP → Symfony's console handles it:
  `messenger:consume` stops pulling new messages, **finishes the in-flight message, commits and
  acks it**, then exits gracefully ("drains the current batch").
- When PHP exits — for *any* reason: graceful stop, the hourly `--time-limit`, the memory
  ceiling, or a crash — PID 1 is gone, so the container is done. Docker's restart policy
  (`restart: unless-stopped`) then starts a fresh container, the entrypoint re-runs, and a new
  consumer appears.

So the chain is: **exec makes the real worker the main process → the main process's lifetime IS
the container's lifetime → its exit is what the restart policy reacts to.** Without `exec` the
main process would be a passive shell that neither receives the stop signal usefully nor
represents the worker's health.

Three benefits of the `exec` arrangement:

1. **Graceful shutdown**: SIGTERM reaches the consumer → clean ack, no redelivery churn.
2. **Honest exit codes**: the container exits with PHP's code, not the shell's — the restart
   policy sees the worker's real success/failure.
3. **Correct PID-1 duties**: PID 1 must reap its own children (PHP does); a waiting shell would
   also do this, but without forwarding signals.

> Graceful handling requires the `pcntl` extension (CLI-only; Symfony guards with
> `function_exists` and silently runs unhandled without it — SIGTERM would then kill instantly).
> Our image installs it explicitly; verified live: SIGTERM → "Stopping worker." → exit 0 for both
> the consumer and the relay. Note: `docker kill -s SIGTERM <container>` counts as a *user stop*,
> so `restart: unless-stopped` correctly does NOT bring it back — `docker stop` followed by
> `docker compose up -d` is the deploy path.

### Q3 — `set -eu`, `TRANSPORT="${1:-ingestion}"`, the `exec` line

**`set -eu`** — two safety flags:

- `-e` (errexit): exit the script immediately if any command fails. If migrations fail, the relay
  never starts.
- `-u` (nounset): referencing an unset variable is an error — catches typos and missing args
  instead of silently using empty strings.

**`TRANSPORT="${1:-ingestion}"`** — "take the first script argument, default to `ingestion`".
`${var:-default}` expands to the default when the variable is unset **or empty**. This makes the
entrypoint reusable: a future `failed`-queue drainer can be started with the same script and a
different transport name.

**`shift 2>/dev/null || true`** — removes `$1` (the transport name) from the argument list. The
`2>/dev/null || true` silences the edge case of shifting with zero arguments (never happens here,
but keeps `set -e` happy). After the shift, `$@` contains only the extra flags.

**`exec php /app/bin/console messenger:consume "$TRANSPORT" "$@" -vv`** —

- `"$TRANSPORT"` — which queue to consume (from compose: `ingestion`).
- `"$@"` — the remaining flags from compose: `--time-limit=3600 --memory-limit=96M`.
- `-vv` — very-verbose output = the structured JSON lines we watch in `docker compose logs`.
- `exec` — see Q2.

### Q4 — Where is "restart when the PHP process exits" configured?

In the compose file, per service:

```yaml
  aggregator-worker:
    ...
    restart: unless-stopped
```

Docker's **restart policy** semantics: whenever the container's main process (PID 1) exits — for
*any* reason, crash or graceful, any exit code — the daemon starts the container again (with
increasing backoff between rapid failures), **unless** you explicitly stopped it
(`docker stop` / `docker compose stop`) or the daemon was down at exit time.

So the hourly / memory-triggered exit of `messenger:consume` is what the policy reacts to. Note:
the **healthcheck plays no part in restarting** — `healthy/unhealthy` only feeds `depends_on`
and the `(healthy)` badge in `docker compose ps`; restarts are purely process-exit driven.
(`supplier-ingestion` has the same policy; `aggregator` has none — it stays dead until you
`docker compose up -d`.)

### Q5 — Is it good policy to give memory handling to PHP instead of Docker? And if PHP exits anyway, why restart the whole container instead of just the PHP process?

**Graceful vs hard kill — the core reason.** The two mechanisms kill differently:

- **PHP-side (`--memory-limit`)** is a *graceful* ceiling: the consumer stops accepting new
  messages, finishes and **acks** the in-flight one, then exits. No message loss, no mid-write
  kill, transactions commit or roll back cleanly.
- **Docker-side (`deploy.resources.limits.memory`)** is a *hard* OOM kill: the kernel kills the
  process mid-statement, mid-transaction. Our transactions roll back (safe), but an unacked
  broker message gets redelivered — and if the same fat message re-triggers OOM every time, you
  get a poison loop. Hard limits are a backstop for runaway containers, not a worker lifecycle
  tool.

So "handling memory to PHP" is the *right* policy for a message consumer: the limit is placed
where the process can shut down safely. Symfony's own docs recommend exactly this combination
(time-limit + memory-limit) for long-running consumers.

**Why restart the container and not just the PHP process?** Because a container is "one main
process". When PID 1 exits, nothing inside the container is left to spawn a replacement. You have
three options:

1. **A supervisor inside the container** (s6/supervisord) that re-spawns PHP — adds a layer,
   fights the one-process-per-container idiom, and you'd reimplement restart/backoff logic
   Docker already has.
2. **A shell loop** (`while true; do php consume; done`) — loses the `exec`/PID-1 signal
   semantics from Q2 and masks failures.
3. **Docker's restart policy** (what we use) — the standard supervisor: declarative, gives
   backoff on crash loops, keeps signals correct. "Restart the container" *is* "restart PHP" at
   this granularity, and the cost is trivial (fast boot, no-op migrations, reconnect to
   RabbitMQ).

### Q6 — What controls `supplier-ingestion` and `aggregator` memory then?

- **`supplier-ingestion` (relay)**: no time/memory limits at all. It is a loop that claims a
  small batch, publishes, marks, and discards — memory stays flat by design, so it runs forever.
  The only ceilings are PHP's `memory_limit` ini value and the OS/cgroup defaults (no explicit
  compose limits).
- **`aggregator` (FrankenPHP)**: same story — PHP worker threads under Caddy, bounded only by
  PHP's ini `memory_limit` per process and system defaults. No compose limits, no worker
  recycling configured in the Caddyfile.
- **`aggregator-worker`**: the **messenger-level** `--memory-limit=96M` (graceful, Q5).

⚠️ **Finding fixed while verifying this**: the container image's PHP ini has
`memory_limit => 128M`. The original messenger limit of 256M could therefore never trigger —
PHP would fatal at 128M first (ungraceful, though the restart policy still caught the exit).
The worker now runs `--memory-limit=96M`, safely below the 128M ini ceiling, so the graceful
recycling actually happens before PHP ever fatals. Rule to remember: **the messenger memory
limit must always stay below the PHP ini `memory_limit`**, or the graceful path never fires.

---

## 4. Quick reference

```bash
# see the running stack + restart policy effects
docker compose ps

# follow the two background runtimes
docker compose logs -f supplier-ingestion aggregator-worker

# one-shot pull (creates a throwaway container)
docker compose run --rm supplier-ingestion php bin/console ingestion:pull s1

# inspect a container's restart count / exit codes
docker inspect hotels-aggregator-pet-project-aggregator-worker-1 --format '{{.RestartCount}} {{.State.OOMKilled}}'

# check the effective PHP memory_limit inside a container
docker compose exec aggregator-worker php -i | grep memory_limit
```
