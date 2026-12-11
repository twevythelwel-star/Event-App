<?php

declare(strict_types=1);

namespace Tests\Authorization;

use App\Models\AdminPermission;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * The full OrderPolicy matrix: every ability for every kind of account that can reach an order.
 *
 * Who runs the order's event (a system administrator, or an active owner, platform admin or supervisor membership
 * of its organizer) handles its money without a staff assignment. Event staff act only through a live assignment to
 * the order's own event, within their role. Delegated administrators may only look, within scope and with the
 * payments flag. Refunds and item changes are never delegated to staff or administrators.
 */
class OrderPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const ABILITIES = ['view', 'recordCashPayment', 'verifyPayment', 'issueRefund', 'modifyItems'];

    private Organizer $organizer;

    private Event $event;

    private User $buyer;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Harbour Fry Club', 'slug' => 'harbour-fry-club']);
        $this->event = $this->eventFor($this->organizer, 'harbour-fry');
        $this->buyer = $this->user('buyer@example.test', 'attendee');
        $this->order = Order::withoutGlobalScopes()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'user_id' => $this->buyer->id,
            'order_number' => 'ORD-POLICY1', 'ticket_code' => 'SFF-POLICY1', 'customer_name' => 'Ada Buyer',
            'email' => 'buyer@example.test', 'customer_phone' => '+18765550111', 'method' => 'cash', 'status' => 'awaiting_payment',
            'currency' => 'USD', 'subtotal_minor' => 2500, 'total_minor' => 2500, 'amount_paid_minor' => 0,
            'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);
    }

    private function eventFor(Organizer $organizer, string $slug): Event
    {
        return Event::create([
            'organizer_id' => $organizer->id, 'slug' => $slug, 'title' => $slug,
            'date_str' => 'Sunday', 'time_str' => '12:00 PM', 'venue_name' => 'Pier', 'venue_address' => 'Kingston',
            'organizer_name' => $organizer->name, 'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(), 'status' => 'published',
        ]);
    }

    private function user(string $email, ?string $role): User
    {
        $user = User::create(['name' => $email, 'email' => $email, 'password' => bcrypt('password'), 'status' => 'active']);
        if ($role !== null) {
            UserRole::create(['user_id' => $user->id, 'role' => $role, 'is_active' => true, 'assigned_at' => now()]);
        }

        return $user;
    }

    private function member(Organizer $organizer, string $membershipRole, ?string $accountRole = 'event_host'): User
    {
        $user = $this->user(uniqid('member').'@example.test', $accountRole);
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $user->id, 'role' => $membershipRole, 'is_active' => true]);

        return $user;
    }

    /** @param list<string> $organizers */
    private function delegatedAdmin(bool $canViewPayments, array $organizers): User
    {
        $admin = $this->user(uniqid('admin').'@example.test', 'admin');
        AdminPermission::create([
            'user_id' => $admin->id, 'scope' => 'assigned_events',
            'can_manage_events' => true, 'can_moderate_content' => true, 'can_support_orders' => true,
            'can_view_payments' => $canViewPayments, 'can_view_reports' => true, 'can_access_audit_logs' => true,
            'assigned_organizer_ids' => $organizers,
        ]);

        return $admin->fresh();
    }

    /** @param list<string>|null $customPermissions */
    private function staff(string $workerRole, ?Event $event = null, array $attributes = [], ?array $customPermissions = null): EventWorkerAssignment
    {
        $event ??= $this->event;

        return EventWorkerAssignment::create($attributes + [
            'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
            'user_id' => $this->user(uniqid('staff').'@example.test', null)->id,
            'worker_role' => $workerRole, 'status' => 'active', 'is_active' => true,
            'starts_at' => now()->subHour(), 'expires_at' => now()->addHours(6),
            'custom_permissions' => $customPermissions,
        ]);
    }

    /** @param list<string> $allowed the abilities this account must have; every other ability must be refused */
    private function assertAbilities(User $user, array $allowed, string $who, ?EventWorkerAssignment $assignment = null): void
    {
        $gate = Gate::forUser($user);
        foreach (self::ABILITIES as $ability) {
            $this->assertSame(in_array($ability, $allowed, true), $gate->allows($ability, [$this->order, $assignment]), "{$who}: {$ability}");
        }
    }

    private function assertStaffAbilities(EventWorkerAssignment $assignment, array $allowed, string $who): void
    {
        $this->assertAbilities($assignment->user, $allowed, $who, $assignment);
    }

    public function test_system_administrator_may_do_everything(): void
    {
        $this->assertAbilities($this->user('root@example.test', 'system_admin'), self::ABILITIES, 'system admin');
    }

    public function test_owner_of_the_events_organizer_may_do_everything(): void
    {
        $this->assertAbilities($this->member($this->organizer, 'event_owner'), self::ABILITIES, 'event owner');
    }

    public function test_supervisor_member_of_the_organizer_may_do_everything(): void
    {
        $this->assertAbilities($this->member($this->organizer, 'event_supervisor'), self::ABILITIES, 'supervisor member');
    }

    public function test_host_of_another_organizer_is_refused_everything(): void
    {
        $other = Organizer::create(['name' => 'Other Club', 'slug' => 'other-club']);

        $this->assertAbilities($this->member($other, 'event_owner'), [], 'other host');
    }

    public function test_payment_verifier_member_without_an_assignment_is_refused_everything(): void
    {
        $this->assertAbilities($this->member($this->organizer, 'payment_verifier'), [], 'payment verifier member');
    }

    public function test_organizer_owner_without_a_host_account_handles_money_but_cannot_refund_or_edit(): void
    {
        $owner = $this->member($this->organizer, 'event_owner', accountRole: null);

        $this->assertAbilities($owner, ['recordCashPayment', 'verifyPayment'], 'owner without host role');
    }

    public function test_buyer_may_only_view_their_own_order(): void
    {
        $this->assertAbilities($this->buyer, ['view'], 'buyer');
    }

    public function test_another_attendee_is_refused_everything(): void
    {
        $this->assertAbilities($this->user('stranger@example.test', 'attendee'), [], 'other attendee');
    }

    public function test_delegated_admin_with_payments_access_in_scope_may_only_view(): void
    {
        $this->assertAbilities($this->delegatedAdmin(true, [$this->organizer->id]), ['view'], 'delegated admin in scope');
    }

    public function test_delegated_admin_without_payments_access_is_refused_everything(): void
    {
        $this->assertAbilities($this->delegatedAdmin(false, [$this->organizer->id]), [], 'delegated admin without payments');
    }

    public function test_delegated_admin_outside_their_organizers_is_refused_everything(): void
    {
        $other = Organizer::create(['name' => 'Other Club', 'slug' => 'other-club']);

        $this->assertAbilities($this->delegatedAdmin(true, [$other->id]), [], 'delegated admin out of scope');
    }

    public function test_payment_clerk_on_the_event_may_view_and_take_payments_only(): void
    {
        $this->assertStaffAbilities($this->staff('payment_clerk'), ['view', 'recordCashPayment', 'verifyPayment'], 'payment clerk');
    }

    public function test_event_supervisor_assignment_may_view_and_verify_but_not_take_cash(): void
    {
        $this->assertStaffAbilities($this->staff('event_supervisor'), ['view', 'verifyPayment'], 'supervisor assignment');
    }

    public function test_ticket_checker_and_food_worker_are_refused_everything(): void
    {
        $this->assertStaffAbilities($this->staff('ticket_checker'), [], 'ticket checker');
        $this->assertStaffAbilities($this->staff('food_station_worker'), [], 'food station worker');
    }

    public function test_custom_worker_has_only_the_permissions_granted(): void
    {
        $granted = $this->staff('custom_restricted_worker', customPermissions: ['view_relevant_orders', 'verify_payments']);
        $bare = $this->staff('custom_restricted_worker', customPermissions: []);

        $this->assertStaffAbilities($granted, ['view', 'verifyPayment'], 'custom worker with grants');
        $this->assertStaffAbilities($bare, [], 'custom worker without grants');
    }

    public function test_staff_assigned_to_another_event_are_refused_everything(): void
    {
        $otherEvent = $this->eventFor($this->organizer, 'harbour-fry-encore');

        $this->assertStaffAbilities($this->staff('payment_clerk', $otherEvent), [], 'clerk on another event');
    }

    public function test_staff_outside_a_live_assignment_are_refused_everything(): void
    {
        $this->assertStaffAbilities($this->staff('payment_clerk', attributes: ['expires_at' => now()->subMinute()]), [], 'expired clerk');
        $this->assertStaffAbilities($this->staff('payment_clerk', attributes: ['starts_at' => now()->addHour()]), [], 'clerk before shift');
        $this->assertStaffAbilities($this->staff('payment_clerk', attributes: ['revoked_at' => now()->subMinute()]), [], 'revoked clerk');
        $this->assertStaffAbilities($this->staff('payment_clerk', attributes: ['is_active' => false]), [], 'switched-off clerk');
    }
}
