# EventBite — Offline Gate Scanning

Status: **Implemented.** Offline mode lets authorized event staff keep scanning tickets
when venue connectivity drops. Every offline admission is **PROVISIONAL** until the
device syncs; the server remains the sole authority on confirmed admissions.

This implements the design approved in `docs/eventbite-offline-scanning-security.md` §2.

---

## Architecture

```
Scanner device (browser)                     EventBite server
─────────────────────────                     ─────────────────────────
GET /api/v1/events/{event}/offline-data
  ← signed manifest (token SHA-256 hashes only,
    event metadata, staff permissions, version,
    issued_at / expires_at, HMAC-SHA256 signature)
IndexedDB (AES-GCM-256, non-extractable key)
  ├── manifests   — encrypted manifest per event
  ├── scans       — provisional scan queue
  └── meta        — device key + device_id

Offline scan: SHA-256(QR token) → manifest lookup
  → PROVISIONAL ADMIT / DUPLICATE / REJECT  (never "ADMIT")

POST /api/v1/offline/sync  {event_id, device_id,
                            manifest_version, scans:[{client_scan_id,
                            token_hash, scanned_at}]}
  ← per-scan reconciliation: applied | replayed | conflict | rejected | error
GET /api/v1/offline/status ← queue totals for the signed-in worker
```

### Key security properties

- **Hashes, never tokens.** The manifest and sync payload carry SHA-256 hex of ticket
  tokens. Raw `tok_...` values are never transmitted or persisted by the offline pipeline.
- **No payment data / contact PII** in the manifest — only what a ticket checker sees
  at the gate (name, ticket code, order number, party size).
- **Signed manifest.** HMAC-SHA256 over the canonical JSON (`OfflineTicketValidator::signManifest`).
- **Bounded validity.** `expires_at` = event end + 4h grace, or 12h when unknown.
- **Encrypted at rest.** Manifest contents are AES-GCM-256 encrypted in IndexedDB with a
  non-extractable device key (Web Crypto API).
- **Idempotent sync.** `client_scan_id` (device UUID) dedupes replays both in the
  `offline_scan_queue` table and via `check_in_request_id` inside
  `TicketVerificationService`.
- **Never weaker than online.** Sync re-runs the full admission sequence
  (`TicketVerificationService::verifyTicketByHash`): identity, revocation, payment
  state, prior admission, restrictions — under row locking.
- **Conflicts are surfaced, not silent.** `offline_duplicate_conflict` and
  `offline_revocation_conflict` are written to `security_audit_logs` and the queue row.

### Known limitations (by design — disclose to staff)

- A ticket **revoked after manifest issuance** can still be provisionally admitted on a
  disconnected device until sync. Detected and flagged as `offline_revocation_conflict`.
- **Cross-device duplicates** cannot be prevented while both devices are offline; the
  second device to sync gets `offline_duplicate_conflict`.
- Local duplicate detection covers **same-device replays only**.
- **Manual typed-code entry is unsupported offline** (codes aren't token hashes and
  require supervisor authority online).

---

## API

### `GET /api/v1/events/{event}/offline-data`

Auth: session (`auth` + `active`) + active worker assignment + `scan_qr_tickets`
permission (event hosts/managers bypass the staff-role check).

Response:

```json
{
  "unchanged": false,
  "version": "om-…",
  "issued_at": "…", "expires_at": "…",
  "manifest": "{canonical JSON}",
  "signature": "<hmac-sha256 hex>",
  "signature_algorithm": "HMAC-SHA256",
  "ticket_count": 128,
  "disclaimer": "Offline admissions are PROVISIONAL until synced…"
}
```

Pass `?known_version=<version>` to receive `{ "unchanged": true }` when the dataset
has not changed (any admission, revocation or order update bumps the version).

Manifest shape: `{kind, version, issued_at, expires_at, event{…expected_attendance,
admitted_count}, staff{…}, tickets:[{order_id, order_number, ticket_code,
customer_name, token_sha256, status, party_size, ticket_summary, revoked, admitted,
admitted_at, eligible}]}`.

### `POST /api/v1/offline/sync`

```json
{
  "event_id": "…", "device_id": "…", "manifest_version": "om-…",
  "scans": [{"client_scan_id": "uuid", "token_hash": "<64 hex>", "scanned_at": "ISO-8601"}]
}
```

Max 500 scans per batch. Per-scan statuses:

| status      | meaning                                             |
|-------------|-----------------------------------------------------|
| `applied`   | admission confirmed and recorded                    |
| `replayed`  | already reconciled (idempotent retry)               |
| `conflict`  | ticket already admitted elsewhere → `offline_duplicate_conflict` |
| `rejected`  | invalid/revoked/ineligible → `offline_revocation_conflict` when applicable |
| `error`     | malformed payload or transient failure; stays queued with backoff |

Response includes `stale_manifest` / `recommend_manifest_refresh` when the device's
manifest version no longer matches the dataset — informational only; reconciliation
always uses current server state.

### `GET /api/v1/offline/status?event_id=…`

Queue totals (`pending`, `applied`, `replayed`, `conflicts`, `rejected`, `errors`,
`by_status`, `last_synced_at`) for the authenticated worker's own scans.

---

## Client integration

Files:

- `resources/js/offline-storage.js` — IndexedDB wrapper + AES-GCM envelope encryption.
- `resources/js/offline-scanner.js` — `OfflineScanner` class: manifest download,
  local validation, scan queueing, sync with exponential backoff, connectivity watch.
- `public/offline-sw.js` — service worker (app-shell cache; **never** caches `/api/*`
  or non-GET requests).

Minimal wiring on the worker terminal page:

```html
<script type="module">
  import { offlineScanner } from '/js/offline-scanner.js';   // or bundle via Vite
  await offlineScanner.registerServiceWorker();
  offlineScanner.watchConnectivity((s) => renderOfflineBanner(s));
  await offlineScanner.downloadManifest(eventId);            // while online

  // On each QR scan:
  const verdict = await offlineScanner.handleScan(eventId, qrPayload);
  if (verdict.mode === 'online-required') {
    // fall back to the existing POST /worker/events/{event}/scan flow
  } else {
    // verdict.provisional === true → render "PROVISIONAL — PENDING SERVER CONFIRMATION"
  }
</script>
```

UI requirements (per security doc §2.4): offline results must be visually distinct
from `✓ ADMIT`, a persistent offline banner must be shown to all staff, and supervisors
must see the provisional/conflict warnings.

---

## Server-side pieces

| Piece | Path |
|---|---|
| Manifest builder/evaluator | `app/Services/Offline/OfflineTicketValidator.php` |
| Sync reconciliation | `app/Services/Offline/OfflineSyncService.php` |
| Hash-based admission | `TicketVerificationService::verifyTicketByHash()` |
| Queue ledger | `app/Models/OfflineScanQueue.php` + `offline_scan_queue` table |
| Controllers | `app/Http/Controllers/Api/OfflineDataController.php`, `OfflineSyncController.php` |
| Routes | `routes/web.php` → `api/v1` group (`api.offline.*`) |

Optional config: `services.offline.manifest_key` overrides the derived HMAC key
(default: `hash('sha256', 'eventbite-offline-manifest:' . app.key)`).

---

## Tests

`tests/Feature/OfflineScanningTest.php` covers: auth/permission gates, manifest
contents (hashes only, no raw tokens or payment PII), version stability +
`known_version` short-circuit, revoked/admitted flagging, sync apply/replay/
duplicate-conflict/revocation-conflict, malformed payload handling, status endpoint,
and validator/backoff/signature unit behavior.

Run: `php artisan test --filter=OfflineScanningTest`
