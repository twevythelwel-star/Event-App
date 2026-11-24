<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventCertificate;
use App\Models\User;
use App\Models\VenueArea;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Roadmap items 10–12: structured parking zones, attendance certificates,
 * and translated event content.
 */
class VenueCertificatesLanguagesTest extends TestCase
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

    private function event(): Event
    {
        return Event::allTenants()->findOrFail(self::EVENT);
    }

    private function paidOrder(User $owner, bool $checkedIn = false): string
    {
        $event = $this->event();
        $id = (string) Str::uuid();
        DB::table('orders')->insert([
            'id' => $id, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
            'user_id' => $owner->id,
            'ticket_code' => 'TCK-'.substr($id, 0, 8), 'order_number' => 'ORD-'.substr($id, 0, 8),
            'customer_name' => $owner->name, 'customer_phone' => '555', 'email' => $owner->email,
            'method' => 'card', 'payment_reference' => 'pi_cert_'.substr($id, 0, 6),
            'subtotal' => '50.00', 'total_amount' => '50.00', 'amount_paid' => '50.00',
            'currency' => 'USD', 'status' => 'paid', 'fulfillment_status' => 'unprepared',
            'total_minor' => 5000, 'subtotal_minor' => 5000, 'amount_paid_minor' => 5000, 'refunded_minor' => 0,
            'checked_in_at' => $checkedIn ? now() : null,
            'secure_ticket_token' => 'tok_'.$id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_parking_areas_render_on_event_page(): void
    {
        $event = $this->event();
        VenueArea::create([
            'event_id' => $event->id, 'kind' => 'parking', 'label' => 'Main lot',
            'x' => 10, 'y' => 10, 'width' => 200, 'height' => 140,
            'capacity' => 120, 'fee_minor' => 500, 'is_accessible' => true,
            'notes' => 'EV charging on level B', 'sort_order' => 1,
        ]);

        $this->actingAs($this->user('attendee@islandevents.example'))
            ->get(route('events.show', $event->id))
            ->assertOk()
            ->assertSeeText('Main lot')
            ->assertSeeText('120 spaces')
            ->assertSeeText('Accessible')
            ->assertSeeText('EV charging on level B');
    }

    public function test_certificate_issued_for_checked_in_order_and_publicly_verifiable(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $event = $this->event();
        $this->paidOrder($attendee, checkedIn: true);

        $this->actingAs($attendee)->get(route('events.certificate', $event->id))
            ->assertOk()
            ->assertSeeText('Certificate of Attendance')
            ->assertSeeText($attendee->name);

        $cert = EventCertificate::firstOrFail();
        $this->assertSame($event->id, $cert->event_id);
        $this->assertStringStartsWith('CERT-', $cert->code);

        // Public verification reveals name/event/code — no login needed.
        $this->get(route('certificates.verify', $cert->code))
            ->assertOk()
            ->assertSeeText('Verified certificate')
            ->assertSeeText($attendee->name)
            ->assertSeeText($event->title);

        $this->get(route('certificates.verify', 'CERT-NOPE-0000'))
            ->assertOk()->assertSeeText('Certificate not found');
    }

    public function test_certificate_requires_attendance_or_elapsed_event(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $event = $this->event();
        $this->paidOrder($attendee, checkedIn: false); // paid but not checked in; event still upcoming

        $this->actingAs($attendee)->get(route('events.certificate', $event->id))->assertNotFound();
        $this->assertDatabaseCount('event_certificates', 0);
    }

    public function test_translations_render_with_lang_param_and_host_can_save(): void
    {
        $host = $this->user('host@islandevents.example');
        $attendee = $this->user('attendee@islandevents.example');
        $event = $this->event();
        $event->update(['languages' => ['es', 'ht']]);

        // Host translation editor: host OK, attendee 404.
        $this->actingAs($host)->get(route('host.events.translations', $event->id))->assertOk()->assertSeeText('es')->assertSeeText('ht');
        $this->actingAs($attendee)->get(route('host.events.translations', $event->id))->assertNotFound();

        // Save a Spanish translation.
        $this->actingAs($host)->post(route('host.events.translations.save', $event->id), [
            'translations' => [
                ['locale' => 'es', 'title' => 'Festival del Pescado', 'description' => 'Descripción en español'],
                ['locale' => 'ht', 'title' => '', 'description' => ''],
            ],
        ])->assertRedirect();

        $this->assertDatabaseHas('event_translations', ['event_id' => $event->id, 'locale' => 'es', 'title' => 'Festival del Pescado']);
        $this->assertDatabaseMissing('event_translations', ['event_id' => $event->id, 'locale' => 'ht']);

        // Public page shows translated title via ?lang=es; default stays English.
        $this->actingAs($attendee)->get(route('events.show', $event->id).'?lang=es')
            ->assertOk()->assertSeeText('Festival del Pescado')->assertSeeText('Translated content');
        $this->actingAs($attendee)->get(route('events.show', $event->id))
            ->assertOk()->assertDontSeeText('Festival del Pescado');
    }
}
