<?php

declare(strict_types=1);

namespace Tests\Authorization;

use App\Models\AdminPermission;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\RefundRequest;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Approving or denying a customer's refund request moves money (or closes the claim), so only someone with the
 * refund capability may decide it: a system administrator, or an owner or platform-admin member of the order's
 * organizer. Regression: a delegated administrator with the organizer in scope and payments visibility could decide
 * refund requests, although refund authority must never follow from payment visibility.
 */
class RefundRequestReviewAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Order $order;

    private RefundRequest $refundRequest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Harbour Fry Club', 'slug' => 'harbour-fry-club']);
        $event = Event::create([
            'organizer_id' => $this->organizer->id, 'slug' => 'harbour-fry', 'title' => 'Harbour Fry',
            'date_str' => 'Sunday', 'time_str' => '12:00 PM', 'venue_name' => 'Pier', 'venue_address' => 'Kingston',
            'organizer_name' => $this->organizer->name, 'organizer_phone' => '+18765550000',
            'event_date_iso' => now()->addMonth()->toDateString(), 'currency' => 'USD',
            'advance_order_deadline' => now()->addWeek(), 'status' => 'published',
        ]);
        $buyer = $this->user('buyer@example.test', 'attendee');
        $this->order = Order::withoutGlobalScopes()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $event->id, 'user_id' => $buyer->id,
            'order_number' => 'ORD-REFUND1', 'ticket_code' => 'SFF-REFUND1', 'customer_name' => 'Ada Buyer',
            'email' => $buyer->email, 'customer_phone' => '+18765550111', 'method' => 'cash', 'status' => 'paid',
            'currency' => 'USD', 'subtotal_minor' => 1500, 'total_minor' => 1500, 'amount_paid_minor' => 1500,
            'refunded_minor' => 0, 'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);
        $this->refundRequest = RefundRequest::create([
            'order_id' => $this->order->id, 'user_id' => $buyer->id, 'organizer_id' => $this->organizer->id,
            'amount_minor' => 1500, 'currency' => 'USD', 'reason' => 'Plans changed, cannot attend.', 'status' => RefundRequest::PENDING,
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

    private function member(string $membershipRole): User
    {
        $user = $this->user(uniqid('member').'@example.test', 'event_host');
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $user->id, 'role' => $membershipRole, 'is_active' => true]);

        return $user;
    }

    private function delegatedAdminWithPaymentsAccess(): User
    {
        $admin = $this->user('delegated@example.test', 'admin');
        AdminPermission::create([
            'user_id' => $admin->id, 'scope' => 'assigned_events',
            'can_manage_events' => true, 'can_moderate_content' => true, 'can_support_orders' => true,
            'can_view_payments' => true, 'can_view_reports' => true, 'can_access_audit_logs' => true,
            'assigned_organizer_ids' => [$this->organizer->id],
        ]);

        return $admin->fresh();
    }

    private function review(User $user, string $decision): TestResponse
    {
        return $this->actingAs($user)->post(route('host.refund-requests.review', $this->refundRequest), [
            'decision' => $decision,
            'reason' => 'Reviewed by the payments desk.',
        ]);
    }

    private function assertNothingDecided(): void
    {
        $this->assertSame(RefundRequest::PENDING, $this->refundRequest->fresh()->status);
        $this->assertNull($this->refundRequest->fresh()->reviewed_by);
        $this->assertSame(0, (int) $this->order->fresh()->refunded_minor);
        $this->assertSame('paid', $this->order->fresh()->status);
        $this->assertSame(0, OrderAdjustment::where('order_id', $this->order->id)->count());
    }

    public function test_delegated_admin_with_payments_access_cannot_approve_a_refund(): void
    {
        $this->review($this->delegatedAdminWithPaymentsAccess(), 'approved')->assertForbidden();

        $this->assertNothingDecided();
    }

    public function test_delegated_admin_with_payments_access_cannot_deny_a_refund(): void
    {
        $this->review($this->delegatedAdminWithPaymentsAccess(), 'denied')->assertForbidden();

        $this->assertNothingDecided();
    }

    public function test_supervisor_member_without_refund_authority_cannot_approve_a_refund(): void
    {
        $this->review($this->member('event_supervisor'), 'approved')->assertForbidden();

        $this->assertNothingDecided();
    }

    public function test_event_owner_approval_refunds_the_order(): void
    {
        $owner = $this->member('event_owner');

        $this->review($owner, 'approved')->assertRedirect();

        $this->assertNotSame(RefundRequest::PENDING, $this->refundRequest->fresh()->status);
        $this->assertSame($owner->id, (int) $this->refundRequest->fresh()->reviewed_by);
        $this->assertSame(1500, (int) $this->order->fresh()->refunded_minor);
        $this->assertSame('refunded', $this->order->fresh()->status);
    }
}
