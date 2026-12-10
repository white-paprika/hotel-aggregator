# docs/tmp — temporary & archived documents

Plans, reviews, and historical records of completed (or pending) work. Permanent,
living documentation lives one level up in `docs/`; this folder is the garage.

## What belongs here

- Implementation plans for finished phases (Phase 1/2/B, pull optimization, tiering).
- Critical reviews of specific subsystems (adapters, relay, the whole pipeline).
- Proposals that are partially executed (`rabbitmq-and-db-split-plan.md` — broker axis
  done, DB split open) or pending (`load-test-readiness-plan.md` — R1–R4 still open).
- Narrative/troubleshooting records (`phaseB-implementation.md`).

## Rules of thumb

- Move a doc here once its plan/review purpose is exhausted (implemented or superseded);
  keep the *decisions* in `../decision-log.md` and the *contracts* in the permanent docs.
- Delete from here when the content is fully superseded (its unique insight recorded
  elsewhere) — files here are candidates for GC, not for editing.
- If a doc here is still needed for active work, link to it from `../build-plan.md` or
  the decision log rather than moving it back.
