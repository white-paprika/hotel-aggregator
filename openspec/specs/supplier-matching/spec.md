# supplier-matching Specification

## Purpose
Deterministic identity mapping from supplier hotels and room types to canonical records, with provenance metadata and a seam for future fuzzy matching.

## Requirements

### Requirement: Deterministic hotel matching
A supplier hotel SHALL be matched to its canonical record by a deterministic lookup over the provenance bridge; no fuzzy matching SHALL run on the hot path in v1.

#### Scenario: Known supplier hotel resolves
- **WHEN** a supplier hotel is looked up after its ingestion
- **THEN** the matcher returns the canonical hotel id recorded on its link row

#### Scenario: Unknown supplier hotel
- **WHEN** a supplier hotel has no link row
- **THEN** the matcher returns no canonical id

### Requirement: Declared room-type vocabulary
A supplier room type SHALL be matched via the vocabulary declared by the supplier and persisted at onboarding; an undeclared room type SHALL be a terminal failure, never a guess.

#### Scenario: Declared type resolves
- **WHEN** a supplier room-type name exists in the persisted vocabulary
- **THEN** the matcher returns its canonical room-type id

#### Scenario: Undeclared type is terminal
- **WHEN** a supplier room-type name is not in the vocabulary
- **THEN** the write ends as a terminal failure naming the unknown room type

### Requirement: Provenance metadata on hotel links
Each hotel link SHALL carry the match method, a confidence score, and a lock flag so provenance is auditable and future fuzzy matches can be reviewed.

#### Scenario: Deterministic link metadata
- **WHEN** a hotel is matched deterministically
- **THEN** its link row records the method, a confidence score of 1.00, and an unlocked state
