# catalog-ingestion Specification

## Purpose
Pulls the four suppliers' hotel catalogs over HTTP, validates every record against the supplier contract, quarantines rejects with machine-readable reasons, and moves normalized events to the broker reliably.

## Requirements

### Requirement: Per-supplier catalog pulls
The system SHALL pull hotel catalogs from all four suppliers, each with its own delivery shape: s1 incremental jsonl pages, s2 a full streamed XML dump, s3 a scroll cursor API, and s4 incremental chunked jsonl pages.

#### Scenario: S1 incremental pull resumes
- **WHEN** an s1 pull starts with a persisted cursor
- **THEN** it requests only records newer than the cursor and follows `X-Next-Since` until the dump ends

#### Scenario: S3 scroll walk persists progress
- **WHEN** an s3 pull walks the scroll cursor page by page
- **THEN** each page's cursor is persisted so a restart resumes after the last completed page

#### Scenario: S2 dump is stream-parsed
- **WHEN** an s2 pull receives the full XML dump
- **THEN** it pull-parses the stream record by record without buffering the whole body

### Requirement: Single-flight pull per supplier
No two pulls of the same supplier SHALL run concurrently; a second pull while one is running SHALL fail without contacting the supplier.

#### Scenario: Concurrent pull rejected
- **WHEN** a pull for s2 is running and a second pull for s2 starts
- **THEN** the second pull exits non-zero reporting that a pull is already running, and issues no supplier request

### Requirement: Pull cadence honors supplier rate limits
Each pull SHALL be throttled by a per-supplier token bucket whose intervals match the supplier contract (s1 1/s, s2 1/10 min, s3 1/min, s4 1/s).

#### Scenario: Slow-cadence supplier spacing
- **WHEN** two s2 dumps are requested within the cadence window
- **THEN** the second dump cannot start before the per-supplier token bucket allows it

### Requirement: Cursor persistence fails fast
When the pull cursor cannot be persisted, the pull SHALL abort with a non-zero exit instead of continuing from the old cursor.

#### Scenario: Cursor store outage
- **WHEN** the cursor store is unavailable mid-pull
- **THEN** the pull exits non-zero and the next run resumes from the last successfully persisted cursor

### Requirement: Contract gate at the normalization point
Every normalized record SHALL be validated against its supplier contract (record bytes, description length, photo count/URL length, room count, star range, coordinate format, check-in/out times); a violating record SHALL be rejected in full — never truncated, never partially kept.

#### Scenario: Small-record supplier over the cap
- **WHEN** an s1 record exceeds the 256 KiB record cap
- **THEN** the record is rejected with a `record_too_large` reason

#### Scenario: Large-record supplier within its cap
- **WHEN** an s4 record is 8 MiB (at or below the 16 MiB cap)
- **THEN** the record passes the gate and proceeds to tiering

#### Scenario: Field invariant violation
- **WHEN** a record carries a star rating outside 1–5
- **THEN** the record is rejected with an `invalid_star_rating` reason

### Requirement: Quarantine with machine-readable reasons
A rejected record that has a supplier identity SHALL be stored in quarantine with a machine-readable reason code; page- or transport-level corruption without record identity SHALL fail the pull loudly.

#### Scenario: Identified reject quarantined
- **WHEN** a parseable but invalid record is rejected at the gate
- **THEN** the record lands in quarantine with its `RejectionReason` code

#### Scenario: Truncation is a loud failure
- **WHEN** a supplier stream is cut mid-record so no record identity exists
- **THEN** the pull fails loudly instead of silently dropping or quarantining partial data

### Requirement: Snapshot tiering is a storage policy
A record that passes the contract gate SHALL be stored inline when its snapshot is at most 256 KiB, or as a content-addressed zstd blob reference above that threshold.

#### Scenario: Oversized snapshot tiered
- **WHEN** an accepted record's snapshot exceeds 256 KiB
- **THEN** the snapshot is stored as a blob and the link row keeps a reference

#### Scenario: Small snapshot inline
- **WHEN** an accepted record's snapshot is at most 256 KiB
- **THEN** the snapshot is stored inline in the link row

### Requirement: Atomic pull write
For each accepted record, the pull SHALL write the raw snapshot and the normalized event in one database transaction, so an event never exists without its snapshot.

#### Scenario: Crash between snapshot and event
- **WHEN** the pull transaction is interrupted before commit
- **THEN** neither the snapshot nor the event persists

### Requirement: Outbox relay with lease
The resident relay SHALL move outbox rows to the broker in three phases: claim unclaimed or lease-expired rows, publish outside any transaction, and mark only rows that were actually sent or dropped as corrupt.

#### Scenario: Failed publish stays reclaimable
- **WHEN** a publish fails mid-batch
- **THEN** the unsent rows keep their lease and are reclaimed after expiry, so no event is silently lost (at-least-once)

#### Scenario: Graceful stop mid-batch
- **WHEN** the relay receives a stop signal between sends
- **THEN** rows already sent are marked, and the not-yet-attempted rows stay leased for expiry reclaim

### Requirement: Relay configuration guards
At startup the relay SHALL report a configuration violation when the lease-renewal gap can outlive the claim expiry, or when the worst-case claim footprint exceeds the claim memory budget.

#### Scenario: Lease invariant violated
- **WHEN** renewal interval plus the worst-case send time reaches the claim expiry
- **THEN** the relay logs a visible error naming the violated invariant

### Requirement: Published-row retention
A scheduled sweep SHALL delete published outbox rows older than a retention window, in auto-committed keyset batches, honoring a dry-run mode.

#### Scenario: Retention sweep
- **WHEN** the purge runs against published rows older than the window
- **THEN** it deletes only those rows and reports the count; with `--dry-run` it reports without deleting

### Requirement: Relay recycles before the memory limit
The relay process SHALL exit cleanly when its memory usage exceeds the configured limit, so the restart policy brings up a fresh process.

#### Scenario: Memory limit reached
- **WHEN** relay memory usage exceeds the configured limit between drains
- **THEN** the relay exits successfully with a recycle message instead of crashing mid-batch
