<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventPassProduct;
use App\Models\Organizer;
use App\Models\PassPurchase;
use App\Models\User;
use App\Services\Passes\PassService;
use App\Services\TicketVerificationService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Membership / season / multi-event passes: products, issuance, gate
 * admission (one per covered event), revocation and wallet visibility.
 */
class EventPassTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function product(array $overrides = []): EventPassProduct
    {
        $event = Event::allTenants()->findOrFail(self::EVENT);

        return EventPassProduct::create($overrides + [
            'organizer_id' => $event->organizer_id,
            'name' => 'Season Pass',
            'price_minor' => 0,
            'currency' => 'USD',
            'valid_from' => '2020-01-01',
            'valid_until' => '2035-12-31',
            'is_active' => true,
        ]);
    }

    private function issue(EventPassProduct $product, User $holder): PassPurchase
    {
        return app(PassService::class)->issue($product, $holder, $this->user('host@islandevents.example'));
    }

    public function test_host_creates_product_and_issues_pass_to_registered_user(): void
    {
        $host = $this->user('host@islandevents.example');
        $event = Event::allTenants()->findOrFail(self::EVENT);

        $this->actingAs($host)->get('/host/passes')->assertOk()->assertSeeText('Pass products');

        $this->actingAs($host)->post('/host/passes/products', [
            'organizer_id' => $event->organizer_id,
            'name' => 'VIP Season', 'valid_from' => '2026-01-01', 'valid_until' => '2026-12-31',
            'max_redemptions' => 5,
        ])->assertRedirect();

        $product = EventPassProduct::firstOrFail();
        $this->assertSame($event->organizer_id, $product->organizer_id);

        $this->actingAs($host)->post(route('host.passes.issue', $product->id), [
            'email' => 'attendee@islandevents.example',
        ])->assertRedirect()->assertSessionHas('status');

        $purchase = PassPurchase::firstOrFail();
        $this->assertSame('active', $purchase->status);
        $this->assertStringStartsWith('pass_', $purchase->token);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'pass_issued']);
    }

    public function test_issue_rejects_unknown_email_and_foreign_organizer(): void
    {
        $host = $this->user('host@islandevents.example');
        $product = $this->product();

        $this->actingAs($host)->post(route('host.passes.issue', $product->id), ['email' => 'nobody@example.test'])
            ->assertSessionHasErrors('email');
        $this->assertDatabaseCount('pass_purchases', 0);

        // A different organizer's product can't be touched by this host.
        $foreignOrg = Organizer::create([
            'name' => 'Foreign Org', 'slug' => 'foreign-org-'.uniqid(),
            'status' => 'active', 'default_currency' => 'USD', 'business_location' => 'US',
        ]);
        $foreign = EventPassProduct::create([
            'organizer_id' => $foreignOrg->id, 'name' => 'Foreign', 'price_minor' => 0,
            'currency' => 'USD', 'valid_from' => '2026-01-01', 'valid_until' => '2026-12-31', 'is_active' => true,
        ]);
        $this->actingAs($host)->post(route('host.passes.issue', $foreign->id), ['email' => 'attendee@islandevents.example'])
            ->assertNotFound(); // tenant boundary: existence is not confirmed
    }

    public function test_pass_admits_once_per_event_and_rejects_duplicates(): void
    {
        $event = Event::allTenants()->findOrFail(self::EVENT);
        $product = $this->product();
        $holder = $this->user('attendee@islandevents.example');
        $verifier = $this->user('host@islandevents.example');
        $purchase = $this->issue($product, $holder);

        $service = app(TicketVerificationService::class);

        $first = $service->verifyTicket($purchase->token, $event, $verifier);
        $this->assertTrue($first['valid'], $first['rejection_reason'] ?? '');
        $this->assertTrue($first['pass']);
        $this->assertSame($product->name, $first['ticket']['pass_name']);
        $this->assertDatabaseHas('pass_redemptions', ['pass_purchase_id' => $purchase->id, 'event_id' => $event->id]);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'pass_redemption_verified']);

        // Second scan at the same event: duplicate admission rejected.
        $second = $service->verifyTicket($purchase->token, $event, $verifier);
        $this->assertFalse($second['valid']);
        $this->assertTrue($second['already_admitted']);
        $this->assertDatabaseCount('pass_redemptions', 1);
    }

    public function test_pass_rejects_other_organizer_event_and_out_of_window(): void
    {
        $event = Event::allTenants()->findOrFail(self::EVENT);
        $holder = $this->user('attendee@islandevents.example');
        $verifier = $this->user('host@islandevents.example');
        $service = app(TicketVerificationService::class);

        // Pass for a different organizer.
        $otherOrg = Organizer::create([
            'name' => 'Other Org', 'slug' => 'other-org-'.uniqid(),
            'status' => 'active', 'default_currency' => 'USD', 'business_location' => 'US',
        ]);
        $other = $this->product(['organizer_id' => $otherOrg->id]);
        $purchase = $this->issue($other, $holder);
        $result = $service->verifyTicket($purchase->token, $event, $verifier);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('different organizer', $result['rejection_reason']);

        // Pass window doesn't cover the event date.
        $narrow = $this->product(['valid_from' => '2020-01-01', 'valid_until' => '2020-12-31']);
        $purchase2 = $this->issue($narrow, $holder);
        $result2 = $service->verifyTicket($purchase2->token, $event, $verifier);
        $this->assertFalse($result2['valid']);
        $this->assertStringContainsString('validity window', $result2['rejection_reason']);
    }

    public function test_revoked_pass_fails_at_gate_and_pass_page_is_owner_only(): void
    {
        $event = Event::allTenants()->findOrFail(self::EVENT);
        $host = $this->user('host@islandevents.example');
        $holder = $this->user('attendee@islandevents.example');
        $other = $this->user('admin@islandevents.example');
        $product = $this->product();
        $purchase = $this->issue($product, $holder);

        // Owner sees the pass page with QR + covered events.
        $this->actingAs($holder)->get(route('passes.show', $purchase->id))
            ->assertOk()->assertSeeText($product->name)->assertSeeText('Covered');

        // Another user gets 404.
        $this->actingAs($other)->get(route('passes.show', $purchase->id))->assertNotFound();

        // Revoke → gate rejects.
        $this->actingAs($host)->post(route('host.passes.revoke', $purchase->id))->assertRedirect();
        $result = app(TicketVerificationService::class)->verifyTicket($purchase->token, $event, $host);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('revoked', $result['rejection_reason']);
    }

    public function test_wallet_lists_passes(): void
    {
        $holder = $this->user('attendee@islandevents.example');
        $this->issue($this->product(), $holder);

        $this->actingAs($holder)->get('/wallet')
            ->assertOk()->assertSeeText('Season Pass')->assertSeeText('Open pass');
    }
}
