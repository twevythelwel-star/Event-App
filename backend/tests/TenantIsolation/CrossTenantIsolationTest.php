<?php

declare(strict_types=1);

namespace Tests\TenantIsolation;

use App\Http\Middleware\EnsureTenantAccess;
use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderPlacementService;
use App\Services\TenantContext;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\DemoOrdersSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * The demo host manages org-kingston-youth only. Every management route, called with another organizer's
 * event or order, must refuse: nothing about the other organizer is shown or changed.
 */
class CrossTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const OTHER_EVENT = 'evt-hellshire-sunset-fry';

    /**
     * Route URIs (prefix match) that manage an organizer's event or order and so must be closed to other organizers.
     *
     * @var list<string>
     */
    private const MANAGEMENT_PREFIXES = [
        'host/events/{event}',
        'api/v1/host/events/{eventId}',
        'api/v1/host/live/events/{eventId}',
        'api/v1/ai/events/{eventId}',
        'api/v1/operations/events/{eventId}',
        'api/v1/operations/orders/{orderId}',
        'api/v1/events/{event}/offline-data',
        'events/{id}/edit',
        'events/{id}/preview',
        'events/{id}/review',
        'events/{id}/cancel',
        'events/{id}/duplicate',
        'events/{id}/flyer',
        'events/{id}/menu-studio',
        'events/{id}/partners',
        'events/{id}/photos',
        'events/{id}/publish',
        'events/{id}/unpublish',
        'events/{id}/qr',
        'events/{id}/requirements',
        'events/{id}/schedule-studio',
        'events/{id}/ticketing',
        'events/{id}/toggle-ordering',
        'events/{id}/venue-designer',
    ];

    private Order $otherOrganizerOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class, DemoOrdersSeeder::class]);

        $otherEvent = TenantContext::withoutTenantScope(fn () => Event::whereKey(self::OTHER_EVENT)->with('menuItems')->firstOrFail());
        $result = TenantContext::withoutTenantScope(fn () => app(OrderPlacementService::class)->placeOrder($otherEvent, [
            'customer_name' => 'Other Guest',
            'customer_phone' => '+1 876 555 0300',
            'method' => 'bank',
            'currency' => 'JMD',
            'payment_reference' => 'JN-0001',
            'sender_name' => 'Other Guest',
            'items' => [['menu_item_id' => $otherEvent->menuItems->firstWhere('pricing_type', 'fixed')->id, 'quantity' => 1]],
        ], $this->user('attendee')));
        $this->otherOrganizerOrder = $result['order'];
    }

    public function test_the_other_event_belongs_to_another_organizer(): void
    {
        $this->assertNotSame('org-kingston-youth', Event::allTenants()->findOrFail(self::OTHER_EVENT)->organizer_id);
        $this->assertNotSame('org-kingston-youth', $this->otherOrganizerOrder->organizer_id);
    }

    public function test_host_cannot_use_any_management_route_on_another_organizers_records(): void
    {
        $host = $this->user('host');
        $routes = $this->managementRoutes();
        $this->assertGreaterThan(100, count($routes), 'The management route sweep found too few routes.');

        $leaks = [];
        foreach ($routes as [$method, $uri]) {
            $response = $this->actingAs($host)->json($method, $uri);
            $status = $response->getStatusCode();

            if (! in_array($status, [403, 404], true)) {
                $leaks[] = "{$method} /{$uri} answered {$status}";
            }
        }

        $this->assertSame([], $leaks, "Cross-organizer requests that were not refused:\n".implode("\n", $leaks));
    }

    public function test_every_management_route_is_behind_the_tenant_boundary(): void
    {
        $unguarded = [];

        /** @var Route $route */
        foreach (app('router')->getRoutes() as $route) {
            if (! $this->isManagementRoute($route)) {
                continue;
            }
            $guarded = collect($route->gatherMiddleware())->contains(fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'tenant'));
            if (! $guarded) {
                $unguarded[] = implode('|', $route->methods()).' /'.$route->uri();
            }
        }

        $this->assertSame([], $unguarded, "Management routes without the 'tenant' middleware:\n".implode("\n", $unguarded));
    }

    /**
     * Routes naming an organizer-owned record (EnsureTenantAccess::RECORD_PARAMETERS) are management routes too, as are
     * menu writes by event slug. The only exceptions are the buyer's own records and the public menu and checkout.
     */
    public function test_every_route_naming_an_organizer_record_is_behind_the_tenant_boundary(): void
    {
        $buyerOrPublic = [
            'GET|HEAD /passes/{purchase}',
            'POST /refund-requests/{refundRequest}/cancel',
            'GET|HEAD /events/{eventSlug}/menu',
            'POST /api/v1/events/{eventSlug}/orders',
        ];
        $recordPattern = '/\{('.implode('|', array_keys(EnsureTenantAccess::RECORD_PARAMETERS)).'|eventSlug)\}/';
        $checked = 0;
        $unguarded = [];

        /** @var Route $route */
        foreach (app('router')->getRoutes() as $route) {
            $name = implode('|', $route->methods()).' /'.$route->uri();
            if (! preg_match($recordPattern, $route->uri()) || in_array($name, $buyerOrPublic, true)) {
                continue;
            }
            $checked++;
            $guarded = collect($route->gatherMiddleware())->contains(fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'tenant'));
            if (! $guarded) {
                $unguarded[] = $name;
            }
        }

        $this->assertGreaterThanOrEqual(15, $checked, 'The organizer-record route sweep found too few routes.');
        $this->assertSame([], $unguarded, "Organizer-record routes without the 'tenant' middleware:\n".implode("\n", $unguarded));
    }

    public function test_organizer_member_still_reaches_their_own_event(): void
    {
        $this->actingAs($this->user('host'))
            ->get('/events/evt-kingston-harbour-fry/edit')
            ->assertOk();

        $this->actingAs($this->user('host'))
            ->getJson('/api/v1/host/live/events/evt-kingston-harbour-fry')
            ->assertOk();
    }

    public function test_partner_document_routes_answer_404_for_a_non_numeric_index(): void
    {
        // Regression: a non-numeric {index} reached an int parameter and answered 500.
        $host = $this->user('host');
        $base = '/events/evt-kingston-harbour-fry/partners/applications/missing/documents/not-a-number';

        $this->actingAs($host)->get($base.'/download')->assertNotFound();
        $this->actingAs($host)->delete($base)->assertNotFound();
    }

    public function test_cross_tenant_refusals_do_not_reveal_identifiers(): void
    {
        config(['app.debug' => false]);

        $response = $this->actingAs($this->user('host'))
            ->getJson('/api/v1/host/live/events/'.self::OTHER_EVENT)
            ->assertNotFound();

        $this->assertSame(['message'], array_keys($response->json()));
        $this->assertStringNotContainsString($this->otherOrganizerOrder->organizer_id, $response->getContent());
    }

    /**
     * Every management route, filled in with the other organizer's event or order.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function managementRoutes(): array
    {
        $routes = [];

        /** @var Route $route */
        foreach (app('router')->getRoutes() as $route) {
            if (! $this->isManagementRoute($route)) {
                continue;
            }

            $filled = preg_replace_callback('/\{(\w+)\??\}/', fn (array $m): string => match ($m[1]) {
                'event', 'id', 'eventId', 'eventSlug' => self::OTHER_EVENT,
                'order', 'orderId' => (string) $this->otherOrganizerOrder->id,
                'itemId' => (string) $this->otherOrganizerOrder->items()->value('id'),
                'format' => 'svg',
                'index' => '0',
                default => 'probe-missing',
            }, $route->uri());

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = [$method, $filled];
            }
        }

        return $routes;
    }

    private function isManagementRoute(Route $route): bool
    {
        $uri = $route->uri();
        if ($uri === 'events/{id}') {
            return in_array('PUT', $route->methods(), true); // GET is the public event page
        }
        if (str_starts_with($uri, 'events/{id}/flyer.svg')) {
            return false; // public generated artwork
        }

        return collect(self::MANAGEMENT_PREFIXES)->contains(fn (string $prefix): bool => str_starts_with($uri, $prefix));
    }

    private function user(string $who): User
    {
        return User::where('email', "{$who}@islandevents.example")->firstOrFail();
    }
}
