<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\AdmissionScanned;
use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use App\Services\EventQr\EventQrService;
use App\Services\Passes\PassService;
use App\Support\TicketLifecycle;
use App\Support\TicketRestrictionEvaluator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Centralized ticket verification service for validating tickets against authoritative server-side data.
 *
 * This service enforces all ticket validation requirements:
 * - Ticket identity verification
 * - Event identity verification
 * - Payment or authorized admission state
 * - Revocation status
 * - Prior admission (duplicate redemption prevention)
 * - Ticket restrictions
 *
 * QR payloads do NOT contain payment details or sensitive personal information.
 */
class TicketVerificationService
{
    /**
     * Verify a ticket for admission.
     *
     * @param  string  $identifier  Either secure_ticket_token (tok_...), ticket_code, or order_number
     * @param  Event  $event  The event being checked into
     * @param  User  $verifier  The user performing the verification
     * @param  bool  $manual  Whether this is a manual verification (typed code vs QR scan)
     * @return array{success: bool, valid: bool, already_admitted: bool, rejection_reason: ?string, ticket: array}
     */
    public function verifyTicket(
        string $identifier,
        Event $event,
        User $verifier,
        bool $manual = false,
        ?string $requestId = null
    ): array {
        $identifier = trim($identifier);

        // Architecture A vs B guardrail: Public Event QR codes can never be used for gate admission
        if (EventQrService::isPromotionalEventQrPayload($identifier)) {
            $reason = 'Promotional Event QR scanned — DO NOT ADMIT. Public event QR codes only open the event page and cannot admit guests.';
            AuditLogService::log(
                action: 'ticket_redemption_rejected',
                targetEntity: 'events',
                targetId: (string) $event->id,
                details: "Public promotional event QR scanned at gate by {$verifier->email} ({$identifier}). Reason: {$reason}",
                actor: $verifier,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id
            );

            return [
                'success' => false,
                'valid' => false,
                'already_admitted' => false,
                'promotional_qr_rejected' => true,
                'rejection_reason' => $reason,
                'ticket' => [],
            ];
        }

        $isToken = str_starts_with($identifier, 'tok_');

        // Individual ticket credentials (tok_ issued per ticket unit) resolve first;
        // a miss falls through to the order-level credential lookup below.
        if ($isToken) {
            $ticketResult = $this->verifyTicketCredential($identifier, $event, $verifier, $manual, $requestId);
            if ($ticketResult !== null) {
                return $ticketResult;
            }
        }

        // Find the order by SHA-256 token hash (or ticket_code / order_number for supervisor manual verification)
        $order = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->when($isToken,
                fn ($q) => $q->whereTicketToken($identifier),
                fn ($q) => $q->where(fn ($w) => $w->where('ticket_code', $identifier)->orWhere('order_number', $identifier)))
            ->first();

        if (! $order) {
            // Pass credentials (pass_…) are not orders — resolve them separately.
            if (str_starts_with($identifier, PassService::TOKEN_PREFIX)) {
                return app(PassService::class)
                    ->verifyGate($identifier, $event, $verifier, $manual, $requestId);
            }

            $reason = 'No ticket for this event matches that code.';
            AuditLogService::log(
                action: 'ticket_redemption_rejected',
                targetEntity: 'events',
                targetId: (string) $event->id,
                details: "Unrecognized, fake, or replaced ticket identifier rejected at gate by {$verifier->email}.",
                actor: $verifier,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id
            );

            return [
                'success' => false,
                'valid' => false,
                'already_admitted' => false,
                'rejection_reason' => $reason,
                'ticket' => [],
            ];
        }

        return $this->verifyResolvedOrder($order, $event, $verifier, $manual, $identifier, $requestId);
    }

    /**
     * Verify a ticket during offline-sync reconciliation, addressed by its SHA-256 token hash.
     *
     * Offline devices never transmit raw tok_... tokens — they sync the hash they computed
     * locally. This path re-runs the exact same admission checks as a live scan, so an
     * offline admit is never weaker than an online one.
     *
     * @param  string  $tokenHash  64-char lowercase hex SHA-256 of the raw ticket token
     * @return array{success: bool, valid: bool, already_admitted: bool, replayed?: bool, rejection_reason: ?string, ticket: array}
     */
    public function verifyTicketByHash(
        string $tokenHash,
        Event $event,
        User $verifier,
        ?string $requestId = null
    ): array {
        $hash = strtolower(trim($tokenHash));
        $identifier = 'sha256:'.$hash;

        if (! preg_match('/^[a-f0-9]{64}$/', $hash)) {
            return [
                'success' => false,
                'valid' => false,
                'already_admitted' => false,
                'rejection_reason' => 'Malformed offline token hash.',
                'ticket' => [],
            ];
        }

        // Offline-synced individual ticket credentials resolve by the same hash.
        $ticket = Ticket::findByTokenHash($hash);
        if ($ticket !== null) {
            return $this->verifyResolvedTicketCredential($ticket, $event, $verifier, $requestId);
        }

        $order = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->where(function ($q) use ($hash) {
                $q->where('secure_ticket_token_hash', $hash)
                    ->orWhere('secure_ticket_token', 'sha256:'.$hash);
            })
            ->first();

        if (! $order) {
            // Offline-synced pass credentials: same admission rules as a live scan.
            $passResult = app(PassService::class)->verifyGateByHash($hash, $event, $verifier, $requestId);
            if ($passResult !== null) {
                return $passResult;
            }

            AuditLogService::log(
                action: 'ticket_redemption_rejected',
                targetEntity: 'events',
                targetId: (string) $event->id,
                details: "Offline-synced token hash not recognized at gate by {$verifier->email}.",
                actor: $verifier,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id
            );

            return [
                'success' => false,
                'valid' => false,
                'already_admitted' => false,
                'rejection_reason' => 'No ticket for this event matches that code.',
                'ticket' => [],
            ];
        }

        // Offline reconciliation is always a QR-equivalent scan, never a manual typed-code entry.
        return $this->verifyResolvedOrder($order, $event, $verifier, false, $identifier, $requestId);
    }

    /**
     * Resolve a tok_ identifier as an individual ticket credential. Returns null when
     * the token is not a per-ticket credential so the caller can fall back to the
     * order-level lookup; returns a result array (admit or reject) when it is one.
     *
     * @return array{success: bool, valid: bool, already_admitted: bool, rejection_reason: ?string, ticket: array}|null
     */
    private function verifyTicketCredential(
        string $identifier,
        Event $event,
        User $verifier,
        bool $manual,
        ?string $requestId
    ): ?array {
        $ticket = Ticket::findByRawToken($identifier);
        if ($ticket === null) {
            return null;
        }

        return $this->verifyResolvedTicketCredential($ticket, $event, $verifier, $requestId, $manual);
    }

    /**
     * Run the locked, idempotent admission transaction for an already-resolved ticket.
     * The ticket shares its order's payment and revocation state; only this ticket's
     * own admission flag gates entry, so one ticket of a group can be admitted while
     * the rest remain outstanding.
     *
     * @return array{success: bool, valid: bool, already_admitted: bool, replayed?: bool, rejection_reason: ?string, ticket: array}
     */
    private function verifyResolvedTicketCredential(
        Ticket $ticket,
        Event $event,
        User $verifier,
        ?string $requestId,
        bool $manual = false
    ): array {
        $order = $ticket->order()->withoutGlobalScopes()->whereNull('deleted_at')->first();

        if ($order === null || (string) $order->event_id !== (string) $event->id) {
            AuditLogService::log(
                action: 'ticket_redemption_rejected',
                targetEntity: 'events',
                targetId: (string) $event->id,
                details: "Individual ticket credential for another event rejected at gate by {$verifier->email}.",
                actor: $verifier,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id
            );

            return [
                'success' => false,
                'valid' => false,
                'already_admitted' => false,
                'rejection_reason' => 'No ticket for this event matches that code.',
                'ticket' => [],
            ];
        }

        return DB::transaction(function () use ($ticket, $order, $event, $verifier, $requestId, $manual) {
            $lockedTicket = Ticket::withoutGlobalScopes()->where('id', $ticket->id)->lockForUpdate()->first() ?? $ticket;
            $lockedOrder = Order::query()->withoutGlobalScopes()->where('id', $order->id)->lockForUpdate()->first() ?? $order;

            if ($requestId !== null && $lockedTicket->check_in_request_id !== null
                && hash_equals((string) $lockedTicket->check_in_request_id, (string) $requestId)
                && (int) $lockedTicket->checked_in_by === (int) $verifier->id && $lockedTicket->checked_in_at !== null) {
                return ['success' => true, 'valid' => true, 'already_admitted' => false, 'replayed' => true,
                    'rejection_reason' => null, 'ticket' => $this->sanitizeTicketData($lockedOrder) + $this->ticketCredentialData($lockedTicket)];
            }

            $rejectionReason = null;
            $isAlreadyAdmitted = $lockedTicket->isAdmitted();

            if (empty($lockedOrder->ticket_code) || empty($lockedOrder->order_number)) {
                $rejectionReason = 'Invalid ticket: missing ticket code or order number.';
            }
            if ($lockedOrder->isTicketRevoked()) {
                $detail = $lockedOrder->revocation_reason ?: "status: {$lockedOrder->status}";
                $rejectionReason = $rejectionReason ?? "Ticket has been revoked ({$detail}).";
            }
            $isPaidOrAuthorized = in_array($lockedOrder->status, ['paid', 'confirmed'], true) || $lockedOrder->authorized_unpaid === true;
            if (! $isPaidOrAuthorized) {
                $rejectionReason = $rejectionReason ?? "Invalid admission state: Ticket status is '{$lockedOrder->status}'. Must be paid, confirmed, or authorized unpaid.";
            }
            if ($isAlreadyAdmitted) {
                $checkInStr = $lockedTicket->checked_in_at instanceof \DateTimeInterface
                    ? $lockedTicket->checked_in_at->format('Y-m-d H:i:s')
                    : (string) $lockedTicket->checked_in_at;
                $rejectionReason = $rejectionReason ?? "Duplicate redemption prevented: Ticket was already admitted at {$checkInStr}.";
            }

            $restrictionFailure = $this->checkTicketRestrictions($lockedOrder);
            if ($restrictionFailure) {
                $rejectionReason = $rejectionReason ?? $restrictionFailure;
            }
            if (! empty($lockedTicket->restrictions) && is_array($lockedTicket->restrictions)) {
                foreach ($lockedTicket->restrictions as $restriction) {
                    if (isset($restriction['type'], $restriction['value'])) {
                        $failure = $this->evaluateRestriction($restriction);
                        if ($failure) {
                            $rejectionReason = $rejectionReason ?? $failure;
                            break;
                        }
                    }
                }
            }

            $isValid = $rejectionReason === null;

            if ($isValid) {
                $lockedTicket->checked_in_at = now();
                $lockedTicket->checked_in_by = $verifier->id;
                $lockedTicket->check_in_request_id = $requestId;
                $lockedTicket->save();

                // The order-level credential completes once every ticket is admitted.
                $issuance = app(TicketIssuanceService::class);
                if ($issuance->outstandingCount($lockedOrder) === 0 && $lockedOrder->checked_in_at === null) {
                    $lockedOrder->checked_in_at = now();
                    $lockedOrder->checked_in_by = $verifier->id;
                    $lockedOrder->check_in_request_id = $requestId;
                    $lockedOrder->save();

                    try {
                        app(PointsService::class)->awardForAttendance($lockedOrder->fresh(['user', 'event']) ?? $lockedOrder);
                    } catch (\Throwable $e) {
                        Log::warning('rewards.attendance_award_failed', [
                            'order_id' => $lockedOrder->id, 'error' => $e->getMessage(),
                        ]);
                    }
                }

                AuditLogService::log(
                    action: 'ticket_redemption_verified',
                    targetEntity: 'tickets',
                    targetId: (string) $lockedTicket->id,
                    details: "Individual ticket #{$lockedTicket->serial} for Order #{$lockedOrder->order_number} successfully verified and redeemed by {$verifier->email}"
                        .($manual ? ' using typed code (manual check).' : ' by QR scan.'),
                    actor: $verifier
                );

                try {
                    LiveEventService::forget($event);
                    event(new AdmissionScanned($event, $lockedOrder, $verifier, $manual));
                    app(StaffPerformanceService::class)->recordActivity(
                        $verifier,
                        $event,
                        $manual ? 'manual_check_in' : 'ticket_scan',
                        ['order_id' => $lockedOrder->id, 'order_number' => $lockedOrder->order_number, 'ticket_id' => $lockedTicket->id]
                    );
                } catch (\Throwable) {
                }
            } else {
                if ($isAlreadyAdmitted) {
                    Log::warning('ticket.redemption_conflict', [
                        'event_id' => $event->id, 'ticket_id' => $lockedTicket->id, 'verifier_id' => $verifier->id,
                    ]);
                }
                AuditLogService::log(
                    action: 'ticket_redemption_rejected',
                    targetEntity: 'tickets',
                    targetId: (string) $lockedTicket->id,
                    details: "Individual ticket #{$lockedTicket->serial} (Order #{$lockedOrder->order_number}) redemption rejected by {$verifier->email}. Reason: {$rejectionReason}",
                    actor: $verifier
                );
            }

            $remaining = app(TicketIssuanceService::class)->outstandingCount($lockedOrder);

            return [
                'success' => $isValid,
                'valid' => $isValid,
                'already_admitted' => $isAlreadyAdmitted,
                'rejection_reason' => $rejectionReason,
                'ticket' => $this->sanitizeTicketData($lockedOrder) + $this->ticketCredentialData($lockedTicket) + [
                    'tickets_remaining' => $isValid ? $remaining : null,
                ],
            ];
        });
    }

    /**
     * Extra display fields for an individual ticket credential result.
     *
     * @return array{admission_scope: string, ticket_serial: int, ticket_tier_id: ?string}
     */
    private function ticketCredentialData(Ticket $ticket): array
    {
        return [
            'admission_scope' => 'ticket',
            'ticket_serial' => (int) $ticket->serial,
            'ticket_tier_id' => $ticket->ticket_tier_id,
        ];
    }

    /**
     * Run the locked, idempotent admission transaction for an already-resolved order.
     *
     * @return array{success: bool, valid: bool, already_admitted: bool, replayed?: bool, rejection_reason: ?string, ticket: array}
     */
    private function verifyResolvedOrder(
        Order $order,
        Event $event,
        User $verifier,
        bool $manual,
        string $identifier,
        ?string $requestId
    ): array {
        // Verify the ticket with row locking to prevent concurrent redemption
        return DB::transaction(function () use ($order, $event, $verifier, $manual, $identifier, $requestId) {
            $locked = Order::query()->withoutGlobalScopes()->where('id', $order->id)->lockForUpdate()->first();

            if ($locked !== null && $locked !== $order) {
                $order->checked_in_at = $locked->checked_in_at;
                $order->checked_in_by = $locked->checked_in_by;
                $order->status = $locked->status;
            }

            $locked ??= $order;
            if ($requestId !== null && hash_equals((string) $locked->check_in_request_id, $requestId)
                && (int) $locked->checked_in_by === (int) $verifier->id && $locked->checked_in_at !== null) {
                return ['success' => true, 'valid' => true, 'already_admitted' => false, 'replayed' => true,
                    'rejection_reason' => null, 'ticket' => $this->sanitizeTicketData($locked)];
            }

            return $this->verifyLockedTicket($locked, $event, $verifier, $manual, $identifier, $requestId);
        });
    }

    /**
     * Verify a ticket that is already locked for update.
     *
     * @param  Order  $order  The locked order row
     * @param  Event  $event  The event
     * @param  User  $verifier  The user performing verification
     * @param  bool  $manual  Whether this is manual verification
     * @param  string  $identifier  The original identifier
     * @return array{success: bool, valid: bool, already_admitted: bool, rejection_reason: ?string, ticket: array}
     */
    private function verifyLockedTicket(
        Order $order,
        Event $event,
        User $verifier,
        bool $manual,
        string $identifier,
        ?string $requestId
    ): array {
        $rejectionReason = null;

        // 1. Ticket identity check
        if (empty($order->ticket_code) || empty($order->order_number)) {
            $rejectionReason = 'Invalid ticket: missing ticket code or order number.';
        }

        // 2. Event identity check
        if ((string) $order->event_id !== (string) $event->id) {
            $rejectionReason = $rejectionReason ?? "Event mismatch: Ticket belongs to event {$order->event_id}, not {$event->id}.";
        }

        // 3. Revocation status check (immediate server-side revocation or terminal revoked status)
        if ($order->isTicketRevoked()) {
            $detail = $order->revocation_reason ?: "status: {$order->status}";
            $rejectionReason = $rejectionReason ?? "Ticket has been revoked ({$detail}).";
        }

        // 4. Payment or authorized admission state check
        $isPaidOrAuthorized = in_array($order->status, ['paid', 'confirmed'], true) || $order->authorized_unpaid === true;
        if (! $isPaidOrAuthorized) {
            $rejectionReason = $rejectionReason ?? "Invalid admission state: Ticket status is '{$order->status}'. Must be paid, confirmed, or authorized unpaid.";
        }

        // 5. Prior admission check (duplicate redemption prevention)
        $isAlreadyAdmitted = ! empty($order->checked_in_at);
        if ($isAlreadyAdmitted) {
            $checkInStr = $order->checked_in_at instanceof \DateTimeInterface
                ? $order->checked_in_at->format('Y-m-d H:i:s')
                : (string) $order->checked_in_at;
            $rejectionReason = $rejectionReason ?? "Duplicate redemption prevented: Ticket was already admitted at {$checkInStr}.";
        }

        // 6. Ticket restrictions check
        $restrictionFailure = $this->checkTicketRestrictions($order);
        if ($restrictionFailure) {
            $rejectionReason = $rejectionReason ?? $restrictionFailure;
        }

        $isValid = $rejectionReason === null;

        // Per-ticket entry windows: on a ticketed order the group credential admits
        // only tickets whose window is open right now. When every outstanding ticket
        // is outside its window the scan is rejected instead of admitting nobody.
        $issuance = app(TicketIssuanceService::class);
        $orderHasTickets = $issuance->orderHasTickets($order);
        if ($isValid && $orderHasTickets
            && $issuance->outstandingCount($order) > 0
            && $issuance->admittableOutstandingCount($order) === 0) {
            $isValid = false;
            $rejectionReason = $rejectionReason ?? 'None of this order\'s tickets are inside their admission window right now.';
        }

        // If valid, record the admission
        if ($isValid) {
            $orderComplete = true;
            if ($orderHasTickets) {
                // Admit the tickets whose entry window is open; the order-level
                // check-in completes only once its last ticket is admitted.
                $issuance->admitAdmittable($order, null, (int) $verifier->id, $requestId);
                $orderComplete = $issuance->outstandingCount($order) === 0;
            }

            if ($orderComplete) {
                $order->checked_in_at = now();
                $order->checked_in_by = $verifier->id;
                $order->check_in_request_id = $requestId;
                $order->save();
            }

            // Loyalty: attendance points (idempotent per order) — earned once the
            // order's admission completes.
            if ($orderComplete) {
                try {
                    app(PointsService::class)->awardForAttendance($order->fresh(['user', 'event']) ?? $order);
                } catch (\Throwable $e) {
                    Log::warning('rewards.attendance_award_failed', [
                        'order_id' => $order->id, 'error' => $e->getMessage(),
                    ]);
                }
            }

            AuditLogService::log(
                action: 'ticket_redemption_verified',
                targetEntity: 'orders',
                targetId: (string) $order->id,
                details: "Ticket {$order->ticket_code} (Order #{$order->order_number}) successfully verified and redeemed by {$verifier->email}"
                    .($manual ? ' using typed code (manual check).' : ' by QR scan.'),
                actor: $verifier
            );

            // Live Event Command Center: refresh the admission counter, broadcast the scan,
            // and log staff activity. Failures must never block a gate admission.
            try {
                LiveEventService::forget($event);
                event(new AdmissionScanned($event, $order, $verifier, $manual));
                app(StaffPerformanceService::class)->recordActivity(
                    $verifier,
                    $event,
                    $manual ? 'manual_check_in' : 'ticket_scan',
                    ['order_id' => $order->id, 'order_number' => $order->order_number, 'ticket_code' => $order->ticket_code]
                );
            } catch (\Throwable) {
            }
        } else {
            if ($isAlreadyAdmitted) {
                Log::warning('ticket.redemption_conflict', [
                    'event_id' => $event->id, 'order_id' => $order->id, 'verifier_id' => $verifier->id,
                ]);
            }
            AuditLogService::log(
                action: 'ticket_redemption_rejected',
                targetEntity: 'orders',
                targetId: (string) $order->id,
                details: "Ticket {$order->ticket_code} redemption rejected by {$verifier->email}. Reason: {$rejectionReason}",
                actor: $verifier
            );
        }

        // Return sanitized ticket data (no payment details or sensitive PII)
        return [
            'success' => $isValid,
            'valid' => $isValid,
            'already_admitted' => $isAlreadyAdmitted,
            'rejection_reason' => $rejectionReason,
            'ticket' => $this->sanitizeTicketData($order),
        ];
    }

    /**
     * Check ticket-specific restrictions.
     *
     * @return string|null Reason for rejection, or null if no restrictions fail
     */
    private function checkTicketRestrictions(Order $order): ?string
    {
        // Check if ticket has time-based restrictions
        if ($order->checked_in_at && $order->checked_in_at > now()) {
            return 'Ticket has a future admission time restriction.';
        }

        // Check if event is still active
        if ($order->event && $order->event->status !== 'published') {
            return 'Event is not currently active for admission.';
        }

        // A finished event's tickets are keepsakes, never valid for admission again.
        if ($order->event && TicketLifecycle::eventIsOver($order->event)) {
            return 'This event has ended; admission is closed.';
        }

        // Check if ticket has any custom restrictions (stored in ticket_restrictions JSON field)
        if (! empty($order->ticket_restrictions) && is_array($order->ticket_restrictions)) {
            foreach ($order->ticket_restrictions as $restriction) {
                if (isset($restriction['type']) && isset($restriction['value'])) {
                    $failure = $this->evaluateRestriction($restriction);
                    if ($failure) {
                        return $failure;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Evaluate a single ticket restriction.
     *
     * @param  array{type: string, value: mixed}  $restriction
     * @return string|null Reason for rejection, or null if restriction passes
     */
    private function evaluateRestriction(array $restriction): ?string
    {
        return TicketRestrictionEvaluator::failureReason($restriction);
    }

    /**
     * Sanitize ticket data for display.
     * Removes payment details and sensitive personal information.
     */
    private function sanitizeTicketData(Order $order): array
    {
        return [
            'order_number' => $order->order_number,
            'ticket_code' => $order->ticket_code,
            'customer_name' => $order->customer_name,
            'status' => $order->status,
            'checked_in_at' => $order->checked_in_at?->format('Y-m-d H:i:s'),
            // Explicitly excluded: payment_method, total_cents, customer_email, customer_phone
        ];
    }

    /**
     * Validate that a QR token is secure and unguessable.
     *
     * @param  string  $token  The token to validate
     */
    public function isValidSecureToken(string $token): bool
    {
        // Must start with 'tok_' prefix
        if (! str_starts_with($token, 'tok_')) {
            return false;
        }

        // Must be at least 40 characters total (tok_ + 35+ chars of entropy)
        if (strlen($token) < 40) {
            return false;
        }

        // Must contain only URL-safe characters
        if (! preg_match('/^tok_[A-Za-z0-9_-]+$/', $token)) {
            return false;
        }

        return true;
    }

    /**
     * Validate that a QR token has at least 256 bits of cryptographic entropy (tok_ + 64 hex chars).
     */
    public function has256BitEntropy(string $token): bool
    {
        return (bool) preg_match('/^tok_[a-f0-9]{64}$/i', $token);
    }

    /**
     * Generate a new secure ticket token with 256 bits of CSPRNG randomness.
     */
    public static function generateSecureToken(): string
    {
        return Order::generateSecureTicketToken();
    }
}
