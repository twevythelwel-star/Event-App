<?php

declare(strict_types=1);

namespace Tests\Regression;

use App\Models\Event;
use App\Models\EventPassProduct;
use App\Models\EventWorkerAssignment;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\RewardCampaign;
use App\Models\User;
use App\Models\UserRole;
use App\Services\CashLedgerService;
use App\Services\Food\FoodDemandService;
use App\Services\Passes\PassService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class Phase2HardeningRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $orgA;

    private Organizer $orgB;

    private Event $eventA;

    private Event $eventB;

    private User $hostA;

    private User $hostB;

    private User $checkerA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orgA = Organizer::create(['name' => 'Org Alpha', 'slug' => 'org-alpha']);
        $this->orgB = Organizer::create(['name' => 'Org Beta', 'slug' => 'org-beta']);

        $this->eventA = Event::allTenants()->create([
            'organizer_id' => $this->orgA->id,
            'slug' => 'alpha-fest',
            'title' => 'Alpha Fest',
            'date_str' => 'Saturday, December 12, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'event_date_iso' => '2026-12-12',
            'currency' => 'USD',
            'venue_name' => 'Alpha Pier',
            'venue_address' => 'Miami, FL',
            'organizer_name' => 'Org Alpha',
            'organizer_phone' => '+13055550100',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'is_ordering_open' => true,
        ]);

        $this->eventB = Event::allTenants()->create([
            'organizer_id' => $this->orgB->id,
            'slug' => 'beta-fest',
            'title' => 'Beta Fest',
            'date_str' => 'Sunday, December 13, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'event_date_iso' => '2026-12-13',
            'currency' => 'USD',
            'venue_name' => 'Beta Hall',
            'venue_address' => 'Orlando, FL',
            'organizer_name' => 'Org Beta',
            'organizer_phone' => '+14075550200',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'is_ordering_open' => true,
        ]);

        $this->hostA = User::create(['name' => 'Host Alpha', 'email' => 'host-a@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $this->hostA->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $this->orgA->id, 'user_id' => $this->hostA->id, 'role' => 'event_owner', 'is_active' => true]);

        $this->hostB = User::create(['name' => 'Host Beta', 'email' => 'host-b@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $this->hostB->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $this->orgB->id, 'user_id' => $this->hostB->id, 'role' => 'event_owner', 'is_active' => true]);

        $this->checkerA = User::create(['name' => 'Gate Checker', 'email' => 'checker-a@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        EventWorkerAssignment::create([
            'organizer_id' => $this->orgA->id,
            'event_id' => $this->eventA->id,
            'user_id' => $this->checkerA->id,
            'worker_role' => 'ticket_checker',
            'status' => 'active',
            'is_active' => true,
        ]);
    }

    public function test_food_demand_forecast_computes_uncollected_portions_with_ansi_case_when(): void
    {
        $dish = MenuItem::allTenants()->create([
            'organizer_id' => $this->orgA->id,
            'event_id' => $this->eventA->id,
            'name' => 'Braised Oxtail',
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'price_usd' => 20,
            'price_minor' => 2000,
            'currency' => 'USD',
            'is_active' => true,
        ]);

        $order = Order::allTenants()->create([
            'organizer_id' => $this->orgA->id,
            'event_id' => $this->eventA->id,
            'ticket_code' => 'FD-100',
            'order_number' => 'ORD-FD-100',
            'customer_name' => 'Food Buyer',
            'customer_phone' => '+13055550111',
            'method' => 'card',
            'subtotal_minor' => 6000,
            'total_minor' => 6000,
            'amount_paid_minor' => 6000,
            'currency' => 'USD',
            'status' => 'paid',
            'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $dish->id,
            'line_type' => OrderItem::ITEM,
            'name' => $dish->name,
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'base_price' => 20,
            'unit_price_minor' => 2000,
            'line_total_minor' => 6000,
            'currency' => 'USD',
            'quantity' => 3,
            'collected_quantity' => 1,
        ]);

        $forecast = app(FoodDemandService::class)->forEvent($this->eventA);
        $this->assertCount(1, $forecast);
        $this->assertSame(3, $forecast[0]['sold']);
        $this->assertSame(2, $forecast[0]['uncollected']);
    }

    public function test_multi_ticket_party_size_and_season_pass_scanning_work_at_worker_terminal(): void
    {
        $token = Order::generateSecureTicketToken();
        $order = Order::allTenants()->create([
            'organizer_id' => $this->orgA->id,
            'event_id' => $this->eventA->id,
            'ticket_code' => 'PARTY4',
            'order_number' => 'ORD-PARTY-4',
            'customer_name' => 'Party Leader',
            'customer_phone' => '+13055550222',
            'method' => 'card',
            'subtotal_minor' => 10000,
            'total_minor' => 10000,
            'amount_paid_minor' => 10000,
            'currency' => 'USD',
            'status' => 'paid',
            // Pre-ordered food was already handed over and closed before walking through the admission gate.
            'all_handed_over' => true,
            'closed_at' => now()->subMinutes(5),
            'secure_ticket_token' => $token,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'line_type' => OrderItem::TICKET,
            'ticket_tier_id' => 'vip',
            'name' => 'VIP Admission',
            'category' => 'Tickets',
            'pricing_type' => 'fixed',
            'base_price' => 25,
            'unit_price_minor' => 2500,
            'line_total_minor' => 10000,
            'currency' => 'USD',
            'quantity' => 4,
            'collected_quantity' => 0,
        ]);

        $scanResponse = $this->actingAs($this->checkerA)
            ->postJson(route('worker.scan', $this->eventA), ['ticket_code' => $token])
            ->assertOk();

        $scanResponse->assertJson([
            'success' => true,
            'valid' => true,
            'ticket' => [
                'party_size' => 4,
                'ticket_summary' => '4 × VIP Admission',
            ],
        ]);

        // Season pass (pass_...) scanned by ticket_checker at the live worker terminal succeeds once, then rejects duplicate.
        $holder = User::create(['name' => 'Pass Holder', 'email' => 'holder@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        $product = EventPassProduct::create([
            'organizer_id' => $this->orgA->id,
            'name' => 'All-Access Pass',
            'price_minor' => 0,
            'currency' => 'USD',
            'valid_from' => '2026-01-01',
            'valid_until' => '2027-12-31',
            'is_active' => true,
        ]);
        $pass = app(PassService::class)->issue($product, $holder, $this->hostA);

        $this->actingAs($this->checkerA)
            ->postJson(route('worker.scan', $this->eventA), ['ticket_code' => $pass->token])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'valid' => true,
                'pass' => true,
                'ticket' => [
                    'pass_name' => 'All-Access Pass',
                    'party_size' => 1,
                ],
            ]);

        $this->actingAs($this->checkerA)
            ->postJson(route('worker.scan', $this->eventA), ['ticket_code' => $pass->token])
            ->assertOk()
            ->assertJson([
                'success' => false,
                'valid' => false,
                'already_admitted' => true,
            ]);
    }

    public function test_cash_ledger_rejects_expired_and_cancelled_orders(): void
    {
        foreach (['expired', 'cancelled'] as $terminalStatus) {
            $order = Order::allTenants()->create([
                'organizer_id' => $this->orgA->id,
                'event_id' => $this->eventA->id,
                'ticket_code' => 'CSH-'.strtoupper($terminalStatus),
                'order_number' => 'ORD-CSH-'.strtoupper($terminalStatus),
                'customer_name' => 'Late Buyer',
                'customer_phone' => '+13055550333',
                'method' => 'cash',
                'subtotal_minor' => 2500,
                'total_minor' => 2500,
                'amount_paid_minor' => 0,
                'currency' => 'USD',
                'status' => $terminalStatus,
                'inventory_released_at' => now(),
                'secure_ticket_token' => Order::generateSecureTicketToken(),
            ]);

            try {
                app(CashLedgerService::class)->recordReceipt($this->hostA, [
                    'order_id' => $order->id,
                    'amount' => 25,
                ]);
                $this->fail("Expected CashLedgerService to reject {$terminalStatus} order.");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($terminalStatus, $e->getMessage());
            }

            $this->assertSame($terminalStatus, $order->fresh()->status);
            $this->assertSame(0, (int) $order->fresh()->amount_paid_minor);
        }
    }

    public function test_rewards_controller_blocks_cross_tenant_injection_and_supports_browser_redirects(): void
    {
        // Host A cannot create a campaign attached to Host B's organizer or event.
        $this->actingAs($this->hostA)
            ->postJson(route('api.host.reward-campaigns.store'), [
                'name' => 'Cross-Tenant Hijack',
                'points_reward' => 500,
                'organizer_id' => $this->orgB->id,
            ])
            ->assertForbidden();

        $this->actingAs($this->hostA)
            ->postJson(route('api.host.reward-campaigns.store'), [
                'name' => 'Cross-Event Hijack',
                'points_reward' => 500,
                'event_id' => $this->eventB->id,
            ])
            ->assertForbidden();

        $this->assertSame(0, RewardCampaign::count());

        // Browser HTML form post (non-JSON) returns a RedirectResponse cleanly without strict-type 500 error.
        $this->actingAs($this->hostA)
            ->post(route('host.reward-campaigns.store'), [
                'name' => 'Legit Browser Campaign',
                'points_reward' => 100,
                'event_id' => $this->eventA->id,
            ])
            ->assertRedirect(route('host.reward-campaigns'));

        $campaign = RewardCampaign::sole();
        $this->assertSame($this->orgA->id, $campaign->organizer_id);
        $this->assertSame($this->eventA->id, $campaign->event_id);
    }

    public function test_public_ip_cannot_spoof_x_forwarded_for_and_production_rejects_wildcard_trusted_proxies(): void
    {
        // Request arriving directly from a public IP with a forged X-Forwarded-For header keeps its real public IP.
        $capturedIp = null;
        Route::get('/_test-client-ip', function (Request $req) use (&$capturedIp) {
            $capturedIp = $req->ip();

            return response()->json(['ip' => $capturedIp]);
        })->middleware('web');

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.1'])
            ->get('/_test-client-ip')
            ->assertOk();

        $this->assertSame('198.51.100.77', $capturedIp);

        // Production runtime refuses wildcard TRUSTED_PROXIES="*".
        $env = [
            'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => 'https://events.example.test',
            'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'TRUSTED_PROXIES' => '*',
            'SESSION_SECURE_COOKIE' => 'true', 'SESSION_DRIVER' => 'database',
            'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'eventbite', 'DB_USERNAME' => 'eventbite', 'DB_PASSWORD' => 'placeholder',
            'MAIL_MAILER' => 'smtp', 'QUEUE_CONNECTION' => 'database', 'CACHE_STORE' => 'database',
            'LOG_CHANNEL' => 'stack', 'LOG_STACK' => 'daily,slack', 'LOG_SLACK_WEBHOOK_URL' => 'https://hooks.slack.example.test/x',
            'MEDIA_DISK' => 's3', 'HOST_ID_STORAGE_DISK' => 's3', 'AWS_BUCKET' => 'eventbite-media',
            'AWS_DEFAULT_REGION' => 'us-east-1', 'AWS_ACCESS_KEY_ID' => 'placeholder', 'AWS_SECRET_ACCESS_KEY' => 'placeholder',
        ];
        $run = Process::path(base_path())->env($env)->timeout(60)->run([PHP_BINARY, 'artisan', 'env']);
        $this->assertFalse($run->successful());
        $this->assertStringContainsString('TRUSTED_PROXIES', $run->output().$run->errorOutput());
    }
}
