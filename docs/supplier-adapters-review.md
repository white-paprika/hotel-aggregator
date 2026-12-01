# Supplier Adapters Review

> Critical review of `Supplier1JsonlAdapter` (and its siblings where findings apply).
> Scope: readability, optimization, security. Findings are severity-tagged; nothing
> is decided here — this is the raw material for the implementation decision.

**Reviewed files**

- `app/src/IngestionFeature/Infrastructure/Adapter/Supplier1JsonlAdapter.php` (focus)
- `app/src/IngestionFeature/Infrastructure/Adapter/Supplier2XmlAdapter.php` (shared findings)
- `app/src/IngestionFeature/Infrastructure/Adapter/Supplier3ScrollAdapter.php` (shared findings)
- `app/src/IngestionFeature/Infrastructure/Adapter/AbstractPullAdapter.php`
- Downstream flow: `IngestSupplier::toEvent/toSnapshot`, `NormalizedHotel` (rawPayload path)

**Overall verdict**

Correct and defensive: cursor semantics (keyset + `−1s` overlap), per-record error
isolation, and the `asObject` boundary narrowing are all right. Nothing is
critically broken; one real security/robustness gap (S1) and a few small
readability wins.

---

## Readability

### R1 — inline FQCN instead of an import (minor, all 3 adapters)

```php
final class Supplier1JsonlAdapter extends AbstractPullAdapter implements \App\IngestionFeature\API\Service\CatalogSourceInterface
```

Noisy; S2/S3 carry the same wart. Import `CatalogSourceInterface` and write
`implements CatalogSourceInterface`.

### R2 — `parseUpdatedAt()` duplicated 3× (minor)

Identical copies in S1/S2/S3. Hoist into `AbstractPullAdapter`:

```php
protected function parseUpdatedAt(string $value, string $supplierCode): \DateTimeImmutable
```

### R3 — dense cursor arithmetic in `pull()` (minor)

```php
$next = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', (string) $nextSince, new \DateTimeZone('UTC'));
$overlap = ($next === false ? null : $next->modify('-1 second')->format('Y-m-d\TH:i:s\Z'));
```

Three concerns (parse, subtract, format, null-on-false) in one expression.
Extracting `nextOverlap(string $nextSince): ?string` would make the
`overlap === null || overlap === $since` guard read as a named invariant.

### R4 — header access is dense (cosmetic)

```php
$nextSince = $response->getHeaders()['x-next-since'][0] ?? null;
```

Works (isset semantics, no warning) but hides the "first header value" intent.
Optional: a `firstHeader(string $name): ?string` helper in the base class.

---

## Optimization

### O1 — buffered body + `explode("\n")` (by design; note only)

Fine at `PAGE_LIMIT = 1000`; `getContent()` is called twice (explode + nothing
else). For a future larger page, streamed line reading (`$client->stream()`
chunking) is the upgrade path — decision-log trigger, not a change now.

### O2 — `trim($line)` per line

Negligible allocation; also strips `\r`. Leave as is.

### O3 — the `−1s` overlap re-processes the boundary second every page

Constant write amplification: boundary rows produce duplicate events on the
queue on every page. Absorbed by the LWW gate + inbox, and it is the documented
guarantee against the shared-cutoff second — correct, no change.

---

## Security

### S1 — `rawPayload` is unbounded (the real gap; medium)

The whole supplier line (`$data`) flows into
`supplier_hotel_links.raw_payload` via `toSnapshot()` with **no size cap
anywhere**. The C4 normalization policy caps `description`/`photos`, but
`raw_payload` bypasses all caps — a misbehaving (or future real) supplier can
bloat the DB; jsonb has no practical limit here.

- Queue is safe: the event excludes `rawPayload` (verified in `toEvent`).
- DB is not: `upsertRawMany` writes the full snapshot verbatim.

Fix options:

- (a) **truncate at the normalization point** — cap `rawPayload` (e.g. 256 KiB),
  log `raw_truncated` warning, keep the row. Matches the existing cap-the-fields
  spirit; recommended.
- (b) reject the record — loses data, not recommended.

### S2 — no jsonl line-length limit (belt-and-braces)

A single huge line loads into memory fully before any S1 cap could apply. If S1
lands at ingest, an adapter-side guard (skip lines > 1 MiB with a warning) makes
the cap cheap. Depends on where S1 is implemented.

### S3 — deep JSON nesting

Already safe: `json_decode` default depth 512 rejects nesting bombs as
malformed → skipped + warned. No action.

### S4 — cursor format

`since` is passed verbatim as an HTTP query param — no injection surface. A
corrupted stored cursor produces a non-200 from the sim → `guardResponse`
throws `SupplierPullFailedException`. No action.

### S5 — `catch (\Throwable)` per record

Intentional page robustness; every skip is logged with a reason. No silent
loss. No action.

---

## Recommended action list

1. **S1** — cap `rawPayload` (truncate + warn) — the only real finding.
2. **R1 + R2** — import the interface; hoist `parseUpdatedAt` to the base class.
3. **R3** — optional: extract `nextOverlap()` for the cursor invariant.
4. **O1** — decision-log trigger only (streamed line reading when pages grow).

---

## Implementation status

| Item | Status | Notes |
|---|---|---|
| R1 (import interface) | **done** | all 3 adapters |
| R2 (`parseUpdatedAt` hoisted) | **done** | now in `AbstractPullAdapter`, signature `(string $value, string $supplierCode)` |
| R3 (`nextOverlap()` extracted) | **done** | S1 cursor arithmetic is a named invariant now |
| R4 (`firstHeader()` helper) | **done** | in `AbstractPullAdapter`, used by S1 |
| S1 (rawPayload cap) | **done (stopgap)** | 256 KiB cap in `IngestSupplier::toSnapshot`; oversized snapshots are replaced by a **valid JSON marker** `{_truncated: true, _original_bytes, _preview}` — never a broken truncated string, so the row stays consumable. Warning `raw_truncated` logged. Functional test added. |
| S2 (jsonl line-length guard) | **pending** | adapter-side skip for lines > 1 MiB — decide together with the S1 follow-up |
| O1 (streamed reading) | **pending** | decision-log trigger only |

## Open question (S1 follow-up)

The cap **loses the original snapshot** — the marker keeps the row useful but the
verbatim `raw_payload` is gone. Truncating to a cut string would be corrupt and
useless, so the stopgap stores metadata instead. To stop losing data entirely,
pick a policy later:

- tiered storage: full snapshot to object store / a separate `raw_payloads`
  table keyed by link id (large rows only);
- reject-and-refetch: oversize ⇒ terminal failure row (no silent marker), with
  a reconciliation path;
- source-side reduction: per-supplier field allowlist so raw payloads never
  exceed the cap.

Recorded as a decision-log trigger.
