<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Models\Organizer;
use App\Models\User;
use App\Payments\PaymentMethods;
use App\Services\Checkout\PaymentOptions;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Database\Seeders\UsLocationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Structured payout destinations (zelle_handle / cashapp_handle) on the host
 * payment policy: validated on both settings write paths, normalized on save,
 * and enough on their own to offer the method at checkout.
 */
class PaymentHandleFieldsTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([UsLocationSeeder::class, FishFryEventsSeeder::class, DemoAccountsSeeder::class]);

        $this->organizer = Organizer::create(['name' => 'Handle Org', 'slug' => 'handle-org']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'handle-night',
            'title' => 'Handle Night',
            'date_str' => 'Saturday, December 12, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'currency' => 'USD',
            'venue_name' => 'Venue',
            'venue_address' => 'Town',
            'organizer_name' => 'Handle Org',
            'organizer_phone' => '+15550000000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'is_ordering_open' => true,
            'packaging_fee_jmd' => 0,
            'ticket_tiers' => [
                ['id' => 'tier-ga', 'name' => 'General Admission', 'price_jmd' => 2000, 'quantity_available' => 50, 'max_per_order' => 4],
            ],
        ]);
    }

    private function policy(array $attributes = []): HostPaymentPolicy
    {
        return HostPaymentPolicy::create(array_merge([
            'organizer_id' => $this->organizer->id,
            'enable_cash' => true,
            'enable_zelle' => true,
            'enable_cashapp' => true,
            'enable_bank' => true,
        ], $attributes));
    }

    public function test_cashapp_handle_is_stored_with_the_dollar_prefix(): void
    {
        $policy = $this->policy(['cashapp_handle' => 'mytag']);
        $this->assertSame('$mytag', $policy->cashapp_handle);

        $policy->update(['cashapp_handle' => '$mytag']);
        $this->assertSame('$mytag', $policy->fresh()->cashapp_handle);

        $policy->update(['cashapp_handle' => '']);
        $this->assertNull($policy->fresh()->cashapp_handle);
    }

    public function test_a_handle_alone_offers_the_method_without_instructions(): void
    {
        $this->policy(['zelle_handle' => 'pay@handle.test', 'cashapp_handle' => 'handleorg']);

        $methods = array_column(PaymentMethods::availableFor($this->event), 'value');

        $this->assertContains('zelle', $methods);
        $this->assertContains('cashapp', $methods);
    }

    public function test_handle_and_instructions_are_both_shown_to_the_buyer(): void
    {
        $this->policy([
            'zelle_handle' => 'pay@handle.test',
            'zelle_instructions' => 'Put your order number in the memo.',
            'cashapp_handle' => 'handleorg',
        ]);

        $zelle = PaymentOptions::instructionsFor($this->event, 'zelle');
        $cashapp = PaymentOptions::instructionsFor($this->event, 'cashapp');
        $bank = PaymentOptions::instructionsFor($this->event, 'bank');

        $this->assertSame("Send to pay@handle.test.\n\nPut your order number in the memo.", $zelle);
        $this->assertSame('Send to $handleorg.', $cashapp);
        $this->assertNull($bank);
    }

    public function test_methods_with_no_destination_are_still_not_offered(): void
    {
        $this->policy(); // flags on, but no handle and no instructions

        $methods = array_column(PaymentMethods::availableFor($this->event), 'value');

        $this->assertNotContains('zelle', $methods);
        $this->assertNotContains('cashapp', $methods);
        $this->assertNotContains('bank', $methods);
    }

    public function test_free_text_instructions_still_offer_the_method(): void
    {
        // Backward compatibility: hosts who only wrote instructions keep working.
        $this->policy(['zelle_instructions' => 'Send to pay@handle.test with your order number.']);

        $methods = array_column(PaymentMethods::availableFor($this->event), 'value');

        $this->assertContains('zelle', $methods);
    }

    public function test_host_settings_form_saves_and_validates_handles(): void
    {
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();

        $this->actingAs($host)->post('/settings/host', [
            'cashapp_handle' => 'demo_tag',
            'zelle_handle' => 'pay@demo.example',
        ])->assertRedirect()->assertSessionHas('status');

        $policy = HostPaymentPolicy::where('organizer_id', 'org-kingston-youth')->firstOrFail();
        $this->assertSame('$demo_tag', $policy->cashapp_handle);
        $this->assertSame('pay@demo.example', $policy->zelle_handle);
    }

    public function test_host_settings_form_rejects_invalid_handles(): void
    {
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();

        $this->actingAs($host)->post('/settings/host', [
            'cashapp_handle' => 'not a cashtag!',
            'zelle_handle' => 'definitely-not-an-email-or-phone',
        ])->assertSessionHasErrors(['cashapp_handle', 'zelle_handle']);
    }

    public function test_host_payment_api_accepts_valid_and_rejects_invalid_handles(): void
    {
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();

        $this->actingAs($host)->putJson('/api/v1/host/payment-settings', [
            'cashapp_handle' => '$demo_tag',
            'zelle_handle' => '+1 305 555 0142',
        ])->assertOk();

        $policy = HostPaymentPolicy::where('organizer_id', 'org-kingston-youth')->firstOrFail();
        $this->assertSame('$demo_tag', $policy->cashapp_handle);
        $this->assertSame('+1 305 555 0142', $policy->zelle_handle);

        $this->actingAs($host)->putJson('/api/v1/host/payment-settings', [
            'cashapp_handle' => 'bad handle!',
        ])->assertStatus(422);
    }
}
