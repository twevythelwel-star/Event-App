<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\EventWorkerRole;
use App\Enums\TenantRole;
use App\Exceptions\SecurityException;
use App\Models\CashPayment;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\OrganizerUser;
use App\Models\StaffClaimCode;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Events\TicketAdmissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EventWorkerService
{
    /**
     * Assign a worker to an event with a specific role, station, and permissions.
     *
     * @param  array<int, string>  $customPermissions  only grantable ones are kept
     */
    public static function assignWorker(
        User $assigner,
        Event $event,
        User $targetUser,
        EventWorkerRole|string $role,
        string $stationAssignment = 'all',
        array $customPermissions = []
    ): EventWorkerAssignment {
        $workerRole = $role instanceof EventWorkerRole ? $role : EventWorkerRole::from($role);

        self::assertMayAppoint($assigner, $event, $workerRole, 'Unauthorized: You do not have permission to manage event workers for this event.');

        $sanitizedCustomPermissions = self::grantablePermissions($workerRole, $customPermissions);

        $assignment = EventWorkerAssignment::updateOrCreate(
            [
                'organizer_id' => $event->organizer_id,
                'event_id' => $event->id,
                'user_id' => $targetUser->id,
            ],
            [
                'worker_role' => $workerRole,
                'station_assignment' => $stationAssignment,
                'custom_permissions' => $sanitizedCustomPermissions,
                'assigned_by' => $assigner->id,
                'is_active' => true,
                'last_active_at' => now(),
            ]
        );

        // Immutable security audit log
        AuditLogService::log(
            action: 'event_worker_assigned',
            targetEntity: 'event_worker_assignments',
            targetId: (string) $assignment->id,
            details: "User {$targetUser->email} assigned as {$workerRole->label()} (station: {$stationAssignment}) by {$assigner->email}.",
            actor: $assigner
        );

        return $assignment;
    }

    /**
     * Scan an order's ticket and record entry (TicketAdmissionService::scanAndValidateTicket).
     *
     * @return array<string, mixed>
     */
    public static function scanAndValidateTicket(
        User $worker,
        Order $order,
        ?string $expectedEventId = null,
        bool $manual = false,
        ?string $requestId = null,
        ?int $admitQuantity = null
    ): array {
        return TicketAdmissionService::scanAndValidateTicket($worker, $order, $expectedEventId, $manual, $requestId, $admitQuantity);
    }

    /**
     * Scan one ticket of a multi-ticket order (TicketAdmissionService::scanAndValidateTicketUnit).
     *
     * @return array<string, mixed>
     */
    public static function scanAndValidateTicketUnit(User $worker, Ticket $ticket, ?string $expectedEventId = null, ?string $requestId = null): array
    {
        return TicketAdmissionService::scanAndValidateTicketUnit($worker, $ticket, $expectedEventId, $requestId);
    }

    /**
     * Create an expiring invitation for a worker to join an event with a specific role.
     *
     * @param  array<string>  $customPermissions
     * @return array{invitation: EventWorkerAssignment, plain_token: string}
     */
    public static function createWorkerInvitation(
        User $host,
        Event $event,
        string $inviteEmail,
        EventWorkerRole|string $role,
        string $stationAssignment = 'all',
        array $customPermissions = [],
        int $expiryHours = 48
    ): array {
        $workerRole = $role instanceof EventWorkerRole ? $role : EventWorkerRole::from($role);

        self::assertMayAppoint($host, $event, $workerRole, 'Unauthorized: You do not have permission to invite workers to this event.');

        $plainToken = bin2hex(random_bytes(32));
        $hashedToken = hash('sha256', $plainToken);

        $sanitizedCustomPermissions = self::grantablePermissions($workerRole, $customPermissions);

        $assignment = EventWorkerAssignment::create([
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'user_id' => null, // Pending acceptance
            'worker_role' => $workerRole,
            'station_assignment' => $stationAssignment,
            'custom_permissions' => $sanitizedCustomPermissions,
            'status' => 'pending_invite',
            'invite_email' => strtolower(trim($inviteEmail)),
            'invitation_token_hash' => $hashedToken,
            'invitation_sent_at' => now(),
            'invitation_expires_at' => (new \DateTimeImmutable)->modify("+{$expiryHours} hours"),
            'assigned_by' => $host->id,
            'is_active' => false,
        ]);

        AuditLogService::log(
            action: 'event_worker_invitation_created',
            targetEntity: 'event_worker_assignments',
            targetId: (string) $assignment->id,
            details: "Worker invitation sent to {$inviteEmail} for role {$workerRole->label()} by {$host->email}.",
            actor: $host
        );

        return [
            'invitation' => $assignment,
            'plain_token' => $plainToken,
        ];
    }

    /**
     * Accept a pending worker invitation using the unhashed token.
     */
    public static function acceptWorkerInvitation(
        User $worker,
        string $plainToken
    ): EventWorkerAssignment {
        $hashedToken = hash('sha256', $plainToken);

        $assignment = EventWorkerAssignment::where('invitation_token_hash', $hashedToken)
            ->where('status', 'pending_invite')
            ->first();

        if (! $assignment) {
            throw new SecurityException('Invalid or expired worker invitation token.');
        }

        if ($assignment->isExpired()) {
            throw new SecurityException('This worker invitation has expired.');
        }

        $assignment->user_id = $worker->id;
        $assignment->status = 'active';
        $assignment->is_active = true;
        $assignment->invitation_accepted_at = now();
        $assignment->last_active_at = now();
        $assignment->save();

        AuditLogService::log(
            action: 'event_worker_invitation_accepted',
            targetEntity: 'event_worker_assignments',
            targetId: (string) $assignment->id,
            details: "User {$worker->email} accepted worker invitation for event ID {$assignment->event_id}.",
            actor: $worker
        );

        return $assignment;
    }

    /**
     * How the actor may manage staff on this event: 'admin' (system administrator), 'host' (an active owner
     * membership of the event's own organizer) or 'supervisor' (a supervisor assignment on this event that is
     * current right now); null when they may not. Holding the host role alone is not enough: it must be this
     * event's organizer.
     */
    public static function staffManagerRole(User $actor, Event $event): ?string
    {
        if ($actor->hasRole(AccountType::SYSTEM_ADMIN)) {
            return 'admin';
        }

        if ($actor->hasRole(AccountType::EVENT_HOST) && OrganizerUser::where('organizer_id', $event->organizer_id)
            ->where('user_id', $actor->id)
            ->where('is_active', true)
            ->where('role', TenantRole::EVENT_OWNER->value)
            ->exists()) {
            return 'host';
        }

        $assignments = EventWorkerAssignment::withoutGlobalScopes()
            ->where('user_id', $actor->id)
            ->where('event_id', $event->id)
            ->where('worker_role', EventWorkerRole::EVENT_SUPERVISOR->value)
            ->get();
        foreach ($assignments as $assignment) {
            if ($assignment->isCurrentlyActive()) {
                return 'supervisor';
            }
        }

        return null;
    }

    public static function revokeWorkerAssignment(
        User $actor,
        EventWorkerAssignment $assignment,
        string $reason = 'Administrative revocation'
    ): bool {
        $event = Event::withoutGlobalScopes()->where('id', $assignment->event_id)->first();
        if (! $event || self::staffManagerRole($actor, $event) === null) {
            throw new SecurityException('Unauthorized: You cannot revoke this worker assignment.');
        }

        $assignment->revoke($actor, $reason);

        AuditLogService::log(
            action: 'event_worker_revoked',
            targetEntity: 'event_worker_assignments',
            targetId: (string) $assignment->id,
            details: "Worker assignment ID {$assignment->id} revoked by {$actor->email}. Reason: {$reason}",
            actor: $actor
        );

        return true;
    }

    /**
     * Enforce strict separation-of-duties boundaries for event workers.
     * Invariants:
     * - A payment collector/clerk who recorded a payment cannot be the sole unverified approver.
     * - Workers must not alter menu/ticket prices or platform settings.
     */
    public static function assertSeparationOfDuties(
        User $worker,
        Order $order,
        string $action
    ): void {
        // Invariant 1: Prohibit altering prices, event ownership, or system settings
        $prohibitedActions = [
            'change_ticket_prices',
            'change_menu_prices',
            'change_event_ownership',
            'access_platform_settings',
            'manage_platform_users',
        ];

        if (in_array($action, $prohibitedActions, true)) {
            throw new SecurityException("Separation of Duties Violation: Event workers are strictly prohibited from performing '{$action}'.");
        }

        // Invariant 2: The worker who collected the cash cannot unilaterally self-approve payment without audit or host review
        if ($action === 'verify_payment') {
            $isCollector = CashPayment::where('order_id', $order->id)
                ->where('received_by_user_id', $worker->id)
                ->exists();

            if ($isCollector && ! $worker->hasRole(AccountType::EVENT_HOST) && ! $worker->hasRole(AccountType::SYSTEM_ADMIN)) {
                throw new SecurityException("Separation of Duties Violation: Worker {$worker->email} recorded this cash payment and cannot be the sole verification authority.");
            }
        }
    }

    /**
     * Create a staff assignment from a single-use staff claim code.
     * Atomically consumes the code and records a pending assignment.
     *
     * @param  array<int, string>  $customPermissions  only grantable ones are kept
     */
    public static function createAssignmentFromClaimCode(
        User $host,
        Event $event,
        string $rawCode,
        EventWorkerRole|string $role,
        string|\DateTimeInterface $startsAt,
        string|\DateTimeInterface $expiresAt,
        string $timezone = 'America/New_York',
        string $stationAssignment = 'all',
        array $customPermissions = []
    ): EventWorkerAssignment {
        $workerRole = $role instanceof EventWorkerRole ? $role : EventWorkerRole::from($role);

        self::assertMayAppoint($host, $event, $workerRole, 'Unauthorized: You do not have permission to assign staff for this event.');

        // Validate claim code
        $preview = StaffClaimCodeService::validateAndPreview($host, $event, $rawCode);
        if (! $preview['valid']) {
            throw new SecurityException($preview['message']);
        }

        /** @var StaffClaimCode $claimCode */
        $claimCode = $preview['claim_code'];
        $targetUser = $claimCode->user;
        if (! $targetUser) {
            throw new SecurityException('Unable to locate account holder associated with this claim code.');
        }

        // Date/Time validation & UTC normalization
        try {
            $tz = new \DateTimeZone($timezone);
        } catch (\Exception $e) {
            $tz = new \DateTimeZone('America/New_York');
        }

        $startDt = $startsAt instanceof \DateTimeInterface
            ? (new \DateTimeImmutable($startsAt->format('Y-m-d H:i:s'), $tz))->setTimezone(new \DateTimeZone('UTC'))
            : (new \DateTimeImmutable((string) $startsAt, $tz))->setTimezone(new \DateTimeZone('UTC'));

        $expireDt = $expiresAt instanceof \DateTimeInterface
            ? (new \DateTimeImmutable($expiresAt->format('Y-m-d H:i:s'), $tz))->setTimezone(new \DateTimeZone('UTC'))
            : (new \DateTimeImmutable((string) $expiresAt, $tz))->setTimezone(new \DateTimeZone('UTC'));

        if ($startDt >= $expireDt) {
            throw new \InvalidArgumentException('Assignment start date/time must precede the expiration date/time.');
        }

        $sanitizedCustomPermissions = self::grantablePermissions($workerRole, $customPermissions);

        // Prevent duplicate active assignment for the same worker on this event
        $existing = EventWorkerAssignment::where('event_id', $event->id)
            ->where('user_id', $targetUser->id)
            ->whereIn('status', ['active', 'scheduled', 'pending_acceptance'])
            ->first();

        if ($existing && ! $existing->isExpired() && ! $existing->isRevoked()) {
            throw new SecurityException('This user already has a pending or active staff assignment for this event.');
        }

        // The code is spent only if the assignment is made: one transaction, so a failure leaves the code usable.
        return DB::transaction(function () use ($claimCode, $host, $event, $targetUser, $workerRole, $stationAssignment, $sanitizedCustomPermissions, $startDt, $expireDt, $timezone): EventWorkerAssignment {
            $claimCode->redeem($host, $event);

            $assignment = EventWorkerAssignment::create([
                'organizer_id' => $event->organizer_id,
                'event_id' => $event->id,
                'user_id' => $targetUser->id,
                'worker_role' => $workerRole,
                'station_assignment' => $stationAssignment,
                'custom_permissions' => $sanitizedCustomPermissions,
                'starts_at' => $startDt->format('Y-m-d H:i:s'),
                'expires_at' => $expireDt->format('Y-m-d H:i:s'),
                'timezone' => $timezone,
                'status' => 'pending_acceptance',
                'assigned_by' => $host->id,
                'is_active' => false, // Inactive until accepted by account holder
            ]);

            AuditLogService::log(
                action: 'staff_assignment_created',
                targetEntity: 'event_worker_assignments',
                targetId: (string) $assignment->id,
                details: "Host {$host->email} assigned {$targetUser->email} as {$workerRole->label()} for event ID {$event->id} (Pending Acceptance).",
                actor: $host
            );

            return $assignment;
        });
    }

    /**
     * Accept a pending staff assignment.
     * Enforces that only the authenticated recipient can accept.
     */
    public static function acceptAssignment(User $worker, int|string $assignmentId): EventWorkerAssignment
    {
        $assignment = EventWorkerAssignment::findOrFail($assignmentId);

        if ((int) $assignment->user_id !== (int) $worker->id) {
            throw new SecurityException('Unauthorized: You can only accept staff assignments issued to your account.');
        }

        if ($assignment->status !== 'pending_acceptance') {
            throw new SecurityException("Cannot accept assignment in '{$assignment->status}' state.");
        }

        if ($assignment->isExpired()) {
            $assignment->status = 'expired';
            $assignment->is_active = false;
            $assignment->save();
            throw new SecurityException('This staff assignment offer has expired.');
        }

        $assignment->accept($worker);

        AuditLogService::log(
            action: 'staff_assignment_accepted',
            targetEntity: 'event_worker_assignments',
            targetId: (string) $assignment->id,
            details: "User {$worker->email} accepted staff assignment as {$assignment->worker_role->label()} for event ID {$assignment->event_id}.",
            actor: $worker
        );

        return $assignment;
    }

    /**
     * Decline a pending staff assignment.
     */
    public static function declineAssignment(User $worker, int|string $assignmentId, string $reason = ''): EventWorkerAssignment
    {
        $assignment = EventWorkerAssignment::findOrFail($assignmentId);

        if ((int) $assignment->user_id !== (int) $worker->id) {
            throw new SecurityException('Unauthorized: You can only decline staff assignments issued to your account.');
        }

        $assignment->decline($worker, $reason);

        AuditLogService::log(
            action: 'staff_assignment_declined',
            targetEntity: 'event_worker_assignments',
            targetId: (string) $assignment->id,
            details: "User {$worker->email} declined staff assignment ID {$assignment->id}. Reason: {$reason}",
            actor: $worker
        );

        return $assignment;
    }

    /**
     * True when the user has an active membership of the organizer in a role that runs its events
     * (platform admin, event owner or supervisor).
     */
    public static function managesOrganizer(User $user, string $organizerId): bool
    {
        if ($organizerId === '') {
            return false;
        }

        $membership = OrganizerUser::where('organizer_id', $organizerId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();
        if (! $membership) {
            return false;
        }

        return $membership->role->canManageEventWorkers();
    }

    /**
     * Independent real-time server-side validation of active assignment and permissions.
     * Enforces start and expiration boundaries on every protected operational call.
     */
    public static function assertActiveAssignmentValid(User $worker, Event $event, string $action): EventWorkerAssignment
    {
        $assignment = self::resolveActiveAssignment($worker, $event);

        // People who run the event act without a staff assignment and are not limited by a staff role.
        if (! self::actsWithoutAssignment($worker, $event) && ! $assignment->canPerform($action)) {
            throw new SecurityException("Access Denied: Your position ({$assignment->worker_role->label()}) is not authorized to perform '{$action}'.");
        }

        return $assignment;
    }

    /**
     * System Administrators, and people who run this event's organizer (owner, platform admin or supervisor
     * membership), act at the event without a staff assignment. Membership is read from organizer_users:
     * users have no organizer_id column, so the old comparison never matched and locked hosts out.
     */
    public static function actsWithoutAssignment(User $worker, Event $event): bool
    {
        return $worker->hasRole(AccountType::SYSTEM_ADMIN) || self::managesOrganizer($worker, (string) $event->organizer_id);
    }

    /**
     * The assignment someone works this event under right now, whatever the action. For a system administrator
     * or someone who runs the event's organizer it is an unsaved supervisor assignment; for staff it is their own
     * current, accepted assignment. Throws when there is none.
     */
    public static function resolveActiveAssignment(User $worker, Event $event): EventWorkerAssignment
    {
        if (self::actsWithoutAssignment($worker, $event)) {
            $fake = new EventWorkerAssignment([
                'event_id' => $event->id,
                'user_id' => $worker->id,
                'worker_role' => EventWorkerRole::EVENT_SUPERVISOR,
                'is_active' => true,
                'status' => 'active',
            ]);

            return $fake;
        }

        $assignment = EventWorkerAssignment::where('user_id', $worker->id)
            ->where('event_id', $event->id)
            ->first();

        if (! $assignment) {
            throw new SecurityException("Unauthorized: No staff assignment found for user {$worker->email} on event '{$event->title}'.");
        }

        if ($assignment->isRevoked()) {
            throw new SecurityException('Access Denied: Your staff assignment for this event has been revoked.');
        }

        if ($assignment->status === 'pending_acceptance') {
            throw new SecurityException('Access Denied: This staff assignment is pending acceptance.');
        }

        if ($assignment->status === 'declined') {
            throw new SecurityException('Access Denied: This staff assignment was declined.');
        }

        if (! $assignment->isStarted()) {
            $startsAtFormatted = $assignment->starts_at instanceof \DateTimeInterface
                ? $assignment->starts_at->format('Y-m-d H:i:s')
                : (string) $assignment->starts_at;
            throw new SecurityException("Access Denied: Your scheduled staff shift has not started yet. Starts at: {$startsAtFormatted}.");
        }

        if ($assignment->isExpired()) {
            // Update status if not yet marked
            if ($assignment->status !== 'expired') {
                $assignment->status = 'expired';
                $assignment->is_active = false;
                $assignment->save();
            }
            throw new SecurityException('Access Denied: Your staff assignment for this event has expired.');
        }

        if (! $assignment->is_active || $assignment->status !== 'active') {
            throw new SecurityException("Access Denied: Staff assignment is not currently active (status: {$assignment->status}).");
        }

        return $assignment;
    }

    /** Permissions a custom restricted worker may be given; anything else asked for is dropped. */
    private const GRANTABLE_PERMISSIONS = [
        'view_relevant_orders',
        'record_cash_received',
        'review_transfer_references',
        'verify_payments',
        'scan_qr_tickets',
        'validate_ticket_status',
        'record_entry',
        'view_assigned_food_items',
        'view_collection_instructions',
        'mark_quantities_collected',
        'see_remaining_quantities',
    ];

    /**
     * The actor must manage staff on this event (staffManagerRole), and a supervisor may not appoint another
     * supervisor: no one can hand out more authority than they hold.
     *
     * @throws SecurityException
     */
    private static function assertMayAppoint(User $actor, Event $event, EventWorkerRole $role, string $unauthorizedMessage): void
    {
        $managerRole = self::staffManagerRole($actor, $event);
        if ($managerRole === null) {
            throw new SecurityException($unauthorizedMessage);
        }
        if ($managerRole === 'supervisor' && $role === EventWorkerRole::EVENT_SUPERVISOR) {
            throw new SecurityException('Privilege Escalation Blocked: Event Supervisors cannot appoint additional Event Supervisors.');
        }
    }

    /**
     * The custom permissions a role may actually be given: only a custom restricted worker takes any, and only
     * from the grantable list, never one its role prohibits.
     *
     * @param  array<int, mixed>  $requested
     * @return list<string>
     */
    private static function grantablePermissions(EventWorkerRole $role, array $requested): array
    {
        if ($role !== EventWorkerRole::CUSTOM_RESTRICTED_WORKER) {
            return [];
        }

        return array_values(array_filter($requested, fn (mixed $permission): bool => is_string($permission)
            && in_array($permission, self::GRANTABLE_PERMISSIONS, true) && ! $role->isProhibited($permission)));
    }
}
