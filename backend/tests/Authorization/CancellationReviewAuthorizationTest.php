<?php

declare(strict_types=1);

namespace Tests\Authorization;

use App\Models\AdminPermission;
use App\Models\CancellationRequest;
use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Deciding a cancellation request cancels the order (returning its stock) or opens the manual-refund step, so only
 * someone with the refund capability may decide it or see the review queue: a system administrator, or an owner or
 * platform-admin member of the order's organizer. Regression: a delegated administrator with the organizer in scope
 * and payments visibility could decide cancellations, although refund authority must never follow from payment
 * visibility.
 */
class CancellationReviewAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Order $order;

    private CancellationRequest $cancellation;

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
            'order_number' => 'ORD-CANCEL1', 'ticket_code' => 'SFF-CANCEL1', 'customer_name' => 'Ada Buyer',
            'email' => $buyer->email, 'customer_phone' => '+18765550111', 'method' => 'cash', 'status' => 'awaiting_payment',
            'currency' => 'USD', 'subtotal_minor' => 1500, 'total_minor' => 1500, 'amount_paid_minor' => 0,
            'refunded_minor' => 0, 'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);
        $this->cancellation = CancellationRequest::withoutGlobalScopes()->forceCreate([
            'id' => (string) Str::uuid(), 'order_id' => $this->order->id, 'organizer_id' => $this->organizer->id,
            'requested_by' => $buyer->id, 'status' => 'pending', 'customer_reason' => 'Plans changed.', 'requested_at' => now(),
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

    private function eventOwner(): User
    {
        $owner = $this->user('owner@example.test', 'event_host');
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $owner->id, 'role' => 'event_owner', 'is_active' => true]);

        return $owner;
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
        return $this->actingAs($user)->post(route('host.cancellations.review', $this->cancellation->id), [
            'decision' => $decision,
            'reason' => 'Reviewed by the payments desk.',
        ]);
    }

    private function assertNothingDecided(): void
    {
        $cancellation = CancellationRequest::withoutGlobalScopes()->findOrFail($this->cancellation->id);
        $this->assertSame('pending', $cancellation->status);
        $this->assertNull($cancellation->reviewed_by);
        $this->assertSame('awaiting_payment', $this->order->fresh()->status);
    }

    public function test_delegated_admin_with_payments_access_cannot_approve_a_cancellation(): void
    {
        $this->review($this->delegatedAdminWithPaymentsAccess(), 'approved')->assertForbidden();

        $this->assertNothingDecided();
    }

    public function test_delegated_admin_with_payments_access_cannot_reject_a_cancellation(): void
    {
        $this->review($this->delegatedAdminWithPaymentsAccess(), 'rejected')->assertForbidden();

        $this->assertNothingDecided();
    }

    public function test_delegated_admin_with_payments_access_does_not_see_the_cancellation_review_queue(): void
    {
        $this->actingAs($this->delegatedAdminWithPaymentsAccess())
            ->getJson(route('api.operations.cancellations.index'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_event_owner_sees_the_queue_and_approval_cancels_the_unpaid_order(): void
    {
        $owner = $this->eventOwner();

        $this->actingAs($owner)->getJson(route('api.operations.cancellations.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->cancellation->id);

        $this->review($owner, 'approved')->assertRedirect();

        $cancellation = CancellationRequest::withoutGlobalScopes()->findOrFail($this->cancellation->id);
        $this->assertSame('approved', $cancellation->status);
        $this->assertSame($owner->id, (int) $cancellation->reviewed_by);
        $this->assertSame('cancelled', $this->order->fresh()->status);
    }
}
