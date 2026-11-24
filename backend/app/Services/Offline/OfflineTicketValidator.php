<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\User;
use App\Services\TicketVerificationService;
use App\Support\TicketLifecycle;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds and evaluates the signed offline admission manifest for an event.
 *
 * Security contract (docs/eventbite-offline-scanning-security.md §2.2):
 * - The manifest carries ticket token HASHES only — never raw tok_... tokens.
 * - No payment data, no customer contact details; only what a ticket checker sees at the gate.
 * - The manifest is HMAC-signed so a tampered local copy is detectable, carries
 *   issued_at/expires_at bounds, and a content-derived version for cache invalidation.
 * - A signed manifest guarantees integrity and freshness bounds ONLY. It cannot
 *   convey revocations issued after issuance or prevent cross-device duplicates
 *   while devices are disconnected — every offline admit stays PROVISIONAL until sync.
 */
class OfflineTicketValidator
{
    /** Manifest hard lifetime when the event has no known end: 12 hours. */
    private const FALLBACK_TTL_HOURS = 12;

    /** Grace period after the event ends during which offline manifests remain valid. */
    private const POST_EVENT_GRACE_HOURS = 4;

    /** Maximum offline scans accepted in a single sync batch. */
    public const MAX_SYNC_BATCH = 500;

    /** Base delay (seconds) for the first sync retry; doubles per attempt up to the cap. */
    private const RETRY_BASE_SECONDS = 5;

    private const RETRY_MAX_SECONDS = 300;

    public function __construct(
        private readonly TicketVerificationService $ticketVerification,
    ) {}

    /**
     * All ticket-bearing orders for the event, with the minimum gate data.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function buildTicketEntries(Event $event): Collection
    {
        $orders = Order::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->whereNotNull('secure_ticket_token_hash')
            ->with('items')
            ->get();

        $eventOver = TicketLifecycle::eventIsOver($event);
        $eventActive = $event->status === 'published' && ! $eventOver;

        return $orders->map(function (Order $order) use ($eventActive): array {
            $revoked = $order->isTicketRevoked();
            $paidOrAuthorized = in_array($order->status, ['paid', 'confirmed'], true)
                || $order->authorized_unpaid === true;

            try {
                $admission = $order->ticketAdmissionSummary();
                $partySize = (int) ($admission['ticket_quantity'] ?? 1);
                $ticketSummary = (string) ($admission['ticket_summary'] ?? '');
            } catch (\Throwable) {
                $partySize = 1;
                $ticketSummary = '';
            }

            return [
                'order_id' => (string) $order->id,
                'order_number' => (string) $order->order_number,
                'ticket_code' => (string) $order->ticket_code,
                'customer_name' => (string) $order->customer_name,
                // The offline matcher key: SHA-256 hex of the raw QR token. Raw tokens never leave the server.
                'token_sha256' => strtolower((string) $order->secure_ticket_token_hash),
                'status' => (string) $order->status,
                'party_size' => $partySize,
                'ticket_summary' => $ticketSummary,
                'revoked' => $revoked,
                'admitted' => $order->checked_in_at !== null,
                'admitted_at' => $order->checked_in_at?->toIso8601String(),
                // Mirrors the online admission state check: paid/confirmed or authorized unpaid,
                // not revoked, and the event itself still open for admission.
                'eligible' => $eventActive && ! $revoked && $paidOrAuthorized,
            ];
        })->values();
    }

    /**
     * Content-derived version for cache invalidation: any ticket admission,
     * revocation or order change produces a different version.
     */
    public function datasetVersion(Event $event): string
    {
        $orders = Order::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->whereNotNull('secure_ticket_token_hash')
            ->get(['id', 'secure_ticket_token_hash', 'status', 'checked_in_at', 'token_revoked_at', 'updated_at']);

        $fingerprint = $orders
            ->sortBy('id')
            ->map(fn (Order $o) => implode('|', [
                (string) $o->id,
                (string) $o->secure_ticket_token_hash,
                (string) $o->status,
                $o->checked_in_at?->toIso8601String() ?? '-',
                $o->token_revoked_at?->toIso8601String() ?? '-',
                $o->updated_at?->toIso8601String() ?? '-',
            ]))
            ->implode(';');

        return 'om-'.substr(hash('sha256', $event->id.'|'.$fingerprint), 0, 24);
    }

    /**
     * Manifest validity window: event end + 4h grace, or 12h from issuance when the
     * event end is unknown. Never longer than needed for the event duration.
     */
    public function manifestExpiresAt(Event $event): \DateTimeInterface
    {
        $end = $event->ends_at;
        if ($end instanceof \DateTimeInterface) {
            return Carbon::instance($end)->addHours(self::POST_EVENT_GRACE_HOURS);
        }

        return now()->addHours(self::FALLBACK_TTL_HOURS);
    }

    /**
     * Build the canonical manifest payload (pre-signature) for an event.
     *
     * @return array<string, mixed>
     */
    public function buildManifest(Event $event, User $verifier, ?EventWorkerAssignment $assignment, bool $runsEvent): array
    {
        $entries = $this->buildTicketEntries($event);
        $admittedCount = $entries->where('admitted', true)->count();

        return [
            'kind' => 'eventbite.offline-manifest',
            'version' => $this->datasetVersion($event),
            'issued_at' => now()->toIso8601String(),
            'expires_at' => $this->manifestExpiresAt($event)->format(\DateTimeInterface::ATOM),
            'event' => [
                'id' => (string) $event->id,
                'title' => (string) $event->title,
                'venue_name' => (string) $event->venue_name,
                'venue_address' => (string) $event->venue_address,
                'status' => (string) $event->status,
                'starts_at' => $event->starts_at?->toIso8601String(),
                'ends_at' => $event->ends_at?->toIso8601String(),
                // Capacity signal for local tracking; null when the event does not declare one.
                'expected_attendance' => $event->expected_attendance !== null ? (int) $event->expected_attendance : null,
                'admitted_count' => $admittedCount,
            ],
            'staff' => [
                'user_id' => (string) $verifier->id,
                'runs_event' => $runsEvent,
                'worker_role' => $assignment?->worker_role?->value,
                // Offline mode never supports manual typed-code admission: the manifest only
                // carries token hashes, and manual codes require supervisor authority online.
                'permissions' => ['scan_qr_tickets'],
            ],
            'tickets' => $entries->all(),
        ];
    }

    /**
     * Canonical JSON serialization used for both the manifest body and its HMAC signature,
     * so a client can verify integrity over the exact bytes it received.
     */
    public function canonicalJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * HMAC-SHA256 signature over the canonical manifest. The signing key is derived from
     * the application key so no extra secret management is required; it is never sent
     * to clients (clients store the signature for audit, the server re-validates at sync).
     */
    public function signManifest(string $canonicalManifest): string
    {
        $key = $this->manifestSigningKey();

        return hash_hmac('sha256', $canonicalManifest, $key);
    }

    /**
     * Verify a manifest signature (used server-side if a client echoes its manifest back).
     */
    public function verifyManifestSignature(string $canonicalManifest, string $signature): bool
    {
        return hash_equals($this->signManifest($canonicalManifest), strtolower(trim($signature)));
    }

    private function manifestSigningKey(): string
    {
        $configured = config('services.offline.manifest_key');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return hash('sha256', 'eventbite-offline-manifest:'.(string) config('app.key'), true);
    }

    /**
     * Evaluate one manifest ticket entry the same way the offline client does.
     * Used by tests and available for server-side pre-classification during sync.
     *
     * @param  array<string, mixed>  $entry  A manifest ticket entry
     * @return array{result: string, reason: ?string}
     *                                                result: admit | duplicate | reject
     */
    public function evaluateEntry(array $entry, ?\DateTimeInterface $now = null): array
    {
        $now ??= now();

        if (! empty($entry['revoked'])) {
            return ['result' => 'reject', 'reason' => 'Ticket has been revoked.'];
        }

        if (empty($entry['eligible'])) {
            return ['result' => 'reject', 'reason' => 'Ticket is not in an admittable state.'];
        }

        if (! empty($entry['admitted'])) {
            $at = $entry['admitted_at'] ?? null;

            return [
                'result' => 'duplicate',
                'reason' => 'Ticket was already admitted'.($at ? " at {$at}." : '.'),
            ];
        }

        return ['result' => 'admit', 'reason' => null];
    }

    /**
     * Local capacity signal: warn when offline provisional admissions would push the
     * event past its declared expected attendance. Advisory only — the server remains
     * authoritative at sync.
     */
    public function capacityWarning(?int $expectedAttendance, int $alreadyAdmitted, int $localAdmits): ?string
    {
        if ($expectedAttendance === null || $expectedAttendance <= 0) {
            return null;
        }

        if ($alreadyAdmitted + $localAdmits > $expectedAttendance) {
            return sprintf(
                'Offline admissions (%d local + %d confirmed) exceed expected attendance (%d). Escalate to a supervisor.',
                $localAdmits,
                $alreadyAdmitted,
                $expectedAttendance
            );
        }

        return null;
    }

    /**
     * Exponential backoff delay (seconds) for a failed sync attempt.
     * attempt 0 → 5s, 1 → 10s, 2 → 20s … capped at 300s. The client adds jitter.
     */
    public function nextRetryDelaySeconds(int $attempt): int
    {
        $delay = self::RETRY_BASE_SECONDS * (2 ** max(0, min($attempt, 10)));

        return (int) min($delay, self::RETRY_MAX_SECONDS);
    }
}
