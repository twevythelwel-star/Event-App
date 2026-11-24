<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\Offline\OfflineTicketValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Serves the signed offline admission manifest for an event.
 *
 * Route middleware chain: auth, active, worker.active, worker.permission:scan_qr_tickets.
 * The manifest contains token hashes only — raw ticket tokens never leave the server —
 * and is HMAC-signed over its canonical JSON so clients can detect tampering.
 */
class OfflineDataController extends Controller
{
    public function __construct(
        private readonly OfflineTicketValidator $validator,
    ) {}

    /**
     * GET /api/v1/events/{event}/offline-data
     *
     * Query params:
     *  - known_version: if it matches the current dataset version, returns {unchanged: true}
     *    so devices can skip re-downloading an identical manifest.
     */
    public function data(Request $request, Event $event): JsonResponse
    {
        $version = $this->validator->datasetVersion($event);
        $knownVersion = $request->query('known_version');

        if (is_string($knownVersion) && hash_equals($version, $knownVersion)) {
            return response()->json([
                'unchanged' => true,
                'version' => $version,
                'expires_at' => $this->validator->manifestExpiresAt($event)->format(\DateTimeInterface::ATOM),
            ]);
        }

        $user = $request->user();
        $assignment = $request->attributes->get('worker_assignment');
        $runsEvent = (bool) $request->attributes->get('worker_runs_event');

        $manifest = $this->validator->buildManifest($event, $user, $assignment, $runsEvent);
        $canonical = $this->validator->canonicalJson($manifest);

        return response()->json([
            'unchanged' => false,
            'version' => $version,
            'issued_at' => $manifest['issued_at'],
            'expires_at' => $manifest['expires_at'],
            // The exact canonical string the signature covers; clients store both verbatim.
            'manifest' => $canonical,
            'signature' => $this->validator->signManifest($canonical),
            'signature_algorithm' => 'HMAC-SHA256',
            'ticket_count' => count($manifest['tickets']),
            'disclaimer' => 'Offline admissions are PROVISIONAL until synced. Revocations and cross-device duplicates cannot be detected while disconnected.',
        ])->header('Cache-Control', 'no-store');
    }
}
