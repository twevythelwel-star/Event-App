<?php

declare(strict_types=1);

namespace Tests\Regression;

use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Database\Seeders\UsLocationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Phase4AccessibilityMapQrVaultTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_new_icons_render_distinct_paths_instead_of_fallback_circle(): void
    {
        $icons = [
            'edit', 'chevron-down', 'chevron-up', 'chevron-right', 'chevron-left',
            'x', 'receipt', 'bell', 'alert-circle', 'clipboard', 'eye', 'gift',
            'inventory', 'megaphone', 'tag', 'trash', 'lock',
        ];

        foreach ($icons as $name) {
            $svg = trim(Blade::render('<x-icon :name="$name" />', ['name' => $name]));
            $this->assertStringContainsString('<svg', $svg, "Icon {$name} failed to render SVG");
            // Pure fallback renders only <circle cx="12" cy="12" r="9" /> with no <path>, <line>, or <rect>.
            $hasDistinctShape = str_contains($svg, '<path') || str_contains($svg, '<line') || str_contains($svg, '<rect');
            $this->assertTrue($hasDistinctShape, "Icon '{$name}' fell through to the blank fallback circle");
        }
    }

    public function test_modal_script_walks_ancestor_siblings_and_admin_layout_has_focusable_skip_link(): void
    {
        $modalHtml = Blade::render('<x-modal id="phase4-modal" title="Confirm action">Body</x-modal>');
        $this->assertStringContainsString('while (cur && cur !== document.body && cur.parentElement)', $modalHtml);
        $this->assertStringContainsString('sibling.inert = true', $modalHtml);
        $this->assertStringContainsString('clearBackgroundInert', $modalHtml);

        $this->seed([UsLocationSeeder::class, FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $admin = User::where('email', 'admin@islandevents.example')->firstOrFail();

        $adminHtml = $this->actingAs($admin)->get('/admin/host-applications')->assertOk()->getContent();
        $this->assertStringContainsString('class="skip-link ac-skip-link"', $adminHtml);
        $this->assertStringContainsString('href="#ac-main"', $adminHtml);
        $this->assertStringNotContainsString('<a class="sr-only" href="#ac-main">', $adminHtml);
    }

    public function test_discovery_map_includes_region_aria_catalog_pins_clustering_and_single_pin_zoom(): void
    {
        $org = Organizer::create(['name' => 'Map Org', 'slug' => 'map-org']);
        $event = Event::allTenants()->create([
            'organizer_id' => $org->id,
            'slug' => 'single-pin-event',
            'title' => 'Single Pin Harbour Night',
            'category' => 'Music',
            'city' => 'Miami',
            'state_code' => 'FL',
            'date_str' => now()->addMonth()->format('l, F j, Y'),
            'time_str' => '7:00 PM - 11:00 PM',
            'event_date_iso' => now()->addMonth()->toDateString(),
            'start_time' => '19:00',
            'currency' => 'USD',
            'venue_name' => 'Bayfront Amphitheater',
            'venue_address' => '301 Biscayne Blvd, Miami, FL',
            'latitude' => 25.77427,
            'longitude' => -80.18623,
            'location_verified_at' => now(),
            'organizer_name' => 'Map Org',
            'organizer_phone' => '+13055550111',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'visibility' => 'public',
            'is_ordering_open' => true,
            'ticket_tiers' => [
                ['id' => 'ga', 'name' => 'GA', 'priceUSD' => 20, 'availableStock' => 50],
            ],
        ]);

        $indexHtml = $this->get('/events')->assertOk()->getContent();
        $this->assertStringContainsString('id="events-map" role="region" aria-label="Interactive map of events"', $indexHtml);
        $this->assertStringContainsString('Single Pin Harbour Night', $indexHtml);
        $this->assertStringContainsString('bounds.length === 1', $indexHtml);
        $this->assertStringContainsString('map.setView(bounds[0], 14)', $indexHtml);
        $this->assertStringContainsString('renderClusters()', $indexHtml);
        $this->assertStringContainsString('eb-map-cluster', $indexHtml);

        $showHtml = $this->get('/events/'.$event->id)->assertOk()->getContent();
        $this->assertStringContainsString('Get directions ↗', $showHtml);
        $this->assertStringContainsString('https://www.google.com/maps/dir/?api=1&amp;destination=', $showHtml);
    }

    public function test_encrypted_qr_payload_column_persists_across_replicas_without_local_file_vault(): void
    {
        $this->assertTrue(Schema::hasColumn('orders', 'encrypted_qr_payload'));

        $org = Organizer::create(['name' => 'Cloud Org', 'slug' => 'cloud-org']);
        $event = Event::allTenants()->create([
            'organizer_id' => $org->id,
            'slug' => 'cloud-night',
            'title' => 'Cloud Replica Night',
            'date_str' => 'Saturday, December 26, 2026',
            'time_str' => '7:00 PM - 11:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Miami, FL',
            'organizer_name' => 'Cloud Org',
            'organizer_phone' => '+13055550122',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
        ]);
        $buyer = User::create([
            'name' => 'Cloud Buyer',
            'email' => 'cloud-buyer@example.test',
            'password' => bcrypt('password'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $rawToken = Order::generateSecureTicketToken();
        $order = Order::allTenants()->create([
            'organizer_id' => $org->id,
            'event_id' => $event->id,
            'user_id' => $buyer->id,
            'ticket_code' => 'CLD-001',
            'order_number' => 'ORD-CLD-001',
            'customer_name' => 'Cloud Buyer',
            'customer_phone' => '+13055550123',
            'email' => $buyer->email,
            'method' => 'card',
            'subtotal_minor' => 2500,
            'total_minor' => 2500,
            'amount_paid_minor' => 2500,
            'currency' => 'USD',
            'status' => 'paid',
            'secure_ticket_token' => $rawToken,
        ]);

        // Plaintext token never appears in raw DB attributes; encrypted_qr_payload holds ciphertext.
        $stored = Order::withoutGlobalScopes()->whereKey($order->id)->firstOrFail();
        $this->assertNotEmpty($stored->getRawOriginal('encrypted_qr_payload'));
        $this->assertStringNotContainsString($rawToken, json_encode($stored->getAttributes()));
        $this->assertArrayNotHasKey('encrypted_qr_payload', $stored->toArray());

        // Simulate a brand-new Laravel Cloud container replica with an empty in-memory cache:
        // deliverTicketQrToken() must recover the exact same token from DB without rotating token_version.
        Order::clearRuntimeTokenVault();
        $replicaOrder = Order::withoutGlobalScopes()->whereKey($order->id)->firstOrFail();
        $this->assertSame($rawToken, $replicaOrder->deliverTicketQrToken());
        $this->assertSame(1, (int) $replicaOrder->fresh()->token_version);

        // Reissuing updates encrypted_qr_payload for all replicas; revoking wipes encrypted_qr_payload.
        $reissued = $replicaOrder->reissueTicketToken($buyer, 'Rotated test');
        Order::clearRuntimeTokenVault();
        $afterReissue = Order::withoutGlobalScopes()->whereKey($order->id)->firstOrFail();
        $this->assertSame($reissued, $afterReissue->deliverTicketQrToken());

        $afterReissue->revokeTicketToken($buyer, 'Revoked test');
        Order::clearRuntimeTokenVault();
        $afterRevoke = Order::withoutGlobalScopes()->whereKey($order->id)->firstOrFail();
        $this->assertNull($afterRevoke->getRawOriginal('encrypted_qr_payload'));
    }

    public function test_orphaned_legacy_asset_directories_are_pruned(): void
    {
        $repoRoot = dirname(base_path());

        $this->assertDirectoryDoesNotExist($repoRoot.DIRECTORY_SEPARATOR.'dist');
        $this->assertDirectoryDoesNotExist($repoRoot.DIRECTORY_SEPARATOR.'Image');
        $this->assertDirectoryDoesNotExist($repoRoot.DIRECTORY_SEPARATOR.'public');
        $this->assertDirectoryDoesNotExist(public_path('images/events'));
    }
}
