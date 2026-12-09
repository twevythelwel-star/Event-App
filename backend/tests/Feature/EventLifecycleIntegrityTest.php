<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Services\EventManagementService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every change to an event goes through EventManagementService: it is saved whole or not at all, and it is
 * audited, whichever screen made it.
 */
class EventLifecycleIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $this->host = User::where('email', 'host@islandevents.example')->firstOrFail();
    }

    private function hostEvent(string $status): Event
    {
        $event = app(EventManagementService::class)->eventsQuery($this->host)->firstOrFail();
        $event->forceFill(['status' => $status, 'is_ordering_open' => $status === 'published'])->save();

        return $event;
    }

    private function audited(Event $event, string $action): bool
    {
        return SecurityAuditLog::where('action', $action)->where('target_id', $event->id)->exists();
    }

    public function test_saving_the_edit_form_is_audited(): void
    {
        $event = $this->hostEvent('draft');

        $this->actingAs($this->host)->put(route('events.update', $event->id), [
            'title' => 'Renamed Fish Fry', 'status' => 'draft',
        ] + $this->eventComplianceFields())->assertRedirect(route('events.edit', $event->id));

        $this->assertSame('Renamed Fish Fry', $event->fresh()->title);
        $this->assertTrue($this->audited($event, 'event_updated'));
    }

    public function test_unpublishing_and_closing_orders_are_audited(): void
    {
        $event = $this->hostEvent('published');

        $this->actingAs($this->host)->post(route('events.toggle-ordering', $event->id))->assertRedirect();
        $this->assertFalse((bool) $event->fresh()->is_ordering_open);
        $this->assertTrue($this->audited($event, 'event_ordering_closed'));

        $this->actingAs($this->host)->post(route('events.unpublish', $event->id))->assertRedirect();
        $this->assertSame('unpublished', $event->fresh()->status);
        $this->assertTrue($this->audited($event, 'event_status_changed'));
    }

    public function test_a_draft_cannot_be_opened_for_orders(): void
    {
        $event = $this->hostEvent('draft');

        $this->actingAs($this->host)->post(route('events.toggle-ordering', $event->id))->assertSessionHas('error');

        $this->assertFalse((bool) $event->fresh()->is_ordering_open);
    }

    public function test_an_invalid_starter_menu_item_creates_nothing(): void
    {
        $before = Event::withoutGlobalScopes()->count();

        try {
            app(EventManagementService::class)->createEvent($this->host, [
                'title' => 'Half-made Curry Night',
                'menu_items' => [
                    ['name' => 'Curry Goat', 'pricing_type' => 'fixed', 'price_usd' => 12],
                    ['name' => 'Build your own plate', 'pricing_type' => 'customizable'],
                ],
            ]);
            $this->fail('An invalid starter menu item should stop the event being created.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('option group', $e->getMessage());
        }

        $this->assertSame($before, Event::withoutGlobalScopes()->count());
        $this->assertFalse(SecurityAuditLog::where('action', 'event_created')->where('details', 'like', '%Half-made Curry Night%')->exists());
    }
}
