<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Enums\AccountType;
use App\Exceptions\SecurityException;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\TicketResaleListing;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\EventWorkerService;
use App\Services\PointsService;
use App\Services\TicketIssuanceService;
use App\Support\TicketLifecycle;
use App\Support\TicketRestrictionEvaluator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Admission at the event gate: a scanned order or individual ticket is checked (authentic, for this event,
 * within its validity, not revoked or already used, its restrictions met) and admitted, on the order row
 * locked for update so two scanners can never admit the same ticket. Who may scan is decided by the
 * scanner's staff assignment or their role at the organizer (EventWorkerService::managesOrganizer).
 */
final class TicketAdmissionService
{
    /**
     * Scan ticket and record entry while strictly enforcing:
     * 1. Ticket authenticity
     * 2. Event association
     * 3. Validity period
     * 4. Ticket status
     * 5. Duplicate-redemption prevention
     * 6. Authorized redemption
     * And recording successful redemptions and rejection reasons in the audit trail.
     */
    /** @return array<string, mixed> */
    public static function scanAndValidateTicket(
        User $worker,
        Order $order,
        ?string $expectedEventId = null,
        bool $manual = false,
        ?string $requestId = null,
        ?int $admitQuantity = null
    ): array {
        // 6. Authorized redemption check
        $assignment = self::scannerAssignment($worker, $order, $expectedEventId);

        // The check and the admission run on the order row locked for update, so two scanners reading the
        // same ticket at the same moment cannot both admit it: the second waits and then sees the check-in.
        return DB::transaction(function () use ($worker, $order, $expectedEventId, $manual, $assignment, $requestId, $admitQuantity) {
            $locked = Order::query()->withoutGlobalScopes()->where('id', $order->id)->lockForUpdate()->first();
            if ($locked !== null && $locked !== $order) {
                $order->checked_in_at = $locked->checked_in_at;
                $order->checked_in_by = $locked->checked_in_by;
                $order->status = $locked->status;
                $order->check_in_request_id = $locked->check_in_request_id;
                $order->token_revoked_at = $locked->token_revoked_at;
                $order->revocation_reason = $locked->revocation_reason;
            }

            $locked ??= $order;
            if ($requestId !== null && hash_equals((string) $locked->check_in_request_id, $requestId)
                && (int) $locked->checked_in_by === (int) $worker->id && $locked->checked_in_at !== null) {
                try {
                    $replayAdmission = $locked->ticketAdmissionSummary();
                } catch (\Throwable) {
                    $replayAdmission = ['ticket_quantity' => 1, 'ticket_summary' => ''];
                }

                return ['success' => true, 'already_admitted' => false, 'valid' => true, 'replayed' => true,
                    'rejection_reason' => null, 'ticket' => ['order_number' => $locked->order_number,
                        'ticket_code' => $locked->ticket_code, 'customer_name' => $locked->customer_name,
                        'status' => $locked->status, 'checked_in_at' => $locked->checked_in_at->format('Y-m-d H:i:s'),
                        'party_size' => $replayAdmission['ticket_quantity'],
                        'ticket_summary' => $replayAdmission['ticket_summary']]];
            }

            return self::admitLockedTicket($worker, $locked, $order, $expectedEventId, $manual, $assignment, $requestId, null, $admitQuantity);
        });
    }

    /**
     * Scan an individual ticket credential (one unit of a multi-ticket order).
     * Shares every admission rule with the order-level scan; only this ticket's own
     * flag gates entry, so a group can be admitted one person at a time.
     *
     * @return array{success: bool, valid: bool, already_admitted: bool, replayed?: bool, reason_code: ?string, rejection_reason: ?string, ticket: array<string, mixed>}
     */
    public static function scanAndValidateTicketUnit(
        User $worker,
        Ticket $ticket,
        ?string $expectedEventId = null,
        ?string $requestId = null
    ): array {
        $order = $ticket->order()->withoutGlobalScopes()->whereNull('deleted_at')->first();

        if ($order === null) {
            return [
                'success' => false, 'valid' => false, 'already_admitted' => false, 'replayed' => false,
                'reason_code' => 'invalid_ticket', 'rejection_reason' => 'No ticket for this event matches that code.',
                'ticket' => [],
            ];
        }

        $assignment = self::scannerAssignment($worker, $order, $expectedEventId);

        return DB::transaction(function () use ($worker, $ticket, $order, $expectedEventId, $assignment, $requestId) {
            // Lock the order first, then the ticket row — the same order the
            // order-level path takes — so the two paths cannot deadlock.
            $lockedOrder = Order::query()->withoutGlobalScopes()->where('id', $order->id)->lockForUpdate()->first() ?? $order;
            $lockedTicket = Ticket::withoutGlobalScopes()->where('id', $ticket->id)->lockForUpdate()->first() ?? $ticket;

            if ($requestId !== null && $lockedTicket->check_in_request_id !== null
                && hash_equals((string) $lockedTicket->check_in_request_id, (string) $requestId)
                && (int) $lockedTicket->checked_in_by === (int) $worker->id && $lockedTicket->checked_in_at !== null) {
                return ['success' => true, 'already_admitted' => false, 'valid' => true, 'replayed' => true,
                    'reason_code' => null, 'rejection_reason' => null,
                    'ticket' => ['order_number' => $lockedOrder->order_number,
                        'ticket_code' => $lockedOrder->ticket_code, 'customer_name' => $lockedOrder->customer_name,
                        'status' => $lockedOrder->status, 'checked_in_at' => $lockedTicket->checked_in_at->format('Y-m-d H:i:s'),
                        'party_size' => 1, 'ticket_summary' => 'Individual ticket #'.(int) $lockedTicket->serial,
                        'admission_scope' => 'ticket', 'ticket_serial' => (int) $lockedTicket->serial,
                        'tickets_remaining' => app(TicketIssuanceService::class)->outstandingCount($lockedOrder)]];
            }

            return self::admitLockedTicket($worker, $lockedOrder, $order, $expectedEventId, false, $assignment, $requestId, $lockedTicket);
        });
    }

    /**
     * Resolve the worker's assignment on the order's organizer/event and enforce the
     * scan permission. Returns the assignment (null for hosts/admins) or throws.
     */
    private static function scannerAssignment(User $worker, Order $order, ?string $expectedEventId): ?EventWorkerAssignment
    {
        $scanningEventId = $expectedEventId ?? $order->event_id;
        $assignment = EventWorkerAssignment::where('user_id', $worker->id)
            ->where('organizer_id', (string) $order->organizer_id)
            ->where(fn ($q) => $q->where('event_id', $scanningEventId)->orWhereNull('event_id'))
            ->where('is_active', true)
            ->first();

        // Any host account used to pass here, whichever organizer it belonged to; now only this event's organizer.
        $canScan = $worker->hasRole(AccountType::SYSTEM_ADMIN) ||
            EventWorkerService::managesOrganizer($worker, (string) $order->organizer_id) ||
            ($assignment && $assignment->canPerform('scan_qr_tickets'));

        if (! $canScan) {
            AuditLogService::log(
                action: 'ticket_redemption_rejected',
                targetEntity: 'orders',
                targetId: (string) $order->id,
                details: "Unauthorized redemption attempt by worker {$worker->email} on ticket {$order->ticket_code}.",
                actor: $worker
            );
            throw new SecurityException("Unauthorized: Worker {$worker->email} is not permitted to scan tickets.");
        }

        return $assignment;
    }

    /**
     * @param  Order  $locked  The order row as read under the lock (the same object as $order outside a database)
     * @param  Order  $order  The caller's copy, kept in step with the admission
     */
    /** @return array<string, mixed> */
    private static function admitLockedTicket(
        User $worker,
        Order $locked,
        Order $order,
        ?string $expectedEventId,
        bool $manual,
        ?EventWorkerAssignment $assignment,
        ?string $requestId,
        ?Ticket $ticketUnit = null,
        ?int $admitQuantity = null
    ): array {
        // 1. Authenticity check: Genuine ticket code & order number must exist
        $isAuthentic = ! empty($order->ticket_code) && ! empty($order->order_number);
        $rejectionReason = null;
        $reasonCode = null;

        // 2. Event association check
        $isEventMatched = true;
        if ($expectedEventId !== null && (string) $order->event_id !== (string) $expectedEventId) {
            $isEventMatched = false;
            $reasonCode = 'wrong_event';
            $rejectionReason = "Event association mismatch: Ticket belongs to event {$order->event_id}, not {$expectedEventId}.";
        }

        // 3. Validity period check (completed food handover must never invalidate gate admission)
        $isPeriodValid = true;
        if ($order->status === 'expired') {
            $isPeriodValid = false;
            $reasonCode = $reasonCode ?? 'ticket_expired';
            $rejectionReason = $rejectionReason ?? 'Ticket validity window has expired or event is closed.';
        }

        // 3b. Admission window: the gate opens at doors_open_time (or the event start) and closes at the event end.
        $admissionEvent = $order->event ?? Event::withoutGlobalScopes()->find($order->event_id);
        if ($admissionEvent) {
            $tz = (string) ($admissionEvent->timezone ?: 'America/New_York');
            $localDate = $admissionEvent->starts_at?->copy()->setTimezone($tz)->format('Y-m-d')
                ?? ($admissionEvent->event_date_iso ? Carbon::parse((string) $admissionEvent->event_date_iso)->format('Y-m-d') : null);
            $gateOpensAt = null;
            if ($localDate && $admissionEvent->doors_open_time) {
                $gateOpensAt = Carbon::createFromFormat('Y-m-d H:i', "{$localDate} {$admissionEvent->doors_open_time}", $tz);
            }
            $gateOpensAt ??= $admissionEvent->starts_at;

            if ($gateOpensAt && now()->lt($gateOpensAt)) {
                $isPeriodValid = false;
                $reasonCode = $reasonCode ?? 'event_not_open';
                $rejectionReason = $rejectionReason ?? 'Admission has not opened yet — doors open at '.$gateOpensAt->copy()->setTimezone($tz)->format('g:i A T').'.';
            } elseif ($admissionEvent->ends_at && now()->gt($admissionEvent->ends_at)) {
                $isPeriodValid = false;
                $reasonCode = $reasonCode ?? 'event_not_open';
                $rejectionReason = $rejectionReason ?? 'This event has ended; admission is closed.';
            }
        }

        // 4. Revocation and Ticket status check (must not be revoked, and must be paid or confirmed)
        $isNotRevoked = $order->token_revoked_at === null && ! in_array($order->status, ['refunded', 'rejected', 'cancelled', 'expired'], true);
        if (! $isNotRevoked) {
            $revReason = $order->revocation_reason ?: "status: {$order->status}";
            $reasonCode = $reasonCode ?? 'ticket_revoked';
            // A revoked QR says so; a refunded, cancelled or rejected order names its status.
            $rejectionReason = $rejectionReason ?? ($order->token_revoked_at !== null
                ? "Ticket has been revoked ({$revReason})."
                : "Invalid ticket status: {$order->status}. This ticket is no longer valid for entry.");
        }

        $isPaymentSettled = $order->isPaymentSettled();
        $isStatusValid = $isNotRevoked && $isPaymentSettled;
        if (! $isPaymentSettled) {
            $reasonCode = $reasonCode ?? 'payment_pending';
            $rejectionReason = $rejectionReason ?? "Invalid ticket status: {$order->status}. Must be confirmed or paid.";
        }

        // 4b. A finished event with no end time set still closes (App\Support\TicketLifecycle): its tickets are
        // keepsakes now and never admit anyone. Checked after the ticket's own status, which is the more specific reason.
        if ($admissionEvent && ! $admissionEvent->ends_at && TicketLifecycle::eventIsOver($admissionEvent)) {
            $isPeriodValid = false;
            $reasonCode = $reasonCode ?? 'event_not_open';
            $rejectionReason = $rejectionReason ?? 'This event has ended; admission is closed.';
        }

        // 5. Duplicate-redemption prevention check — per-ticket for individual
        // credentials, per-order for the group credential.
        $admittedAt = $ticketUnit !== null ? $ticketUnit->checked_in_at : $order->checked_in_at;
        $isAlreadyAdmitted = $ticketUnit !== null ? $ticketUnit->isAdmitted() : ! empty($order->checked_in_at);
        if ($isAlreadyAdmitted) {
            $checkInStr = $admittedAt instanceof \DateTimeInterface
                ? $admittedAt->format('Y-m-d H:i:s')
                : (string) $admittedAt;
            $reasonCode = $reasonCode ?? 'already_admitted';
            $rejectionReason = $rejectionReason ?? "Duplicate redemption prevented: Ticket was already admitted at {$checkInStr}.";
        }

        // 5a. A ticket listed for (or sold through) official resale admits nobody: the seller gave it up.
        if ($ticketUnit !== null && TicketResaleListing::blocksAdmission((string) $ticketUnit->id)) {
            $isStatusValid = false;
            $reasonCode = $reasonCode ?? 'resale_listed';
            $rejectionReason = $rejectionReason ?? 'This ticket was listed for resale by its holder and is no longer valid for entry.';
        }

        // 5b. Entry restrictions: per-ticket windows (timed-entry slots frozen at
        // issuance) apply to an individual credential; order-level restrictions apply
        // to the group credential. Group scans additionally skip tickets whose own
        // window is closed inside admitAdmittable().
        $restrictionFailure = TicketRestrictionEvaluator::firstFailure(array_merge(
            is_array($ticketUnit?->restrictions) ? $ticketUnit->restrictions : [],
            is_array($order->ticket_restrictions) ? $order->ticket_restrictions : [],
        ));
        if ($restrictionFailure !== null) {
            $isPeriodValid = false;
            $reasonCode = $reasonCode ?? 'entry_window';
            $rejectionReason = $rejectionReason ?? $restrictionFailure;
        }

        // Group credential on a ticketed order: when every outstanding ticket sits
        // outside its own entry window, reject rather than silently admit nobody.
        if ($ticketUnit === null && $isPeriodValid && $isStatusValid && ! $isAlreadyAdmitted) {
            $groupIssuance = app(TicketIssuanceService::class);
            if ($groupIssuance->orderHasTickets($order)
                && $groupIssuance->outstandingCount($order) > 0
                && $groupIssuance->admittableOutstandingCount($order) === 0) {
                $isPeriodValid = false;
                $reasonCode = $reasonCode ?? 'entry_window';
                $rejectionReason = $rejectionReason ?? 'None of this order\'s tickets are inside their admission window right now.';
            }
        }

        $isSuccess = $isAuthentic && $isEventMatched && $isPeriodValid && $isStatusValid && ! $isAlreadyAdmitted;

        $admittedNow = 0;
        if ($isSuccess) {
            $issuance = app(TicketIssuanceService::class);

            if ($ticketUnit !== null) {
                // Individual credential: admit only this ticket. The order-level
                // check-in completes once its last outstanding ticket is admitted.
                $ticketUnit->checked_in_at = now();
                $ticketUnit->checked_in_by = $worker->id;
                $ticketUnit->check_in_request_id = $requestId;
                $ticketUnit->save();
                $admittedNow = 1;

                if ($issuance->outstandingCount($locked) === 0 && $locked->checked_in_at === null) {
                    $locked->checked_in_at = now();
                    $locked->checked_in_by = $worker->id;
                    $locked->check_in_request_id = $requestId;
                    $locked->save();
                }
            } elseif ($admitQuantity !== null && $issuance->orderHasTickets($locked)) {
                // Partial group check-in: admit up to $admitQuantity remaining seats now;
                // leave the order open until its final seat is admitted.
                $admittedNow = $issuance->admitAdmittable($locked, $admitQuantity, (int) $worker->id, $requestId);
                if ($issuance->outstandingCount($locked) === 0 && $locked->checked_in_at === null) {
                    $locked->checked_in_at = now();
                    $locked->checked_in_by = $worker->id;
                    $locked->check_in_request_id = $requestId;
                    $locked->save();
                }
            } else {
                $locked->checked_in_at = now();
                $locked->checked_in_by = $worker->id;
                $locked->check_in_request_id = $requestId;
                $locked->save();

                // Orders with per-ticket credentials admit every outstanding ticket,
                // so the group credential still works as a whole-order pass.
                if ($issuance->orderHasTickets($locked)) {
                    $admittedNow = $issuance->admitAdmittable($locked, null, (int) $worker->id, $requestId);
                } else {
                    $admittedNow = $locked->ticketAdmissionSummary()['ticket_quantity'];
                }
            }

            if ($locked !== $order) {
                $order->checked_in_at = $locked->checked_in_at;
                $order->checked_in_by = $locked->checked_in_by;
                $order->check_in_request_id = $locked->check_in_request_id;
            }

            AuditLogService::log(
                action: 'ticket_redemption_verified',
                targetEntity: $ticketUnit !== null ? 'tickets' : 'orders',
                targetId: (string) ($ticketUnit->id ?? $order->id),
                details: ($ticketUnit !== null
                        ? "Individual ticket #{$ticketUnit->serial} for Order #{$order->order_number}"
                        : "Ticket {$order->ticket_code} (Order #{$order->order_number})")
                    ." successfully verified and redeemed by {$worker->email}"
                    .($manual ? ' using a typed code (manual check).' : ' by QR.'),
                actor: $worker
            );

            // Loyalty: attendance points (idempotent per order) — a per-ticket scan
            // only earns them once the order's last ticket is admitted.
            if ($ticketUnit === null || $locked->checked_in_at !== null) {
                try {
                    app(PointsService::class)->awardForAttendance($order->fresh(['user', 'event']) ?? $order);
                } catch (\Throwable $e) {
                    Log::warning('rewards.attendance_award_failed', [
                        'order_id' => $order->id, 'error' => $e->getMessage(),
                    ]);
                }
            }
        } else {
            AuditLogService::log(
                action: 'ticket_redemption_rejected',
                targetEntity: $ticketUnit !== null ? 'tickets' : 'orders',
                targetId: (string) ($ticketUnit->id ?? $order->id),
                details: "Ticket {$order->ticket_code} redemption rejected by {$worker->email}. Reason: {$rejectionReason}",
                actor: $worker
            );
        }

        // Party size and tier summary for the gate: an individual credential admits
        // exactly one guest; the group credential admits the order's full party.
        $admission = $order->ticketAdmissionSummary();
        $partySize = $ticketUnit !== null ? 1 : $admission['ticket_quantity'];
        $ticketSummary = $ticketUnit !== null
            ? 'Individual ticket #'.(int) $ticketUnit->serial
            : $admission['ticket_summary'];

        // Prepare raw order array
        $orderData = [
            'order_number' => $order->order_number,
            'ticket_code' => $order->ticket_code,
            'customer_name' => $order->customer_name,
            'customer_email' => $order->email,
            'customer_phone' => $order->customer_phone,
            'status' => $order->status,
            'payment_method' => $order->method,
            'total_cents' => (int) $order->total_minor,
            'checked_in_at' => ($ticketUnit !== null ? $ticketUnit->checked_in_at : $order->checked_in_at)?->format('Y-m-d H:i:s'),
            'party_size' => $partySize,
            'ticket_summary' => $ticketSummary,
            'admission_scope' => $ticketUnit !== null ? 'ticket' : 'order',
            'ticket_serial' => $ticketUnit?->serial !== null ? (int) $ticketUnit->serial : null,
            'admitted_now' => $isSuccess ? $admittedNow : 0,
            'tickets_remaining' => $isSuccess && ($ticketUnit !== null || app(TicketIssuanceService::class)->orderHasTickets($locked))
                ? app(TicketIssuanceService::class)->outstandingCount($locked)
                : null,
        ];

        // Sanitize strictly based on worker role!
        // Ticket Checker MUST NOT receive payment details, card/transfer ref, or unnecessary PII
        if ($assignment) {
            $sanitizedData = $assignment->sanitizeOrder($orderData);
        } else {
            $sanitizedData = $orderData;
        }

        return [
            'success' => $isSuccess,
            'replayed' => false,
            'already_admitted' => $isAlreadyAdmitted,
            'valid' => $isSuccess,
            'reason_code' => $isSuccess ? null : ($reasonCode ?? 'invalid_ticket'),
            'rejection_reason' => $rejectionReason,
            'ticket' => $sanitizedData,
        ];
    }
}
