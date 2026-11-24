/**
 * EventBite Offline Scanner — client module for provisional offline gate scanning.
 *
 * Flow (see docs/offline-mode.md and docs/eventbite-offline-scanning-security.md):
 *   1. While online, downloadManifest(eventId) fetches the signed manifest from
 *      GET /api/v1/events/{event}/offline-data and stores it AES-GCM-encrypted in IndexedDB.
 *   2. handleScan(token) hashes the presented QR token with SHA-256 (Web Crypto) and
 *      matches it against the cached manifest. Offline results are PROVISIONAL ONLY —
 *      never displayed as a confirmed admission.
 *   3. Provisional scans are queued locally; syncPending() posts batches to
 *      POST /api/v1/offline/sync with exponential backoff until the server confirms.
 *   4. A service worker (/offline-sw.js) provides shell caching; it never caches
 *      API calls or scan data.
 *
 * Plain ES module — no build step required.
 */

import { offlineStorage } from './offline-storage.js';

const MANIFEST_TTL_SLACK_MS = 60 * 1000;

export class OfflineScanner {
    constructor({ storage = offlineStorage, fetchImpl = null, onStatus = null } = {}) {
        this.storage = storage;
        this.fetchImpl = fetchImpl || ((...args) => globalThis.fetch(...args));
        this.onStatus = onStatus || (() => {});
        this._manifests = new Map();   // event_id -> parsed manifest (decrypted cache)
        this._lookup = new Map();      // event_id -> Map(token_sha256 -> entry)
        this._syncTimer = null;
        this._syncing = false;
    }

    get isOnline() {
        return typeof navigator === 'undefined' || navigator.onLine !== false;
    }

    // ── Service worker registration ────────────────────────────────────────

    /** Register the offline service worker (idempotent). */
    async registerServiceWorker(swUrl = '/offline-sw.js') {
        if (!('serviceWorker' in navigator)) return null;
        const reg = await navigator.serviceWorker.register(swUrl, { scope: '/' });
        return reg;
    }

    /** Wire online/offline listeners; returns a detach function. */
    watchConnectivity() {
        const online = () => { this.onStatus({ online: true }); this.syncPending().catch(() => {}); };
        const offline = () => this.onStatus({ online: false });
        globalThis.addEventListener?.('online', online);
        globalThis.addEventListener?.('offline', offline);
        return () => {
            globalThis.removeEventListener?.('online', online);
            globalThis.removeEventListener?.('offline', offline);
        };
    }

    // ── Manifest download & caching ────────────────────────────────────────

    /**
     * Download (or refresh) the offline manifest for an event.
     * Returns { changed, version, expires_at, ticket_count }.
     */
    async downloadManifest(eventId) {
        const existing = await this.storage.getManifest(eventId);
        const knownVersion = existing?.manifest?.version || null;

        const url = `/api/v1/events/${encodeURIComponent(eventId)}/offline-data`
            + (knownVersion ? `?known_version=${encodeURIComponent(knownVersion)}` : '');
        const res = await this.fetchImpl(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
        });
        if (!res.ok) {
            const body = await res.json().catch(() => ({}));
            throw new Error(body.error || `Manifest download failed (${res.status})`);
        }
        const data = await res.json();

        if (data.unchanged) {
            return { changed: false, version: data.version, expires_at: data.expires_at, ticket_count: existing?.manifest?.tickets?.length ?? 0 };
        }

        const manifest = JSON.parse(data.manifest);
        const record = {
            event_id: eventId,
            version: data.version,
            signature: data.signature,
            issued_at: data.issued_at,
            expires_at: data.expires_at,
            fetched_at: new Date().toISOString(),
            // Encrypted at rest: ticket names/codes are PII-adjacent gate data.
            manifest: await this.storage.encryptJSON(manifest),
        };
        await this.storage.saveManifest(record);
        this._manifests.delete(eventId);
        this._lookup.delete(eventId);

        return { changed: true, version: data.version, expires_at: data.expires_at, ticket_count: manifest.tickets?.length ?? 0 };
    }

    async _loadManifest(eventId) {
        if (this._manifests.has(eventId)) return this._manifests.get(eventId);
        const record = await this.storage.getManifest(eventId);
        if (!record) return null;
        const manifest = await this.storage.decryptJSON(record.manifest);
        this._manifests.set(eventId, manifest);
        return manifest;
    }

    async _ticketLookup(eventId) {
        if (this._lookup.has(eventId)) return this._lookup.get(eventId);
        const manifest = await this._loadManifest(eventId);
        const map = new Map();
        for (const t of manifest?.tickets || []) {
            if (t.token_sha256) map.set(String(t.token_sha256).toLowerCase(), t);
        }
        this._lookup.set(eventId, map);
        return map;
    }

    /** True while the cached manifest is inside its validity window. */
    async manifestValid(eventId) {
        const record = await this.storage.getManifest(eventId);
        if (!record?.expires_at) return false;
        return new Date(record.expires_at).getTime() + MANIFEST_TTL_SLACK_MS > Date.now();
    }

    // ── Local validation ───────────────────────────────────────────────────

    /** SHA-256 hex of a presented QR payload (tok_... or any string). */
    async hashToken(token) {
        const data = new TextEncoder().encode(String(token).trim());
        const digest = await crypto.subtle.digest('SHA-256', data);
        return Array.from(new Uint8Array(digest)).map((b) => b.toString(16).padStart(2, '0')).join('');
    }

    /**
     * Validate a scanned token against the cached manifest.
     *
     * Returns one of:
     *   { mode:'online-required' }              — no usable manifest; caller must use the live endpoint
     *   { mode:'offline', result:'admit', ... } — PROVISIONAL admit (never a confirmed admission)
     *   { mode:'offline', result:'duplicate' }  — already provisionally admitted on this device
     *   { mode:'offline', result:'reject' }     — unknown/revoked/ineligible token
     */
    async handleScan(eventId, rawToken, { manual = false } = {}) {
        const valid = await this.manifestValid(eventId);
        if (!valid) {
            return { mode: 'online-required', reason: 'No valid offline manifest for this event.' };
        }

        const manifest = await this._loadManifest(eventId);
        if (!manifest) return { mode: 'online-required', reason: 'Offline manifest unavailable.' };

        // Offline mode never supports manual typed-code admission (codes are not hashes).
        if (manual || !/^tok_[A-Za-z0-9_-]+$/.test(String(rawToken).trim())) {
            return {
                mode: 'offline',
                result: 'reject',
                reason_code: 'manual_entry_unsupported_offline',
                rejection_reason: 'Offline mode requires the ticket QR code. Typed codes need a supervisor with a live connection.',
            };
        }

        const tokenHash = await this.hashToken(rawToken);
        const lookup = await this._ticketLookup(eventId);
        const entry = lookup.get(tokenHash);

        if (!entry) {
            return {
                mode: 'offline',
                result: 'reject',
                reason_code: 'invalid_ticket',
                token_hash: tokenHash,
                rejection_reason: 'No ticket for this event matches that code.',
            };
        }

        // Local duplicate detection: same-device replay of a hash already provisionally
        // admitted (or already admitted per the manifest snapshot).
        const priorScans = await this.storage.scansForEvent(eventId);
        const alreadyQueued = priorScans.find((s) => s.token_hash === tokenHash && (s.result === 'admit' || s.result === 'duplicate'));

        let verdict;
        if (entry.revoked) {
            verdict = { result: 'reject', reason_code: 'ticket_revoked', rejection_reason: 'Ticket has been revoked.' };
        } else if (!entry.eligible) {
            verdict = { result: 'reject', reason_code: 'ticket_not_admittable', rejection_reason: 'Ticket is not in an admittable state.' };
        } else if (entry.admitted || alreadyQueued) {
            verdict = {
                result: 'duplicate',
                reason_code: 'already_admitted',
                rejection_reason: entry.admitted
                    ? `Ticket was already admitted${entry.admitted_at ? ` at ${entry.admitted_at}` : ''}.`
                    : 'This ticket was already scanned on this device.',
                entry,
            };
        } else {
            verdict = { result: 'admit', entry };
        }

        // Queue EVERY recognized-token outcome for reconciliation — including rejects —
        // so the server sees the full provisional picture and can flag conflicts.
        const clientScanId = crypto.randomUUID();
        const scanRecord = {
            client_scan_id: clientScanId,
            event_id: eventId,
            token_hash: tokenHash,
            order_id: entry.order_id || null,
            order_number: entry.order_number || null,
            customer_name: entry.customer_name || null,
            manifest_version: manifest.version,
            result: verdict.result,
            reason_code: verdict.reason_code || null,
            scanned_at: new Date().toISOString(),
            synced: false,
        };
        await this.storage.putScan(scanRecord);

        // Local capacity tracking: count provisional admits against expected attendance.
        const capacity = await this.capacityStatus(eventId);

        return {
            mode: 'offline',
            provisional: true, // ALWAYS true offline — display as PROVISIONAL, never ADMIT
            client_scan_id: clientScanId,
            token_hash: tokenHash,
            capacity_warning: capacity.warning,
            ...verdict,
            ticket: verdict.entry ? {
                order_number: verdict.entry.order_number,
                ticket_code: verdict.entry.ticket_code,
                customer_name: verdict.entry.customer_name,
                party_size: verdict.entry.party_size,
                ticket_summary: verdict.entry.ticket_summary,
            } : undefined,
        };
    }

    /** Advisory capacity check against the manifest's expected attendance. */
    async capacityStatus(eventId) {
        const manifest = await this._loadManifest(eventId);
        const expected = manifest?.event?.expected_attendance ?? null;
        const confirmed = manifest?.event?.admitted_count ?? 0;
        const localScans = (await this.storage.scansForEvent(eventId))
            .filter((s) => s.result === 'admit' && !s.synced);
        const localAdmits = localScans.length;

        let warning = null;
        if (expected && confirmed + localAdmits > expected) {
            warning = `Offline admissions (${localAdmits} local + ${confirmed} confirmed) exceed expected attendance (${expected}). Escalate to a supervisor.`;
        }
        return { expected_attendance: expected, confirmed_admitted: confirmed, local_provisional: localAdmits, warning };
    }

    // ── Sync ───────────────────────────────────────────────────────────────

    /**
     * Push pending provisional scans to the server, grouped by event.
     * Failed batches stay queued; the next retry uses exponential backoff.
     */
    async syncPending() {
        if (this._syncing) return { skipped: true };
        this._syncing = true;
        try {
            const pending = await this.storage.pendingScans();
            if (pending.length === 0) return { synced: 0 };

            const byEvent = new Map();
            for (const scan of pending) {
                if (!byEvent.has(scan.event_id)) byEvent.set(scan.event_id, []);
                byEvent.get(scan.event_id).push(scan);
            }

            const deviceId = await this.storage.deviceId();
            const totals = { synced: 0, conflicts: 0, rejected: 0, errors: 0 };

            for (const [eventId, scans] of byEvent) {
                const manifest = await this.storage.getManifest(eventId);
                const payload = {
                    event_id: eventId,
                    device_id: deviceId,
                    manifest_version: manifest?.version || null,
                    scans: scans.map((s) => ({
                        client_scan_id: s.client_scan_id,
                        token_hash: s.token_hash,
                        scanned_at: s.scanned_at,
                    })),
                };

                try {
                    const res = await this.fetchImpl('/api/v1/offline/sync', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            // Correlates server audit records with this device session.
                            'X-EventBite-Scanner-Session': deviceId,
                        },
                        body: JSON.stringify(payload),
                    });

                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.error || `Sync failed (${res.status})`);
                    }

                    const summary = await res.json();
                    const byId = new Map((summary.results || []).map((r) => [r.client_scan_id, r]));
                    for (const scan of scans) {
                        const result = byId.get(scan.client_scan_id) || { status: 'error' };
                        await this.storage.markScanSynced(scan.client_scan_id, result);
                        if (result.status === 'conflict') totals.conflicts++;
                        else if (result.status === 'rejected') totals.rejected++;
                        else if (result.status === 'error') totals.errors++;
                        else totals.synced++;
                    }
                    if (summary.stale_manifest) {
                        this.onStatus({ stale_manifest: true, event_id: eventId });
                    }
                } catch (err) {
                    // Leave scans queued; schedule a backoff retry.
                    totals.errors += scans.length;
                    this._scheduleRetry();
                    this.onStatus({ sync_error: err.message, event_id: eventId });
                    break; // stop processing further events this round
                }
            }

            this.onStatus({ ...totals, pending: (await this.storage.pendingScans()).length });
            return totals;
        } finally {
            this._syncing = false;
        }
    }

    _scheduleRetry(attempt = 0) {
        if (this._syncTimer) return;
        // Mirrors OfflineTicketValidator::nextRetryDelaySeconds (5s * 2^n, cap 300s) + jitter.
        const delay = Math.min(5000 * (2 ** Math.min(attempt, 6)), 300000) + Math.floor(Math.random() * 1000);
        this._syncTimer = setTimeout(() => {
            this._syncTimer = null;
            this.syncPending().catch(() => {});
        }, delay);
    }

    /** Server-reported queue status for the status endpoint / UI badge. */
    async serverStatus(eventId = null) {
        const qs = eventId ? `?event_id=${encodeURIComponent(eventId)}` : '';
        const res = await this.fetchImpl(`/api/v1/offline/status${qs}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
        });
        if (!res.ok) throw new Error(`Status check failed (${res.status})`);
        return res.json();
    }
}

/** Convenience singleton. */
export const offlineScanner = new OfflineScanner();
