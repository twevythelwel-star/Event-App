<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\Offline\OfflineSyncService;
use App\Services\Offline\OfflineTicketValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Accepts batches of provisional offline scan results and reconciles them against
 * authoritative server state. Route middleware: auth, active, worker.active
 * (event resolved from the event_id payload field), worker.permission:scan_qr_tickets.
 */
class OfflineSyncController extends Controller
{
    public function __construct(
        private readonly OfflineSyncService $syncService,
        private readonly OfflineTicketValidator $validator,
    ) {}

    /**
     * POST /api/v1/offline/sync
     *
     * Body:
     *  - event_id (required): the event the scans belong to
     *  - device_id (optional): stable per-device identifier for audit correlation
     *  - manifest_version (optional): the manifest version the device scanned against
     *  - scans[] (required): {client_scan_id, token_hash, scanned_at}
     *    — token_hash is the SHA-256 hex of the presented QR token; raw tokens are
     *      never accepted or stored by the offline pipeline.
     */
    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_id' => ['required', 'string'],
            'device_id' => ['nullable', 'string', 'max:64'],
            'manifest_version' => ['nullable', 'string', 'max:64'],
            'scans' => ['required', 'array', 'min:1', 'max:'.OfflineTicketValidator::MAX_SYNC_BATCH],
            'scans.*.client_scan_id' => ['required', 'string', 'max:64'],
            // Length/format is validated per-scan in OfflineSyncService so one malformed
            // record never fails the whole batch.
            'scans.*.token_hash' => ['required', 'string', 'max:64'],
            'scans.*.scanned_at' => ['required', 'string', 'max:64'],
        ]);

        // worker.active middleware resolved {event_id} into the event; re-resolve defensively.
        $event = $request->route('event') ?? Event::find($data['event_id']);
        if (! $event instanceof Event) {
            return response()->json(['error' => 'Event not found'], 404);
        }

        // Stale-manifest signal: informational only — reconciliation always uses
        // current server state, never the cached manifest.
        $currentVersion = $this->validator->datasetVersion($event);
        $manifestVersion = $data['manifest_version'] ?? null;
        $staleManifest = $manifestVersion !== null && ! hash_equals($currentVersion, (string) $manifestVersion);

        $summary = $this->syncService->syncBatch(
            $request->user(),
            $event,
            $data['scans'],
            $data['device_id'] ?? null,
            $manifestVersion
        );

        return response()->json($summary + [
            'manifest_version' => $manifestVersion,
            'current_version' => $currentVersion,
            'stale_manifest' => $staleManifest,
            'recommend_manifest_refresh' => $staleManifest,
        ]);
    }

    /**
     * GET /api/v1/offline/status?event_id=...
     *
     * Aggregate queue state for the authenticated worker's own offline scans.
     */
    public function status(Request $request): JsonResponse
    {
        $eventId = $request->query('event_id');

        return response()->json(
            $this->syncService->statusForUser($request->user(), is_string($eventId) ? $eventId : null)
        );
    }
}
