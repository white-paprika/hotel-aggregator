# Shell scripts explained — the noob edition

Line-by-line walkthrough of every `.sh` script in `app/docker/`, plus the core scripting
concepts each line uses. No prior shell knowledge assumed.

---

## What a shell script IS (in its core)

- A **shell** is the program that reads what you type and runs commands for you (in a terminal,
  or inside a container).
- A **shell script** is just a text file containing a list of those commands, executed **line by
  line, top to bottom**, exactly as if you typed them.
- Docker starts a container by running **one command**. If that one command must do several
  things in order — "migrate the DB, *then* start the consumer" — you bundle the sequence into a
  script and make the script the command.

Our scripts are tiny: 3–8 lines each. Their job is "prepare, then hand over to the real
long-running program".

## `sh` vs `bash` — what's the difference?

Both are **shells** (command interpreters). The difference is the language dialect:

| | `sh` | `bash` |
|---|---|---|
| What it is | the standard POSIX shell — the lowest common denominator of shell languages | GNU's bigger, newer shell |
| Extra features | — | arrays, `[[ ]]` conditions, `==` in `[ ]`, `$RANDOM`, `source` sugar, better history/autocomplete |
| `/bin/sh` points to | `dash` (Debian/Ubuntu) or `ash`/busybox (Alpine) | — |
| When to use | maximum portability; container entrypoints | interactive use, complex scripts |

The rule: **`#!/bin/sh` means the script promises to use only POSIX features.** All three of our
scripts declare `#!/bin/sh`, and they all honor it — nothing bash-specific inside. That matters:
the FrankenPHP image is Debian-based (so `/bin/sh` = `dash`), but if the image ever switches to
Alpine (busybox `ash`), these scripts keep working. A bash-only trick under `#!/bin/sh` would
silently break there.

## The first line: `#!/bin/sh` (the "shebang")

The kernel, when told to run a file, reads its first line. If it starts with `#!` followed by a
program path, the kernel runs **that program with the file as its input**:

```
#!/bin/sh          →  "run me with the program at /bin/sh"
```

Without it, the system would try to execute the text directly and fail. `#` starts a *comment*
for the shell, so the shell itself ignores that line when it starts reading.

## The scripts, line by line

### 1. `docker/healthcheck.sh`

```sh
#!/bin/sh                                          # (1) run me with /bin/sh
# Health probe for the aggregator web runtime...   # (2) comments — ignored by the shell
set -eu                                            # (3) safety flags

php -r '                                           # (4) run PHP code from the command line
    $ctx = stream_context_create(["http" => ["ignore_errors" => true]]);
    @file_get_contents("http://localhost/health", false, $ctx);
    exit(str_starts_with($http_response_header[0] ?? "", "HTTP/1.1 200") ? 0 : 1);
'                                                  # (5) end of the PHP one-liner
```

**(1) Shebang** — see above.

**(2) Comments** — everything after `#` on a line is for humans; the shell skips it.

**(3) `set -eu`** — two switches:

- `-e` (errexit): if **any** command in the script fails (returns a non-zero exit code), the
  script stops immediately. No limping forward after a failure.
- `-u` (nounset): using a variable that was never defined is an **error**, not an empty string —
  catches typos like `$HTTP_HEADER` vs `$http_response_header`.

**(4) `php -r 'code'`** — run a snippet of PHP directly, without a `.php` file. Why PHP instead
of curl? The container image has PHP but not necessarily curl — we use what's guaranteed.

The PHP snippet itself:

- `stream_context_create(["http" => ["ignore_errors" => true]])` — by default
  `file_get_contents` on a URL **fails** (warning + `false`) when the server answers 404/500/503.
  `ignore_errors` tells it: "even on error status, give me the body".
- `@file_get_contents(...)` — the `@` silences the warning for a *completely* failed request
  (connection refused), so container logs stay clean; the real signal comes next.
- `$http_response_header` — a PHP built-in variable that gets populated after any
  http-wrapper request; its first element is the raw status line, e.g. `HTTP/1.1 200 OK`.
- `?? ""` — null-coalescing: if the header list is empty (request never went out), use `""`.
- `str_starts_with(...)` — does the status line start with `HTTP/1.1 200`? (Note: FrankenPHP
  answers HTTP/1.1 here, so that's the exact prefix to match.)
- `exit(0)` / `exit(1)` — **exit codes**. `0` = success/healthy, non-zero = failure/unhealthy.
  Docker reads this: exit 0 → `healthy`, exit 1 → `unhealthy`.

### 2. `docker/ingestion-entrypoint.sh` (the outbox relay)

```sh
#!/bin/sh                                                                # (1) shebang
set -eu                                                                 # (2) fail fast

php /app/bin/console doctrine:migrations:migrate \                      # (3) apply DB migrations
    --no-interaction --allow-no-migration

exec php /app/bin/console ingestion:relay -vv                           # (4) become the relay
```

**(3) Migrate on boot.** `php /app/bin/console` runs the Symfony console — `bin/console` is a
PHP script that reads the first argument as a *command name* (`doctrine:migrations:migrate`) and
the rest as flags:

- `--no-interaction` — never ask "are you sure?"; just do it (there's no human in a container).
- `--allow-no-migration` — if there is nothing to migrate, succeed anyway instead of failing
  (otherwise `set -e` would kill the script on every fresh start).

**(4) `exec php ... ingestion:relay -vv`** — the heart of the entrypoint pattern:

- `ingestion:relay` is our long-running command (claims outbox rows → publishes to RabbitMQ,
  forever); `-vv` = very-verbose logs.
- `exec` **replaces** the shell with this program — the script's process *becomes* the relay.
  Why: the relay must be the container's main process so `docker stop`'s SIGTERM reaches it and
  the container's lifetime = the relay's lifetime. (Full story in
  `runtime-supervision-explainer.md` Q2.)

### 3. `docker/worker-entrypoint.sh` (the messenger consumer)

```sh
#!/bin/sh                                          # (1) shebang
set -eu                                            # (2) fail fast

php /app/bin/console doctrine:migrations:migrate \ # (3) migrate (same as above)
    --no-interaction --allow-no-migration

TRANSPORT="${1:-ingestion}"                        # (4) first argument, with a default
shift 2>/dev/null || true                          # (5) drop it from the argument list

exec php /app/bin/console messenger:consume \      # (6) become the consumer
    "$TRANSPORT" "$@" -vv
```

**(4) `TRANSPORT="${1:-ingestion}"`** — script **arguments**. When you run
`worker-entrypoint.sh ingestion --time-limit=3600`, the shell fills automatic variables:

- `$1` = first argument (`ingestion`), `$2` = second (`--time-limit=3600`), and so on.
- `${var:-default}` means "use `var` if it's set and non-empty, otherwise use `default`". So
  `TRANSPORT` becomes the given transport name, or `ingestion` when none was passed — the script
  becomes reusable for other queues.

**(5) `shift 2>/dev/null || true`** — three concepts combined. It's the most defensive line in
the script; let's unpack each piece, then why they're chained.

- **`shift`** — removes `$1` and renumbers the rest: the old `$2` becomes `$1`, the old `$3`
  becomes `$2`, and so on. We've already saved the transport name into `TRANSPORT`, so we shift
  it out of the way — after this line, `$@` contains only the flags for `messenger:consume`.

  Why can `shift` fail? Try shifting when there are **zero arguments**: POSIX `sh` treats it as
  an error — it prints a message to the error stream and exits with a non-zero code. In our
  compose setup `$1` (`ingestion`) always exists, so this never actually happens — but the script
  is written to survive being called with no arguments at all (the `TRANSPORT="${1:-ingestion}"`
  default exists for the same reason).

- **`2>/dev/null`** — **redirection** of the *error stream*. Every program writes to two
  channels: `1` (stdout — normal output) and `2` (stderr — error messages). `2>/dev/null` sends
  stderr into `/dev/null`, a special file that discards everything ("the black hole"). So even in
  that zero-argument edge case, the error message disappears — the container logs stay clean.

  It's written *between* the command and `||` because redirection belongs to the command on the
  left.

- **`|| true`** — "or: run `true`". `A || B` means "run B only if A *failed*". `true` is a tiny
  built-in that does nothing and always succeeds. So the whole line becomes: "try to shift; if it
  fails, swallow the error and pretend everything is fine".

  Why pretend? Because of `set -e` (line 2): without `|| true`, a failing `shift` would make the
  whole script exit immediately — the entrypoint would die because of a non-existent edge case,
  and Docker would restart-loop the container. The `|| true` says: "this particular failure is
  not fatal".

**All together, read left to right:** `shift` (do the shifting) `2>/dev/null` (quietly) `|| true`
(and even if it errors, don't let `set -e` kill the script). The line exists purely for the
"script called with zero arguments" edge case; in practice, with compose always passing
`ingestion`, it's a no-op.

**(6) `exec ... messenger:consume "$TRANSPORT" "$@" -vv`**

- `"$TRANSPORT"` — the queue name we saved in step (4).
- `"$@"` — **all remaining arguments**, each quoted individually. After the shift it holds the
  flags from compose: `--time-limit=3600 --memory-limit=96M`. The quotes matter: each argument
  stays one piece even if it contained spaces.
- `-vv` — very-verbose output.
- `exec` — same replacement trick as the relay: the consumer becomes the main process, receives
  SIGTERM on stop, and its exit = the container's exit.

## Concept glossary (what these lines exercise)

| Concept | Meaning |
|---|---|
| **exit code** | every command ends with a number: `0` = success, anything else = failure. `set -e` and Docker's healthcheck both read it. |
| **positional parameters** | `$1`, `$2`, … = the arguments the script was called with; `$@` = all of them; `"$@"` = all of them, safely quoted. |
| **`${var:-default}`** | use the variable, or the default when unset/empty. |
| **`shift`** | remove `$1`, renumber the rest. |
| **redirection `2>/dev/null`** | send a stream somewhere else. Streams: `0` stdin, `1` stdout, `2` stderr; `/dev/null` discards. |
| **`\|\|`** | "or": run the right side only if the left side failed. `A \|\| true` = "try A; even if it fails, keep going" — the standard way to opt one command out of `set -e`. |
| **`exec`** | replace the shell process with a program — no child, same PID; the program becomes the main process. |
| **signals (SIGTERM)** | see the dedicated section below — "Signals: SIGTERM vs SIGKILL (and the rest)". |

## Signals: SIGTERM vs SIGKILL (and the rest)

### What a signal is

A signal is an **asynchronous, numbered notification** the operating system sends to a process:
"please stop", "die now", "a child exited". A process can *handle* most signals (register its own
cleanup logic) or take the *default action* — which for most signals is: terminate. You can see
the full numbered list with `kill -l`. Signals are how containers, terminals, and supervisors
talk to their processes — there is no other channel.

> ⚠️ **PHP only sees signals if the `pcntl` extension is loaded.** It is a CLI-only extension and
> is not always compiled in. Symfony guards every registration with `function_exists('pcntl_…')`
> and silently runs without handlers when it's missing — SIGTERM then takes its default action:
> an instant kill (the SIGKILL story, not the SIGTERM story). Our image installs it explicitly
> (`install-php-extensions … pcntl` in the app Dockerfile); verified live: sending SIGTERM to the
> worker logs "Stopping worker." and the container exits 0.

### The stop pair: SIGTERM (15) and SIGKILL (9)

**SIGTERM (15) — the polite one, catchable.**

- "Please terminate." The process receives it as an event and may clean up first: finish the
  in-flight message, commit/ack, close connections, flush logs, then exit **0**.
- This is what `docker stop` sends **first**.
- In our stack: `exec` made `messenger:consume` the main process, so SIGTERM lands directly on
  it. Symfony's console handles it: the consumer stops pulling new messages, **finishes and acks
  the current one**, then exits — the graceful drain described in
  `docs/runtime-supervision-explainer.md` Q2.

**SIGKILL (9) — the violent one, not catchable.**

- "Die now." The **kernel** removes the process immediately. No handler runs, no cleanup, no
  chance to ack — the process cannot even refuse.
- Docker escalates to SIGKILL after the grace period (see the sequence below).
- Consequence for us: an unacked broker message is simply redelivered later (safe by design, but
  wasteful churn; worst case it re-kills repeatedly).

The rule of thumb: **a graceful shutdown is always a SIGTERM story; SIGKILL is the failure of
that story.**

### The `docker stop` sequence, with timing

```
docker stop <container>
  └─ sends SIGTERM to the container's main process (PID 1)
  └─ waits up to 10 seconds            (configurable: docker stop -t 30)
  └─ if the process is still alive → sends SIGKILL
```

`docker restart` is simply `stop` (same sequence) + `start`. Note the *self-exits* of our worker
— the hourly `--time-limit` or the 96M memory ceiling — are **not** signals at all: the consumer
decides to exit on its own, with code 0, and the restart policy takes over.

### Reading how a container died: exit codes

A process killed by a signal reports the code **128 + signal number**:

```bash
docker inspect hotels-aggregator-pet-project-aggregator-worker-1 --format '{{.State.ExitCode}} {{.RestartCount}}'
```

| Exit code | Meaning | Diagnosis |
|---|---|---|
| `0` | clean self-exit | the normal hourly/96M recycle, or a graceful SIGTERM shutdown |
| `143` | 128+15 — killed by SIGTERM | Docker asked it to stop; likely a `docker stop` that it *didn't* handle gracefully in time… or a graceful shutdown that reported the default SIGTERM exit |
| `137` | 128+9 — killed by SIGKILL | it ignored/handled SIGTERM for too long and the 10s grace ran out — look for a hang |
| `1` | the process exited with error | real failure — read the logs |

### The other signals you'll meet

| Signal | Number | Default action | Notes |
|---|---|---|---|
| SIGINT | 2 | terminate | Ctrl+C in a terminal; what interactive `docker compose run` sends when you press Ctrl+C |
| SIGQUIT | 3 | terminate + core dump | rarely used, "quit harder than INT" |
| SIGHUP | 1 | terminate | "hangup" (terminal closed); convention among daemons: *reload your config* instead of dying |
| SIGPIPE | 13 | terminate | you wrote into a closed pipe (e.g. `head` closed early) |
| SIGCHLD | 17 | ignored by default | a child process exited — the notification behind PID 1's "reap your children" duty |
| SIGSTOP / SIGCONT | 19 / 18 | pause / resume | uncatchable; used by job control and debuggers |

### Why this matters in our entrypoints

- **`exec` + PID 1** (worker-entrypoint line 6, ingestion-entrypoint line 4) is exactly what
  makes SIGTERM reach the consumer/relay instead of a passive shell — no exec, no graceful stop.
- The **graceful exits** (hourly recycle, 96M ceiling) are self-exits with code 0 — the restart
  policy reacts to the exit, not to a signal.
- When you diagnose `Restarting (1)` or a dead worker: `ExitCode` 137 says "hung and got killed",
  143 says "was told to stop", 1 says "it failed on its own".
