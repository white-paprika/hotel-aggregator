# Design

## Context

The system already implements the behavior these specs describe: Phases 1, 2 and B plus the pull/relay hardening are committed and reviewed (`docs/tmp/ingestion-deep-review.md`, 2026-12-08). This change introduces no code — it backfills the specification layer. See `proposal.md` for motivation.

## Goals / Non-Goals

**Goals:**

- Baseline `openspec/specs/` with the as-built behavior contract, so future changes (Phase 3+) can work as deltas against a truthful starting point.
- Keep the baseline verifiable: every requirement grounded in current code and covered by at least one scenario.

**Non-Goals:**

- No code, schema, or configuration changes.
- No retro-archive of past phases (Phases 1/2/B remain documented in `docs/` and git history).
- No specs for unbuilt work — search, gateway/offers, and the booking SAGA deliberately stay out; their changes will add their own deltas.

## Decisions

- **Four capabilities** — `catalog-ingestion`, `canonical-store`, `supplier-matching`, `health` — mirror the implemented seams: the pull/relay pipeline, the golden-record store, the matching ports (`HotelMatcher` / `RoomTypeMatcher`), and the health surface. Alternatives considered: one catch-all "aggregator" spec (rejected — too broad, would be rewritten the moment Phase 3 lands) and per-supplier specs (rejected — the behavior is one pipeline; suppliers differ in adapters, not in the contract shape).
- **Relay behavior lives under `catalog-ingestion`** because the relay is the ingestion pipeline's transport stage, not a separate system concern; it can be split out later if it gains independent requirements.
- **Specs state observable behavior, not internals** — class names and transport choices appear only where they define behavior (message-id dedupe, at-least-once semantics). Implementation details stay in `docs/`.

## Risks / Trade-offs

- [Baseline drift: code changes without a spec update] → Mitigation: every future behavioral change flows through a change with spec deltas; `openspec validate` gates the pipeline.
- [Baseline inaccuracies: a requirement misread from code] → Mitigation: requirements were written from the 2026-12-08 deep review and direct code inspection of the writer, relay, contract gate, matchers, and health registry.
- [Specs overlap with `docs/aggregator-requirements.md`] → Intended: the requirements doc stays the narrative source (FR/NFR traceability); specs are the machine-checked per-capability contract.
