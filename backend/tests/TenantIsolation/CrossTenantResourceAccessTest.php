<?php

declare(strict_types=1);

namespace Tests\TenantIsolation;

use App\Models\AdminPermission;
use App\Models\CancellationRequest;
use App\Models\CashPayment;
use App\Models\Event;
use App\Models\EventPassProduct;
use App\Models\EventSeries;
use App\Models\MenuItem;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\OrganizerUser;
use App\Models\PassPurchase;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\RewardCampaign;
use App\Models\Settlement;
use App\Models\StaffClaimCode;
use App\Models\User;
use App\Models\UserRole;
use App\Services\OrderPlacementService;
use App\Services\Tenancy\TenantBoundary;
use App\Services\TenantContext;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\DemoOrdersSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Every organizer-owned record reached by its own identifier (not through an event route): the demo host, who
 * manages org-kingston-youth only, is refused for each record of another organizer, nothing changes, and no
 * list, report or export shows another organizer's data. The owning organizer still reaches the same records,
 * so each refusal is the tenant boundary and not a malformed request.
 */
class CrossTenantResourceAccessTest extends TestCase
{
    use RefreshDatabase;

    private const OTHER_EVENT = 'evt-hellshire-sunset-fry';

    /** Appears in every record of the other organizer, so a leak in any list or export is visible. */
    private const MARKER = 'ZZOTHERORG';

    private Event $otherEvent;

    private Order $otherOrder;

    private User $otherCustomer;

    /** @var array<string, Model> */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class, DemoOrdersSeeder::class]);

        TenantContext::withoutTenantScope(function (): void {
            $this->otherEvent = Event::with('menuItems')->findOrFail(self::OTHER_EVENT);
            $this->otherCustomer = $this->makeUser('attendee', self::MARKER.' Customer');
            $this->otherOrder = app(OrderPlacementService::class)->placeOrder($this->otherEvent, [
                'customer_name' => self::MARKER.' Customer',
                'customer_phone' => '+1 876 555 0300',
                'method' => 'bank',
                'currency' => 'JMD',
                'payment_reference' => 'JN-0001',
                'sender_name' => self::MARKER.' Customer',
                'items' => [['menu_item_id' => $this->otherEvent->menuItems->firstWhere('pricing_type', 'fixed')->id, 'quantity' => 1]],
            ], $this->otherCustomer)['order'];
            $this->createOtherOrganizerRecords();
        });
    }

    public function test_the_fixtures_belong_to_another_organizer(): void
    {
        foreach ($this->records as $name => $record) {
            if ($record->getAttribute('organizer_id') !== null) {
                $this->assertSame($this->otherEvent->organizer_id, $record->getAttribute('organizer_id'), $name);
            }
        }
        $this->assertNotSame('org-kingston-youth', $this->otherEvent->organizer_id);
    }

    public function test_host_cannot_reach_another_organizers_records_by_identifier(): void
    {
        $host = $this->demoUser('host');
        $leaks = [];

        foreach ($this->directProbes() as [$method, $uri, $payload]) {
            $status = $this->actingAs($host)->json($method, $uri, $payload)->getStatusCode();
            if (! in_array($status, [403, 404], true)) {
                $leaks[] = "{$method} /{$uri} answered {$status}";
            }
        }

        $this->assertSame([], $leaks, "Cross-organizer requests that were not refused:\n".implode("\n", $leaks));
        $this->assertOtherOrganizerRecordsUnchanged();
    }

    public function test_host_web_forms_cannot_change_another_organizers_records(): void
    {
        // Browser form posts (not JSON) take the same paths; a redirect back with an error is not enough proof,
        // so what matters here is that nothing changed.
        $host = $this->demoUser('host');
        foreach ($this->directProbes() as [$method, $uri, $payload]) {
            if ($method !== 'GET') {
                $this->actingAs($host)->call($method, '/'.$uri, $payload);
            }
        }

        $this->assertOtherOrganizerRecordsUnchanged();
    }

    public function test_no_list_report_or_export_shows_another_organizers_data(): void
    {
        $host = $this->demoUser('host');
        $leaks = [];

        foreach ($this->listings() as $uri) {
            foreach ([true, false] as $json) {
                $response = $json ? $this->actingAs($host)->getJson($uri) : $this->actingAs($host)->get($uri);
                $body = $response->baseResponse instanceof StreamedResponse
                    ? $response->streamedContent()
                    : (string) $response->getContent();
                foreach ($this->otherOrganizerMarkers() as $what => $marker) {
                    if ($marker !== '' && str_contains($body, $marker)) {
                        $leaks[] = ($json ? 'JSON ' : 'HTML ')."{$uri} shows the other organizer's {$what}";
                    }
                }
            }
        }

        $this->assertSame([], $leaks, implode("\n", $leaks));
    }

    public function test_the_owning_organizer_reaches_the_same_records(): void
    {
        $owner = $this->makeUser('event_host', 'Other Owner');
        OrganizerUser::create(['organizer_id' => $this->otherEvent->organizer_id, 'user_id' => $owner->id, 'role' => 'event_owner', 'is_active' => true]);

        $this->actingAs($owner)->getJson('/api/v1/host/settlements/'.$this->records['settlement']->id)->assertOk();
        $this->actingAs($owner)->getJson('/api/v1/host/reward-campaigns/'.$this->records['campaign']->id.'/analytics')->assertOk();
        $this->actingAs($owner)->get('/event-series/'.$this->records['series']->id)->assertOk();
        $this->actingAs($owner)->get('/host/audience/customers/'.$this->otherCustomer->id)->assertOk();
        $this->actingAs($owner)->post('/host/passes/products/'.$this->records['passProduct']->id.'/toggle')->assertRedirect();
        $this->assertFalse((bool) $this->records['passProduct']->fresh()->is_active);
    }

    public function test_the_boundary_keeps_each_administrators_intended_reach(): void
    {
        $boundary = app(TenantBoundary::class);
        $other = (string) $this->otherEvent->organizer_id;

        $systemAdmin = $this->makeAdmin('system_admin');
        $platformAdmin = $this->makeAdmin('admin', scope: 'all');
        $inScope = $this->makeAdmin('admin', organizers: [$other]);
        $outOfScope = $this->makeAdmin('admin', organizers: ['org-kingston-youth']);
        $suspended = $this->makeAdmin('admin', organizers: [$other]);
        $suspended->forceFill(['status' => 'suspended'])->save();

        $this->assertTrue($boundary->allowsOrganizer($systemAdmin, $other), 'system administrator');
        $this->assertTrue($boundary->allowsOrganizer($platformAdmin, $other), 'platform-wide administrator');
        $this->assertTrue($boundary->allowsOrganizer($inScope, $other), 'administrator assigned this organizer');
        $this->assertTrue($boundary->allowsEvent($inScope, $this->otherEvent), 'administrator assigned this organizer, by event');
        $this->assertFalse($boundary->allowsOrganizer($outOfScope, $other), 'administrator assigned another organizer');
        $this->assertFalse($boundary->allowsEvent($outOfScope, $this->otherEvent), 'administrator assigned another organizer, by event');
        $this->assertFalse($boundary->allowsOrganizer($suspended->fresh(), $other), 'suspended administrator');
        $this->assertFalse($boundary->allowsOrganizer($this->demoUser('host'), $other), 'host of another organizer');
    }

    public function test_system_administrator_reaches_another_organizers_records_by_identifier(): void
    {
        $admin = $this->makeAdmin('system_admin');

        $this->actingAs($admin)->getJson('/api/v1/host/settlements/'.$this->records['settlement']->id)->assertOk();
        $this->actingAs($admin)->get('/event-series/'.$this->records['series']->id)->assertOk();
        $this->actingAs($admin)->get('/admin/console/orders/'.$this->otherOrder->id)->assertOk();
        $this->actingAs($admin)->get('/admin/console/events/'.self::OTHER_EVENT)->assertOk();
    }

    public function test_scoped_administrator_is_refused_outside_their_organizers(): void
    {
        $outOfScope = $this->makeAdmin('admin', ['can_support_orders' => true, 'can_manage_events' => true, 'can_view_payments' => true],
            ['org-kingston-youth']);
        $leaks = [];

        foreach ($this->directProbes() as [$method, $uri, $payload]) {
            $status = $this->actingAs($outOfScope)->json($method, $uri, $payload)->getStatusCode();
            if (! in_array($status, [403, 404], true)) {
                $leaks[] = "{$method} /{$uri} answered {$status}";
            }
        }
        foreach (['/admin/console/orders/'.$this->otherOrder->id, '/admin/console/events/'.self::OTHER_EVENT] as $uri) {
            $status = $this->actingAs($outOfScope)->get($uri)->getStatusCode();
            if (! in_array($status, [403, 404], true)) {
                $leaks[] = "GET {$uri} answered {$status}";
            }
        }

        $this->assertSame([], $leaks, "Out-of-scope administrator requests that were not refused:\n".implode("\n", $leaks));
        $this->assertOtherOrganizerRecordsUnchanged();
    }

    public function test_scoped_administrator_reaches_their_organizers_records_in_the_console(): void
    {
        $inScope = $this->makeAdmin('admin', ['can_view_payments' => true, 'can_manage_events' => true],
            [(string) $this->otherEvent->organizer_id]);

        $this->actingAs($inScope)->get('/admin/console/orders/'.$this->otherOrder->id)->assertOk();
        $this->actingAs($inScope)->get('/admin/console/events/'.self::OTHER_EVENT)->assertOk();
    }

    /**
     * Every route that takes an organizer-owned record's identifier, filled in with the other organizer's record and a
     * payload that passes validation, so the refusal must come from ownership.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function directProbes(): array
    {
        $r = $this->records;
        $slug = $this->otherEvent->slug;
        $menuItem = $this->otherEvent->menuItems->first();
        $menuPayload = ['name' => 'Hijacked dish', 'category' => 'Food', 'pricing_type' => 'fixed', 'price_usd' => 5];

        return [
            ['PATCH', 'api/v1/host/reward-campaigns/'.$r['campaign']->id, ['name' => 'Hijacked']],
            ['PATCH', 'host/reward-campaigns/'.$r['campaign']->id, ['name' => 'Hijacked']],
            ['GET', 'api/v1/host/reward-campaigns/'.$r['campaign']->id.'/analytics', []],
            ['GET', 'api/v1/host/settlements/'.$r['settlement']->id, []],
            ['POST', 'api/v1/operations/cancellation-requests/'.$r['pendingCancellation']->id.'/review', ['decision' => 'approved', 'reason' => 'Hijacked']],
            ['POST', 'host/cancellation-requests/'.$r['pendingCancellation']->id.'/review', ['decision' => 'approved', 'reason' => 'Hijacked']],
            ['POST', 'host/cancellation-requests/'.$r['approvedCancellation']->id.'/refund', ['amount' => 1, 'reason' => 'Hijacked', 'refund_reference' => 'X-1']],
            ['POST', 'api/v1/operations/cash/'.$r['cashReceipt']->id.'/reverse', ['amount' => 1, 'reason' => 'Hijacked']],
            ['POST', 'api/v1/operations/notifications/'.$r['notification']->id.'/retry', []],
            ['POST', 'api/v1/staff-codes/'.$r['staffCode']->id.'/revoke', []],
            ['POST', 'staff-codes/'.$r['staffCode']->id.'/revoke', []],
            ['GET', 'event-series/'.$r['series']->id, []],
            ['POST', 'event-series/'.$r['series']->id.'/generate', []],
            ['POST', 'event-series/'.$r['series']->id.'/status', ['status' => 'paused']],
            ['POST', 'events/'.$slug.'/menu', $menuPayload],
            ['PUT', 'events/'.$slug.'/menu/'.$menuItem->id, $menuPayload],
            ['DELETE', 'events/'.$slug.'/menu/'.$menuItem->id, []],
            ['GET', 'host/audience/customers/'.$this->otherCustomer->id, []],
            ['POST', 'host/passes/products/'.$r['passProduct']->id.'/issue', ['email' => $this->otherCustomer->email]],
            ['POST', 'host/passes/products/'.$r['passProduct']->id.'/toggle', []],
            ['POST', 'host/passes/purchases/'.$r['passPurchase']->id.'/revoke', []],
            ['POST', 'host/refund-requests/'.$r['refundRequest']->id.'/review', ['decision' => 'approved', 'reason' => 'Hijacked']],
            ['POST', 'tickets/'.$this->otherOrder->id.'/reissue', ['reason' => 'Hijacked']],
            ['POST', 'tickets/'.$this->otherOrder->id.'/revoke', ['reason' => 'Hijacked']],
            ['GET', 'tickets/'.$this->otherOrder->id, []],
            ['GET', 'tickets/'.$this->otherOrder->id.'/invoice', []],
            ['GET', 'worker/events/'.self::OTHER_EVENT.'/terminal', []],
            ['POST', 'worker/events/'.self::OTHER_EVENT.'/lookup', ['code' => $this->otherOrder->order_number]],
            ['GET', 'worker/events/'.self::OTHER_EVENT.'/payments', []],
        ];
    }

    /**
     * Host pages, API lists, reports and exports that are scoped to the user's organizers rather than to one event.
     *
     * @return list<string>
     */
    private function listings(): array
    {
        return [
            '/host/dashboard', '/host/dashboard/chart-data', '/host/live', '/host/live/staff',
            '/host/settlements', '/api/v1/host/settlements', '/host/tax-summary', '/host/tax-summary/export',
            '/host/audience', '/host/passes', '/event-series', '/host/reward-campaigns',
            '/api/v1/host/reward-campaigns', '/api/v1/host/rewards', '/api/v1/host/events',
            '/api/v1/host/live/overview', '/api/v1/host/live/alerts', '/api/v1/host/payment-settings',
            '/api/v1/operations/cash', '/api/v1/operations/notifications', '/api/v1/operations/cancellation-requests',
            '/host/business', '/host/compliance',
        ];
    }

    /** @return array<string, string> */
    private function otherOrganizerMarkers(): array
    {
        return [
            'marker' => self::MARKER,
            'event' => (string) $this->otherEvent->title,
            'order' => (string) $this->otherOrder->order_number,
        ];
    }

    private function createOtherOrganizerRecords(): void
    {
        $org = $this->otherEvent->organizer_id;
        $order = $this->otherOrder;
        $now = now();

        $payment = Payment::forceCreate(['id' => (string) Str::uuid(), 'order_id' => $order->id, 'organizer_id' => $org, 'provider' => 'manual',
            'method' => 'bank', 'amount_minor' => 1000, 'currency' => 'JMD', 'idempotency_key' => Str::uuid()->toString()]);
        $this->records['settlement'] = Settlement::forceCreate(['id' => (string) Str::uuid(), 'payment_id' => $payment->id, 'order_id' => $order->id,
            'organizer_id' => $org, 'event_id' => $order->event_id, 'gross_amount_minor' => 1000, 'net_amount_minor' => 900, 'currency' => 'JMD']);
        $this->records['campaign'] = RewardCampaign::forceCreate(['id' => (string) Str::uuid(), 'host_id' => $this->makeUser('event_host', 'Other Campaign Host')->id,
            'organizer_id' => $org, 'event_id' => $order->event_id, 'name' => self::MARKER.' Campaign', 'points_reward' => 10, 'is_active' => true]);
        $this->records['pendingCancellation'] = CancellationRequest::forceCreate(['id' => (string) Str::uuid(), 'order_id' => $order->id, 'organizer_id' => $org,
            'requested_by' => $this->otherCustomer->id, 'status' => 'pending', 'customer_reason' => self::MARKER, 'requested_at' => $now]);
        $this->records['approvedCancellation'] = CancellationRequest::forceCreate(['id' => (string) Str::uuid(), 'order_id' => $order->id, 'organizer_id' => $org,
            'requested_by' => $this->otherCustomer->id, 'status' => 'approved', 'customer_reason' => self::MARKER, 'requested_at' => $now]);
        $this->records['cashReceipt'] = CashPayment::forceCreate(['id' => (string) Str::uuid(), 'organizer_id' => $org, 'event_id' => $order->event_id,
            'order_id' => $order->id, 'transaction_type' => 'payment', 'receipt_number' => self::MARKER.'-R1', 'customer_name' => self::MARKER.' Customer',
            'customer_phone' => '+1 876 555 0300', 'amount' => 10, 'amount_minor' => 1000, 'currency' => 'JMD', 'received_at' => $now, 'received_by' => 'Other Cashier']);
        $this->records['notification'] = NotificationLog::forceCreate(['id' => (string) Str::uuid(), 'organizer_id' => $org, 'idempotency_key' => Str::uuid()->toString(),
            'order_id' => $order->id, 'customer_name' => self::MARKER.' Customer', 'recipient' => '+18765550300', 'channel' => 'sms', 'trigger' => 'order_placed',
            'title' => self::MARKER.' Notice', 'message' => self::MARKER, 'status' => 'failed']);
        $this->records['staffCode'] = StaffClaimCode::forceCreate(['user_id' => $this->makeUser('attendee', 'Other Worker')->id,
            'code_hash' => hash('sha256', Str::random()), 'status' => 'active', 'expires_at' => $now->copy()->addDay()]);
        $this->records['series'] = EventSeries::forceCreate(['id' => (string) Str::uuid(), 'organizer_id' => $org, 'template_event_id' => $order->event_id,
            'title' => self::MARKER.' Series', 'frequency' => 'weekly', 'timezone' => 'America/New_York', 'first_occurrence_date' => $now->copy()->addWeek()->toDateString(),
            'occurrences_count' => 2, 'status' => 'active']);
        $this->records['passProduct'] = EventPassProduct::forceCreate(['id' => (string) Str::uuid(), 'organizer_id' => $org, 'name' => self::MARKER.' Pass',
            'valid_from' => $now->copy()->subDay(), 'valid_until' => $now->copy()->addMonth(), 'is_active' => true]);
        $token = Str::random(40);
        $this->records['passPurchase'] = PassPurchase::forceCreate(['id' => (string) Str::uuid(), 'product_id' => $this->records['passProduct']->id, 'organizer_id' => $org,
            'user_id' => $this->otherCustomer->id, 'token' => $token, 'token_hash' => hash('sha256', $token), 'status' => 'active']);
        $this->records['refundRequest'] = RefundRequest::forceCreate(['id' => (string) Str::uuid(), 'order_id' => $order->id, 'user_id' => $this->otherCustomer->id,
            'organizer_id' => $org, 'amount_minor' => 500, 'currency' => 'JMD', 'reason' => self::MARKER, 'status' => RefundRequest::PENDING]);
    }

    private function assertOtherOrganizerRecordsUnchanged(): void
    {
        TenantContext::withoutTenantScope(function (): void {
            $r = $this->records;
            $this->assertSame(self::MARKER.' Campaign', $r['campaign']->fresh()->name);
            $this->assertSame('pending', $r['pendingCancellation']->fresh()->status);
            $this->assertSame('approved', $r['approvedCancellation']->fresh()->status);
            $this->assertSame(1, CashPayment::where('organizer_id', $this->otherEvent->organizer_id)->count(), 'A cash reversal was recorded.');
            $this->assertSame('active', $r['staffCode']->fresh()->status);
            $this->assertSame('active', $r['series']->fresh()->status);
            $this->assertSame(0, Event::where('series_id', $r['series']->id)->count(), 'Series occurrences were generated.');
            $this->assertTrue((bool) $r['passProduct']->fresh()->is_active);
            $this->assertSame('active', $r['passPurchase']->fresh()->status);
            $this->assertSame(0, PassPurchase::where('product_id', $r['passProduct']->id)->where('id', '!=', $r['passPurchase']->id)->count(), 'A pass was issued.');
            $this->assertSame(RefundRequest::PENDING, $r['refundRequest']->fresh()->status);
            $this->assertSame(0, MenuItem::where('event_id', self::OTHER_EVENT)->where('name', 'Hijacked dish')->count(), 'A menu item was created or renamed.');
            $this->assertSame($this->otherEvent->menuItems->count(), MenuItem::where('event_id', self::OTHER_EVENT)->count(), 'A menu item was removed.');
            $fresh = $this->otherOrder->fresh();
            $this->assertSame($this->otherOrder->ticket_token_hash ?? null, $fresh->ticket_token_hash ?? null, 'The ticket was reissued.');
            $this->assertNull($fresh->ticket_revoked_at ?? null, 'The ticket was revoked.');
        });
    }

    private function makeUser(string $role, string $name): User
    {
        $user = User::create(['name' => $name, 'email' => Str::uuid().'@tenancy.test', 'password' => bcrypt('x'), 'status' => 'active', 'email_verified_at' => now()]);
        UserRole::create(['user_id' => $user->id, 'role' => $role, 'is_active' => true, 'assigned_at' => now()]);

        return $user;
    }

    /**
     * A system administrator, or a delegated administrator with the given capabilities and organizer scope.
     *
     * @param  array<string, bool>  $flags
     * @param  list<string>  $organizers
     */
    private function makeAdmin(string $role, array $flags = [], array $organizers = [], string $scope = 'assigned_events'): User
    {
        $user = $this->makeUser($role, 'Admin '.$role);
        if ($role === 'system_admin') {
            $user->forceFill(['is_system_admin' => true])->save();
        } else {
            AdminPermission::create(array_merge([
                'user_id' => $user->id,
                'scope' => $scope,
                'can_manage_events' => false,
                'can_moderate_content' => false,
                'can_support_orders' => false,
                'can_view_payments' => false,
                'can_view_reports' => false,
                'can_access_audit_logs' => false,
                'assigned_organizer_ids' => $organizers,
            ], $flags));
        }

        return $this->enrollTwoFactor($user->fresh());
    }

    private function demoUser(string $who): User
    {
        return User::where('email', "{$who}@islandevents.example")->firstOrFail();
    }
}
