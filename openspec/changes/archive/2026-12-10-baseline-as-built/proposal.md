# Proposal

## Why

OpenSpec was adopted after Phases 1, 2 and B were already built. The repo has rich narrative docs (`docs/`), but no machine-checkable specification of the behavior that exists today. This change seeds `openspec/specs/` with a baseline of the **as-built** system so that every future change (starting with Phase 3 — search) evolves specs as deltas against a truthful starting point.

## What Changes

- Adds four new capability specs describing behavior that is already implemented and verified:
  - `catalog-ingestion` — pulls from the four suppliers, contract gate + quarantine, snapshot tiering decision, atomic outbox write, outbox→AMQP relay, retention sweeps.
  - `canonical-store` — golden record + provenance bridge, LWW writes with inbox dedupe, terminal-failure records, tiered blob storage + GC + readback.
  - `supplier-matching` — deterministic v1 hotel matching and the declared room-type vocabulary.
  - `health` — role-filtered probes and the `/health` HTTP surface.
- No code changes, no API changes, no dependency changes.
- Deliberately **excluded** (they belong to their future changes, not this baseline): search (`GET /hotels`, cache, indexes — Phase 3), gateway/offers, booking SAGA (Phase 5).

## Capabilities

### New Capabilities

- `catalog-ingestion`: pulling the four supplier catalogs through the contract gate into the outbox, and relaying the outbox to RabbitMQ.
- `canonical-store`: the canonical golden record + provenance bridge, deduplicated LWW writes, failure records, and tiered blob storage.
- `supplier-matching`: deterministic supplier→canonical identity mapping for hotels and room types.
- `health`: runtime health probes and the `/health` HTTP endpoint.

### Modified Capabilities

None — no existing specs.

## Impact

- `openspec/specs/` — four new spec files (the only new files).
- No runtime, schema, or config impact. Source-of-truth references: `docs/aggregator-requirements.md` (FR-4/FR-6 + canonical model + applicable NFRs), `docs/suppliers.md`, `docs/tmp/raw-payload-policy-and-tiering-plan.md`, `docs/tmp/outbox-relay-publish-ordering.md`, `docs/tmp/pull-optimization-plan.md`, `docs/decision-log.md` (2026-11-22 → 2026-12-08).
