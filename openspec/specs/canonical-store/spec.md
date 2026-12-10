# canonical-store Specification

## Purpose
The canonical hotel model: one golden record per hotel built from supplier snapshots with a provenance bridge, deduplicated last-write-wins updates, failure records, and tiered snapshot storage.

## Requirements

### Requirement: Golden record and provenance bridge
The store SHALL keep canonical hotels and canonical room types linked to supplier snapshots through link rows that carry match metadata and the raw payload; each hotel link SHALL hold exactly one of an inline payload or a blob reference.

#### Scenario: Link row stores exactly one payload form
- **WHEN** a supplier hotel link is written
- **THEN** exactly one of the inline payload or the blob reference is non-null (enforced by a database check)

### Requirement: Event deduplication by message id
Each normalized event SHALL be applied at most once: a delivery whose message id was already claimed SHALL be a duplicate no-op.

#### Scenario: Redelivery after success
- **WHEN** the same event is delivered twice
- **THEN** the first delivery writes the canonical data and the second is recorded as a duplicate with no further write

### Requirement: Last-write-wins by supplier timestamp
An update for a supplier hotel that already has a canonical record SHALL replace the golden record only when the incoming supplier update is newer than the stored one; a stale delivery SHALL NOT overwrite newer canonical data.

#### Scenario: Stale update does not regress
- **WHEN** an event with an older supplier timestamp arrives after a newer one was applied
- **THEN** the canonical row keeps the newer data

### Requirement: Atomic onboarding of new hotels
A supplier hotel without a canonical record SHALL be onboarded atomically — golden record insert and link attach in one transaction — and the attach SHALL never rewrite the raw snapshot columns owned by the pull.

#### Scenario: First event creates the golden record
- **WHEN** the first event for a supplier hotel is consumed
- **THEN** a canonical hotel is created and its link row points at it in the same transaction

### Requirement: Terminal failures leave no partial writes
A terminal data problem (missing link, unknown room type, invalid data) SHALL record a failure and consume the event without leaving partially-written canonical data.

#### Scenario: Unknown room type
- **WHEN** an event references a room type not in the declared vocabulary
- **THEN** the event ends as a terminal failure with the reason recorded, and no canonical row is changed

#### Scenario: Failure record is atomic with the gate
- **WHEN** a terminal outcome is recorded
- **THEN** the inbox claim and the failure record are written as one atomic pair

### Requirement: Failure resolution compares supplier time
A successful or duplicate delivery SHALL resolve stored failures about the same supplier hotel only when those failures are about older supplier data.

#### Scenario: Success resolves older failures
- **WHEN** a success carries a supplier timestamp newer than a stored failure's timestamp
- **THEN** the older failure is resolved

#### Scenario: Newer failure survives
- **WHEN** a stored failure carries a supplier timestamp newer than the delivered event
- **THEN** the failure stays recorded

### Requirement: Tiered blobs are written ahead of the reference
Snapshots above the inline threshold SHALL be stored as zstd blobs in the object store under content-addressed keys and written before the referencing database transaction commits.

#### Scenario: Crash leaves an orphan, not a dangling reference
- **WHEN** the process crashes between the blob write and the link commit
- **THEN** an unreferenced blob may exist, but no committed link row references a missing blob

### Requirement: Blob garbage collection with grace period
A sweep SHALL delete unreferenced blobs older than a grace period, keep younger orphans, and support a dry-run that reports without deleting.

#### Scenario: Orphan beyond grace
- **WHEN** GC runs and finds an unreferenced blob older than the grace period
- **THEN** the blob is deleted and the deletion is logged

#### Scenario: Orphan within grace
- **WHEN** GC runs and finds an unreferenced blob younger than the grace period
- **THEN** the blob is kept

### Requirement: Raw snapshot readback
The stored snapshot SHALL be retrievable for any supplier hotel: inline rows return the payload directly, tiered rows resolve the blob reference, and an info mode SHALL report the pointer without fetching the body.

#### Scenario: Tiered snapshot fetch
- **WHEN** a snapshot read is requested for a tiered link row
- **THEN** the blob is fetched, decompressed, and returned

#### Scenario: Pointer-only inspection
- **WHEN** a snapshot read runs in info mode
- **THEN** only the tier pointer is printed and no blob body is fetched
