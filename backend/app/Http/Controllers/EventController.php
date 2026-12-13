<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Affiliate;
use App\Models\Event;
use App\Models\EventClaim;
use App\Models\Order;
use App\Models\SavedEvent;
use App\Models\TargetMarket;
use App\Models\UsState;
use App\Services\Checkout\DiscountService;
use App\Services\Checkout\ListingStock;
use App\Services\Discovery\EventSearchService;
use App\Services\Discovery\HomeSections;
use App\Services\Discovery\PastEventSearch;
use App\Services\Events\EventPageData;
use App\Services\Events\EventPurchaseEligibility;
use App\Support\DirectoryListing;
use App\Support\GeneratedFlyer;
use App\Traits\FindsManagedEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The public side of events: the discovery listing and its type-ahead, the event page, and the typographic flyer
 * for events without artwork. Hosts create and manage events in EventEditorController, EventPublicationController
 * and EventFlyerController.
 */
class EventController extends Controller
{
    use FindsManagedEvents;

    public function __construct(private readonly EventPageData $pageData) {}

    /**
     * Display a listing of events for the active organizer.
     * Enforces configurable browsing policy (require_login_for_browsing).
     */
    public function index(Request $request): mixed
    {
        if (config('events.require_login_for_browsing', false) && ! auth()->check()) {
            if ($request->wantsJson()) {
                return response()->json(['error' => 'Authentication required: Please sign in to browse events.'], 401);
            }

            return redirect()->guest(route('login'))->with('error', 'Please sign in to browse events.');
        }

        // Server-side faceted search: every filter runs in SQL (or the PHP price pipeline)
        // against the full catalog, and the chosen filters stay in the URL via withQueryString.
        // The "Past events" tab (?when=past) searches events that are over, most recent first (decision 0013).
        $isPast = $request->query('when') === 'past';
        $result = $isPast ? app(PastEventSearch::class)->search($request) : app(EventSearchService::class)->search($request);
        $events = $result['paginator'];

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'data' => $events->items(),
                'links' => ['first' => $events->url(1), 'last' => $events->url($events->lastPage()),
                    'prev' => $events->previousPageUrl(), 'next' => $events->nextPageUrl()],
                'meta' => ['current_page' => $events->currentPage(), 'last_page' => $events->lastPage(),
                    'per_page' => $events->perPage(), 'total' => $events->total()],
                'facets' => $result['facets'],
                'filters' => $result['filters'],
            ]);
        }

        $savedEventIds = $request->user()
            ? SavedEvent::where('user_id', $request->user()->id)
                ->whereIn('event_id', $events->getCollection()->pluck('id'))
                ->pluck('event_id')
            : collect();
        $popularEvents = $isPast ? collect() : HomeSections::build()['trending'];
        if (($result['filters']['when'] ?? '') === '2027') {
            $popularEvents = $popularEvents->filter(fn (Event $event) => str_starts_with((string) $event->event_date_iso, '2027-'));
        }
        if ($popularEvents->isNotEmpty()) {
            $popularOrderCounts = Order::withoutGlobalScopes()
                ->whereIn('event_id', $popularEvents->pluck('id'))
                ->whereIn('status', ['paid', 'confirmed', 'partially_refunded'])
                ->selectRaw('event_id, COUNT(*) as orders_count')
                ->groupBy('event_id')
                ->pluck('orders_count', 'event_id');
            $popularEvents = $popularEvents->filter(fn (Event $event) => isset($popularOrderCounts[$event->id]));
        }
        $popularEvents = $popularEvents->take(4)->values();

        return view('events.index', [
            'events' => $events,
            'states' => UsState::where('is_enabled', true)->orderBy('name')->get(),
            'markets' => TargetMarket::where('is_enabled', true)->orderBy('city')->get(),
            'facets' => $result['facets'],
            'filters' => $result['filters'],
            'savedEventIds' => $savedEventIds,
            'stock' => $result['stock'],
            'mapPins' => $result['map_pins'],
            'when' => $isPast ? 'past' : $result['filters']['when'],
            'popularEvents' => $popularEvents,
            'popularStock' => ListingStock::forEvents($popularEvents, $request->user()?->id),
        ]);
    }

    /** Type-ahead suggestions for the discovery search box (public JSON). */
    public function suggest(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:120']]);
        $out = app(EventSearchService::class)->suggestions($data['q']);

        return response()->json([
            'events' => collect($out['events'])->map(fn ($e) => [
                'id' => $e->id, 'title' => $e->title, 'city' => $e->city, 'state' => $e->state_code,
                'url' => route('events.show', $e->id),
            ])->values(),
            'categories' => $out['categories']->map(fn ($c) => ['label' => $c->label, 'count' => (int) $c->count])->values(),
            'cities' => $out['cities']->map(fn ($c) => ['label' => $c->label, 'state' => $c->state_code, 'count' => (int) $c->count])->values(),
        ]);
    }

    /**
     * The typographic flyer shown for an event without uploaded artwork. Only published events are drawn;
     * anything else gets the plain placeholder, so a draft's name is never exposed through this URL.
     */
    public function generatedFlyer(string $id): Response|BinaryFileResponse
    {
        $event = Event::allTenants()->whereKey($id)->where('status', 'published')->where('visibility', '!=', 'private')->first();
        if (! $event) {
            return response()->file(public_path('images/event-placeholder.svg'), ['Content-Type' => 'image/svg+xml']);
        }

        return response(GeneratedFlyer::svg($event), 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'public, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Display the specified event.
     * Enforces configurable browsing policy (require_login_for_browsing).
     */
    public function show(Request $request, string $id): mixed
    {
        if (config('events.require_login_for_browsing', false) && ! auth()->check()) {
            if ($request->wantsJson()) {
                return response()->json(['error' => 'Authentication required: Please sign in to view this event.'], 401);
            }

            return redirect()->guest(route('login'))->with('error', 'Please sign in to view this event.');
        }

        $event = Event::with(['menuItems', 'mediaItems', 'performers', 'venueAreas', 'translations'])->findOrFail($id);
        // A promoter's link (?ref=CODE): remember them for this buyer's session, so their sale is credited.
        if ($request->filled('ref')) {
            $affiliate = Affiliate::where('event_id', $event->id)->where('is_active', true)
                ->where('code', DiscountService::normalize((string) $request->query('ref')))->first();
            if ($affiliate) {
                $request->session()->put("affiliate.{$event->id}", $affiliate->id);
            }
        }

        // Only published events are public. Draft, unpublished and cancelled events are visible to the people
        // who manage them, and behave as not found for everyone else (including via an event QR short link).
        if (($event->status !== 'published' || $event->visibility === 'private') && ! $this->canManageEvent($request, $event)) {
            abort(404);
        }

        if ($request->wantsJson()) {
            $managing = $this->canManageEvent($request, $event);
            if (! $managing && $event->relationLoaded('mediaItems')) {
                $event->setRelation('mediaItems', $event->mediaItems->reject(fn ($media) => $media->isHidden())->values());
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'event' => $managing ? $event->makeVisible(['virtual_url', 'virtual_access_instructions']) : $event,
                    'is_ordering_allowed' => $event->isOrderingAllowed() && ! EventPurchaseEligibility::isClosed($event),
                    'listing_source' => DirectoryListing::is($event) ? DirectoryListing::DIRECTORY : DirectoryListing::HOSTED,
                ],
            ]);
        }

        // Remember this view for the homepage "Picked for you" rail (guests included: it is
        // session-scoped, never shared between visitors).
        $recentIds = collect($request->session()->get('recently_viewed', []))
            ->reject(fn ($id) => (string) $id === (string) $event->id)
            ->prepend((string) $event->id)->take(12)->values()->all();
        $request->session()->put('recently_viewed', $recentIds);

        // A directory listing gets its own page: attribution, source and the organizer's ticket link, and none of
        // the hosted page's tickets, menu, cart or reviews (decision 0015).
        if (DirectoryListing::is($event)) {
            return view('events.directory-show', [
                'event' => $event,
                'relatedEvents' => $this->pageData->relatedEvents($event),
                'pendingClaim' => $request->user()
                    ? EventClaim::where('event_id', $event->id)->where('user_id', $request->user()->id)->where('status', EventClaim::PENDING)->exists()
                    : false,
            ]);
        }

        return view('events.show', ['event' => $event]
            + $this->pageData->purchaseOptions($event)
            + ['relatedEvents' => $this->pageData->relatedEvents($event)]
            + $this->pageData->reviews($event, $request->user())
            + [
                'attendeeCount' => $this->pageData->attendeeCount($event),
                'fundraising' => $this->pageData->fundraising($event),
                // Structured parking zones drawn on the venue plan (kind = parking).
                'parkingAreas' => $event->venueAreas->where('kind', 'parking')->values(),
            ]
            + $this->pageData->applyTranslation($event, $request->query('lang')));
    }
}
