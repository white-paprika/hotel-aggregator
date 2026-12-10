# Load-Test Readiness Plan

> What must be true about the system's *shape* before we can load-test it
> honestly — the fixes, the harness, the scenarios, and the acceptance
> criteria. Written after the Phase B implementation (2026-12-02), when the
> tiered-storage machinery exists but several operational edges and all of
> the instrumentation do not.
>
> Status: **plan; the readiness fixes and harness are still not implemented**
> (verified 2026-12-10: R1 lock TTL is still 3600s with no SIGTERM release,
> R2 sim test DBs not split, R3 no dev cache script, R4 cadence hardcoded,
> H1 pull stats absent). Work since writing (2026-12-08/09) landed *other*
> plans' hardening — relay claim/lease guards, batch 100, outbox purge, retry
> window, pull batching — see `pull-optimization-plan.md` and
> `relay-critical-review.md`. Readiness fixes (R1–R4) are cheap and should
> land before any serious run — they are exactly the things that would
> corrupt load-test results today.

---

## 1. Scope and the boundary

**In scope for the first load-test round:** the ingestion side — pulls from
all four suppliers → normalized events → relay → RabbitMQ → canonical writes,
plus the Phase B tiered-storage machinery (blob PUTs, GC, the read path) and
the transport-divergence behaviors (buffered vs streamed, truncation).

**Out of scope (explicit):** search (`GET /hotels`, cache, indexes) — that is
build-plan Phase 3 and does not exist yet; booking (Phase 5). The load-test
target is ingestion-only until Phase 3 ships.

**Open decision:** whether "load-test all the stuff" should wait for Phase 3
(search is the natural hot-path target) or proceed ingestion-side now. The
plan assumes *ingestion now*; revisit when Phase 3 lands.

---

## 2. Readiness fixes (must-do — these corrupt results today)

### R1 — Pull lock: kill no longer blocks the next window for an hour

Today `PULL_LOCK_TTL_SECONDS = 3600` (`IngestionPullCommand`). A killed pull
(container restart mid-pull, OOM) leaves the lock in Redis and every
subsequent run answers "A pull for X is already running" until the TTL
expires. This happened twice during Phase B development.

Fix (pick one or both):
- **Shorten the TTL** to a few minutes (a legit pull run is seconds-to-minutes;
  a 5-minute TTL is a safe upper bound).
- **Release on SIGTERM**: install a signal handler in the command (pcntl is
  already in the image) so graceful container stops run `finally`.

Acceptance: kill a mid-pull worker; the next run succeeds within TTL (no
manual `DEL pull:*`).

### R2 — Test/dev state separation for the sims

The sims' E2E suites run against the same databases the live dev sims serve.
During Phase B, the supplier4 E2E suite re-seeded the live catalog down to 30
hotels mid-day, silently invalidating "live" observations.

Fix: give the sim tests their own database (`supplierN_test`, created in
`postgres/init`) and make `SimCase` resolve it (e.g. `DATABASE_URL` override
in the test env), the same way the app's functional suite uses `app_test`.

Acceptance: a full sim E2E run leaves `SELECT COUNT(*)` in every supplier DB
unchanged.

### R3 — Dev cache ergonomics

Code changes to constructor signatures produced mystifying `TypeError`s until
`rm -rf var/cache/prod` + `cache:warmup` ran (hit twice on Phase B day).

Fix: a dev-only entrypoint (or a documented one-liner script, e.g.
`app/docker/dev-cache-clear.sh`) that clears/warms `var/cache/prod` on
container start when `APP_ENV=prod` and a dev flag is set. Document in the
run guide.

Acceptance: `docker compose restart aggregator-worker` after a signature
change yields working commands without manual cache surgery.

### R4 — Dev cadence relaxation knob

Contract-faithful cadences make full re-ingestion take hours: s2 = 1 pull /
10 min, s3 = 1 page / 60 s. A fresh-catalog load test would spend most of its
time asleep.

Fix: an env-driven dev override on BOTH sides, defaulting to the contract:
- sims: scale their rate-limit buckets from an env var (e.g.
  `SIM_CADENCE_SCALE=60` → 60× faster) — admin state must report the active
  cadence so results stay attributable;
- app: `rate_limiter.yaml` policies already read env-friendly config; scale
  the intervals the same way.

Acceptance: a full s3 re-ingestion of 5000 hotels completes in minutes in dev
mode, and the default (contract) cadence is unchanged.

---

## 3. Harness & instrumentation

### H1 — Pull stats (`-v`)

`ingestion:pull -v` should print one summary line per run: duration, pages
(sub-pages), rows ingested, bytes streamed, peak memory
(`memory_get_peak_usage`), tiered/inline counts. Turns a load run into data.

### H2 — Live-sim transport tests

The S4 adapter is unit-tested against MockResponses; the real-stream behaviors
(chunked walk, byte-capped pages, truncation) are verified only manually. Add
a functional test class that runs against the real `supplier4-sim` over HTTP
(skipped when unreachable, like the sims' E2E gate), covering: full-catalog
walk terminates; a truncated stream fails loudly; sub-page cursors resume.

### H3 — Load driver + summary script

A small script (shell or a Symfony command `ingestion:load-check`) that:
seeds each supplier at the chosen scale, runs pulls at the (relaxed) cadence,
collects H1 stats, and prints a table: per-supplier throughput (rows/s),
pull wall-clock, peak memory, relay lag (outbox backlog before/after), GC
duration. Keep it dependency-free; k6 can come later when there's an HTTP
hot path to hit.

### H4 — Fixture scale decisions (per supplier)

| Supplier | Load scale | Notes |
|---|---|---|
| s1 | 1M hotels | fixture batching exists; measure seed wall-clock |
| s2 | 50k | full-dump pull, stream parse, chunking at 1000/page |
| s3 | 50k | scroll walk, cursor persistence per page |
| s4 | 2k hotels = 200 rich ≈ 1.6 GiB media | tiering PUT throughput, sub-page memory profile; a 10k-hotel seed is ~8 GiB of DB — run only if disk allows |

---

## 4. Load-test scenarios (first round)

- **L1 — S1 bulk**: 1M seed → pull; assert page transactions stay bounded,
  relay keeps up, no OOM (256M limit), cursor advances monotonically.
- **L2 — S2 full dump**: single pull of 50k; measure stream-parse wall-clock
  and memory; assert chunked pages under the bind ceiling.
- **L3 — S3 scroll**: cadence-bound walk; assert cursor persistence survives
  a mid-walk kill (R1) and resumes without loss or duplicates (inbox dedupe).
- **L4 — S4 tiered**: 200 rich records; assert write-ahead ordering under
  volume (no dangling refs), sub-page peak memory ≤ budget×~2 + transients,
  GC duration and orphan counts after induced crashes.
- **L5 — Concurrency**: 3 workers consuming the canonical queue at volume;
  re-verify inbox dedupe + LWW upsert race-safety (already verified at small
  scale — prove it holds at load).
- **L6 — Failure injection under load**: truncation mid-pull, `mode:down`
  mid-walk, sim 429s — assert every failure is loud and every resume is
  correct (the divergence/truncation semantics from Phase B).

---

## 5. Acceptance criteria (what "passing" means)

1. No OOM at the tightened 256M app limit across L1–L4.
2. A killed pull resumes within R1's TTL with zero manual intervention and
   zero data loss/duplication beyond the documented overlap.
3. Every induced failure (L6) produces the documented loud outcome — never a
   silently partial pull.
4. Relay backlog returns to zero after each run (throughput ≥ ingest rate).
5. GC stays linear-ish in object count and never deletes a referenced blob.
6. All numbers recorded by H1/H3 land in the run log for later regression
   comparison.

---

## 6. Follow-ups (unchanged from Phase B docs)

S4 booking endpoints; quarantine reconciliation; lock-TTL/scheduler story
(partially resolved by R1); search API (Phase 3).

---

## 7. Order of work

1. R1 + R2 + R3 (small, operational) — one session.
2. R4 + H1 + H2 (cadence knob, stats, live-sim tests) — one session.
3. H4 + L1/L2 (bulk suppliers) — first real numbers.
4. L3 + L6 (resume/kill/failure semantics) — the correctness-under-stress
   round.
5. L4 + L5 (tiered storage + concurrency) — the Phase B-specific round.
6. H3 summary script last, once the stats format settles.
