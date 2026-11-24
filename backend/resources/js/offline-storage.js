/**
 * EventBite Offline Storage — IndexedDB wrapper with WebCrypto envelope encryption.
 *
 * Stores three object stores:
 *   manifests : signed offline admission manifests, keyed by event_id
 *   scans     : provisional offline scan records awaiting sync, keyed by client_scan_id
 *   meta      : device key material and sync bookkeeping
 *
 * Sensitive ticket data is encrypted at rest with a non-extractable AES-GCM-256
 * device key (Web Crypto API). The key is generated once per device/browser profile
 * and stored in IndexedDB — it never leaves the device and cannot be exported.
 *
 * This module has no dependencies and no build step; it is a plain ES module.
 */

const DB_NAME = 'eventbite-offline';
const DB_VERSION = 1;

const STORES = {
    MANIFESTS: 'manifests',
    SCANS: 'scans',
    META: 'meta',
};

function requestToPromise(request) {
    return new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error || new Error('IndexedDB request failed'));
    });
}

function transactionDone(tx) {
    return new Promise((resolve, reject) => {
        tx.oncomplete = () => resolve();
        tx.onerror = () => reject(tx.error || new Error('IndexedDB transaction failed'));
        tx.onabort = () => reject(tx.error || new Error('IndexedDB transaction aborted'));
    });
}

export class OfflineStorage {
    constructor() {
        this._db = null;
        this._deviceKey = null;
    }

    /** Open (or create) the offline database. */
    async open() {
        if (this._db) return this._db;
        if (!('indexedDB' in globalThis)) {
            throw new Error('IndexedDB is not available in this browser.');
        }

        this._db = await new Promise((resolve, reject) => {
            const req = indexedDB.open(DB_NAME, DB_VERSION);
            req.onupgradeneeded = () => {
                const db = req.result;
                if (!db.objectStoreNames.contains(STORES.MANIFESTS)) {
                    db.createObjectStore(STORES.MANIFESTS, { keyPath: 'event_id' });
                }
                if (!db.objectStoreNames.contains(STORES.SCANS)) {
                    const scans = db.createObjectStore(STORES.SCANS, { keyPath: 'client_scan_id' });
                    scans.createIndex('by_event', 'event_id', { unique: false });
                    scans.createIndex('by_status', 'status', { unique: false });
                    scans.createIndex('by_synced', 'synced', { unique: false });
                }
                if (!db.objectStoreNames.contains(STORES.META)) {
                    db.createObjectStore(STORES.META, { keyPath: 'key' });
                }
            };
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error || new Error('Failed to open offline database'));
        });

        return this._db;
    }

    async _store(name, mode = 'readonly') {
        const db = await this.open();
        return db.transaction(name, mode).objectStore(name);
    }

    // ── Manifests ──────────────────────────────────────────────────────────

    async saveManifest(record) {
        const store = await this._store(STORES.MANIFESTS, 'readwrite');
        await requestToPromise(store.put(record));
    }

    async getManifest(eventId) {
        const store = await this._store(STORES.MANIFESTS);
        return (await requestToPromise(store.get(eventId))) || null;
    }

    async deleteManifest(eventId) {
        const store = await this._store(STORES.MANIFESTS, 'readwrite');
        await requestToPromise(store.delete(eventId));
    }

    // ── Scan queue ─────────────────────────────────────────────────────────

    async putScan(scan) {
        const store = await this._store(STORES.SCANS, 'readwrite');
        await requestToPromise(store.put(scan));
    }

    async getScan(clientScanId) {
        const store = await this._store(STORES.SCANS);
        return (await requestToPromise(store.get(clientScanId))) || null;
    }

    async allScans() {
        const store = await this._store(STORES.SCANS);
        return (await requestToPromise(store.getAll())) || [];
    }

    async pendingScans(eventId = null) {
        const scans = await this.allScans();
        return scans.filter((s) => !s.synced && (!eventId || s.event_id === eventId));
    }

    async markScanSynced(clientScanId, serverResult = {}) {
        const scan = await this.getScan(clientScanId);
        if (!scan) return null;
        scan.synced = true;
        scan.sync_result = serverResult;
        scan.synced_at = new Date().toISOString();
        await this.putScan(scan);
        return scan;
    }

    async scansForEvent(eventId) {
        const scans = await this.allScans();
        return scans.filter((s) => s.event_id === eventId);
    }

    // ── Meta / device identity ─────────────────────────────────────────────

    async getMeta(key, fallback = null) {
        const store = await this._store(STORES.META);
        const row = await requestToPromise(store.get(key));
        return row ? row.value : fallback;
    }

    async setMeta(key, value) {
        const store = await this._store(STORES.META, 'readwrite');
        await requestToPromise(store.put({ key, value }));
    }

    /** Stable per-device identifier used for audit correlation on sync. */
    async deviceId() {
        let id = await this.getMeta('device_id');
        if (!id) {
            id = (globalThis.crypto?.randomUUID?.() || `dev-${Date.now()}-${Math.random().toString(36).slice(2)}`);
            await this.setMeta('device_id', id);
        }
        return id;
    }

    // ── Envelope encryption (AES-GCM-256, non-extractable device key) ──────

    /**
     * Return the device-bound AES-GCM key, generating and persisting it on first use.
     * `extractable: false` means the raw key bytes can never be read out of the
     * browser's key store — offline ticket data is encrypted to this device only.
     */
    async encryptionKey() {
        if (this._deviceKey) return this._deviceKey;
        if (!globalThis.crypto?.subtle) {
            throw new Error('Web Crypto API is not available; offline storage cannot be encrypted.');
        }

        const existing = await this.getMeta('device_key');
        if (existing) {
            this._deviceKey = existing;
            return this._deviceKey;
        }

        this._deviceKey = await crypto.subtle.generateKey(
            { name: 'AES-GCM', length: 256 },
            false, // non-extractable
            ['encrypt', 'decrypt']
        );
        await this.setMeta('device_key', this._deviceKey);
        return this._deviceKey;
    }

    /** Encrypt a JSON-serializable value; returns { iv, data } base64 strings. */
    async encryptJSON(value) {
        const key = await this.encryptionKey();
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const plaintext = new TextEncoder().encode(JSON.stringify(value));
        const ciphertext = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, plaintext);
        return {
            iv: OfflineStorage._b64(iv),
            data: OfflineStorage._b64(new Uint8Array(ciphertext)),
        };
    }

    /** Decrypt a value produced by encryptJSON. */
    async decryptJSON(envelope) {
        const key = await this.encryptionKey();
        const iv = OfflineStorage._unb64(envelope.iv);
        const data = OfflineStorage._unb64(envelope.data);
        const plaintext = await crypto.subtle.decrypt({ name: 'AES-GCM', iv }, key, data);
        return JSON.parse(new TextDecoder().decode(plaintext));
    }

    static _b64(bytes) {
        let bin = '';
        for (const b of bytes) bin += String.fromCharCode(b);
        return btoa(bin);
    }

    static _unb64(b64) {
        const bin = atob(b64);
        const bytes = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
        return bytes;
    }
}

/** Shared singleton for the scanner page. */
export const offlineStorage = new OfflineStorage();
