<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreEventRequest;
use App\Http\Requests\UploadFlyerRequest;
use App\Models\Affiliate;
use App\Models\Event;
use App\Models\EventQrCode;
use App\Models\EventReview;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\OrganizerFollow;
use App\Models\SavedEvent;
use App\Models\TargetMarket;
use App\Models\Ticket;
use App\Models\UsState;
use App\Services\Checkout\DiscountService;
use App\Services\Checkout\PaymentOptions;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\Compliance\EventComplianceService;
use App\Services\Discovery\EventSearchService;
use App\Services\EventManagementService;
use App\Services\EventQr\EventQrService;
use App\Services\Events\EventMediaService;
use App\Services\Events\EventPublicationReadiness;
use App\Services\Events\HostPaymentPolicySync;
use App\Services\Events\ManageableEvents;
use App\Services\Events\TicketTierForm;
use App\Services\LocationAddressNormalizer;
use App\Services\Pricing\ChargeCalculator;
use App\Services\TenantContext;
use App\Support\Currency;
use App\Support\EventListing;
use App\Support\GeneratedFlyer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EventController extends Controller
{
    public function __construct(
        private readonly EventManagementService $events,
        private readonly ManageableEvents $manageable,
        private readonly HostPaymentPolicySync $paymentOptions,
        private readonly TicketTierForm $tierForm,
    ) {}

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
        $result = app(EventSearchService::class)->search($request);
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

        return view('events.index', [
            'events' => $events,
            'states' => UsState::where('is_enabled', true)->orderBy('name')->get(),
            'markets' => TargetMarket::where('is_enabled', true)->orderBy('city')->get(),
            'facets' => $result['facets'],
            'filters' => $result['filters'],
            'savedEventIds' => $savedEventIds,
            'stock' => $result['stock'],
            'mapPins' => $result['map_pins'],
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

    /** Search analytics for administrators: top terms, zero-result queries, totals. */
    public function searchAnalytics(Request $request): JsonResponse
    {
        $days = min(365, max(1, (int) $request->query('days', 30)));

        return response()->json(app(EventSearchService::class)->analytics($days));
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
     * Preview the event as it will appear to the public.
     * Only accessible to event managers. Reuses the actual show view with preview mode flag.
     */
    public function preview(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);

        // Everything below is read from the event's own configuration; ordering itself happens in CheckoutController.
        $currency = $event->currency ?: Currency::defaultCode();
        $tiers = TicketTierCatalog::sellable($event);
        $menu = $event->menuItems->where('is_active', true)->sortBy('sort_order')->values();
        $availability = EventListing::availability($event);
        $fromPriceText = EventListing::fromPriceText($event);
        $canOrder = in_array($availability['key'], ['on_sale', 'food'], true)
            || ($event->isOrderingAllowed() && $menu->isNotEmpty() && $event->supports_food_ordering);

        // Accepted payment methods: names only. Account details are shown on the customer's own order.
        $paymentMethods = PaymentOptions::forEvent($event);
        $chargeRules = (new ChargeCalculator)->applicableRules($event);
        $packagingFeeMinor = $menu->isNotEmpty() ? (int) $event->packaging_fee_minor : 0;
        $policy = HostPaymentPolicy::where('organizer_id', $event->organizer_id)->first();

        $qr = EventQrCode::where('event_id', $event->id)->first();
        $eventQr = $qr && $qr->isReady()
            ? ['image' => route('event-qr.public', $qr->public_code), 'link' => route('event-qr.resolve', $qr->public_code)]
            : null;

        return view('events.preview', compact('event', 'tiers', 'menu', 'currency', 'availability', 'fromPriceText', 'canOrder',
            'paymentMethods', 'chargeRules', 'packagingFeeMinor', 'policy', 'eventQr'));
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
        if (($event->status !== 'published' || $event->visibility === 'private') && ! $this->canManage($request, $event)) {
            abort(404);
        }

        if ($request->wantsJson()) {
            $managing = $this->canManage($request, $event);
            if (! $managing && $event->relationLoaded('mediaItems')) {
                $event->setRelation('mediaItems', $event->mediaItems->reject(fn ($media) => $media->isHidden())->values());
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'event' => $managing ? $event->makeVisible(['virtual_url', 'virtual_access_instructions']) : $event,
                    'is_ordering_allowed' => $event->isOrderingAllowed(),
                ],
            ]);
        }

        // Everything below is read from the event's own configuration; ordering itself happens in CheckoutController.
        $currency = $event->currency ?: Currency::defaultCode();
        $tiers = TicketTierCatalog::sellable($event);
        $menu = $event->menuItems->where('is_active', true)->sortBy('sort_order')->values();
        $availability = EventListing::availability($event);
        $fromPriceText = EventListing::fromPriceText($event);
        $canOrder = in_array($availability['key'], ['on_sale', 'food'], true)
            || ($event->isOrderingAllowed() && $menu->isNotEmpty() && $event->supports_food_ordering);

        // Accepted payment methods: names only. Account details are shown on the customer's own order.
        $paymentMethods = PaymentOptions::forEvent($event);
        $chargeRules = (new ChargeCalculator)->applicableRules($event);
        $packagingFeeMinor = $menu->isNotEmpty() ? (int) $event->packaging_fee_minor : 0;
        $policy = HostPaymentPolicy::where('organizer_id', $event->organizer_id)->first();

        // Remember this view for the homepage "Picked for you" rail (guests included Ã¢â‚¬â€ it is
        // session-scoped, never shared between visitors).
        $recentIds = collect($request->session()->get('recently_viewed', []))
            ->reject(fn ($id) => (string) $id === (string) $event->id)
            ->prepend((string) $event->id)->take(12)->values()->all();
        $request->session()->put('recently_viewed', $recentIds);

        // Related events: same category or same city first, then soonest upcoming. Bounded query.
        $relatedQuery = Event::allTenants()->with(['menuItems' => fn ($q) => $q->where('is_active', true)])
            ->where('status', 'published')->where('visibility', 'public')->whereKeyNot($event->id)
            ->where(fn ($q) => $q->whereNull('event_date_iso')->orWhereDate('event_date_iso', '>=', now()->toDateString()));
        if ($event->category || $event->city) {
            $relatedQuery->where(function ($q) use ($event) {
                if ($event->category) {
                    $q->where('category', $event->category);
                }
                if ($event->city) {
                    $q->orWhereRaw('LOWER(city) = ?', [mb_strtolower((string) $event->city)]);
                }
            });
        }
        $relatedEvents = $relatedQuery
            ->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')->limit(12)->get()
            ->reject(fn (Event $related) => EventListing::hasEnded($related))
            ->sortBy(fn (Event $related) => ($event->category && $related->category === $event->category ? 0 : 2)
                + (mb_strtolower((string) $related->city) === mb_strtolower((string) $event->city) ? 0 : 1))
            ->take(4)->values();

        if ($relatedEvents->isEmpty()) {
            $relatedEvents = Event::allTenants()->with(['menuItems' => fn ($q) => $q->where('is_active', true)])
                ->where('status', 'published')->where('visibility', 'public')->whereKeyNot($event->id)
                ->where(fn ($q) => $q->whereNull('event_date_iso')->orWhereDate('event_date_iso', '>=', now()->toDateString()))
                ->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')->limit(4)->get()
                ->reject(fn (Event $related) => EventListing::hasEnded($related))->values();
        }

        $qr = EventQrCode::where('event_id', $event->id)->first();
        $eventQr = $qr && $qr->isReady() && $event->status === 'published'
            ? ['image' => route('event-qr.public', $qr->public_code), 'link' => route('event-qr.resolve', $qr->public_code)]
            : null;

        // Reviews: public aggregate + latest visible reviews, plus whether this
        // signed-in customer can leave one (settled order) and their own review.
        $ratingSummary = $event->ratingSummary();
        $visibleReviews = EventReview::where('event_id', $event->id)->where('is_visible', true)
            ->with('user:id,name')->latest('created_at')->limit(6)->get();
        $reviewData = ['can_review' => false, 'existing' => null];
        $followingOrganizer = false;
        if ($request->user()) {
            $reviewData['can_review'] = Order::allTenants()->where('event_id', $event->id)
                ->where('user_id', $request->user()->id)
                ->whereIn('status', ['paid', 'partially_paid', 'confirmed', 'completed'])->exists();
            $reviewData['existing'] = EventReview::where('event_id', $event->id)
                ->where('user_id', $request->user()->id)->first();
            $followingOrganizer = OrganizerFollow::where('user_id', $request->user()->id)
                ->where('organizer_id', $event->organizer_id)->exists();
        }

        // Social proof: how many tickets are held for settled orders, when the host shows it.
        $attendeeCount = $event->show_attendee_count
            ? Ticket::whereHas('order', fn ($q) => $q->allTenants()
                ->where('event_id', $event->id)
                ->whereIn('status', ['paid', 'partially_paid', 'confirmed', 'completed', 'partially_refunded']))
                ->count()
            : null;

        // Fundraising progress: donation (custom-amount) line totals on settled orders.
        $fundraising = null;
        if ($event->fundraising_goal_minor) {
            $raisedMinor = (int) OrderItem::whereNotNull('custom_donation_amount')
                ->whereHas('order', fn ($q) => $q->allTenants()->where('event_id', $event->id)
                    ->whereIn('status', ['paid', 'partially_paid', 'confirmed', 'completed']))
                ->sum('line_total_minor');
            $fundraising = ['raised_minor' => $raisedMinor, 'goal_minor' => (int) $event->fundraising_goal_minor];
        }

        // Structured parking zones drawn on the venue plan (kind = parking).
        $parkingAreas = $event->venueAreas->where('kind', 'parking')->values();

        // Translated content: ?lang= must match a language declared on the event
        // that also has a saved translation; fields overlay the originals in memory.
        $activeLang = null;
        $translationLangs = collect($event->languages ?? [])
            ->map(fn ($l) => Str::lower(trim((string) $l)))->filter()->unique()->values();
        $availableTranslations = $event->translations
            ->filter(fn ($t) => $translationLangs->contains(Str::lower($t->locale)))
            ->keyBy(fn ($t) => Str::lower($t->locale));
        $requestedLang = Str::lower(trim((string) $request->query('lang')));
        if ($requestedLang !== '' && $availableTranslations->has($requestedLang)) {
            $t = $availableTranslations->get($requestedLang);
            foreach (['title', 'summary', 'description', 'venue_instructions'] as $field) {
                if (filled($t->{$field})) {
                    $event->{$field} = $t->{$field};
                }
            }
            $activeLang = $requestedLang;
        }

        return view('events.show', compact('event', 'tiers', 'menu', 'currency', 'availability', 'fromPriceText', 'canOrder',
            'paymentMethods', 'chargeRules', 'packagingFeeMinor', 'policy', 'eventQr', 'relatedEvents',
            'ratingSummary', 'visibleReviews', 'reviewData', 'followingOrganizer', 'fundraising', 'parkingAreas',
            'activeLang', 'availableTranslations', 'attendeeCount'));
    }

    private function canManage(Request $request, Event $event): bool
    {
        if (! $request->user()) {
            return false;
        }

        try {
            $this->managedEvent($request, (string) $event->id);

            return true;
        } catch (ModelNotFoundException) {
            return false;
        }
    }

    /**
     * The event, if the signed-in user may manage it (their organizer's event, or any event for a System
     * Administrator). Anyone else gets "not found", the same as for an event that does not exist.
     */
    private function managedEvent(Request $request, string $id): Event
    {
        $user = $request->user();
        if (! $user) {
            abort(404);
        }

        return $this->manageable->find($user, $id);
    }

    /** The organizer a new event belongs to (ManageableEvents::organizerForNewEvent), or null when that is not clear. */
    private function organizerForNewEvent(Request $request): ?string
    {
        return $this->manageable->organizerForNewEvent($request->user(), TenantContext::id(), (string) $request->input('organizer_id', ''));
    }

    /**
     * Starter menu items from the create form, in the shape the menu service takes.
     *
     * @param  array<int|string, mixed>  $rows  request input
     * @return array<int|string, mixed>
     */
    private static function menuItemsFromForm(array $rows, string $currency): array
    {
        foreach ($rows as $index => &$item) {
            if (! is_array($item)) {
                continue;
            }
            $item['currency'] = $currency;
            $item['available_stock'] = ($item['available_stock'] ?? '') !== '' ? (int) $item['available_stock'] : null;
            $item['allow_special_instructions'] = (bool) ($item['allow_special_instructions'] ?? false);
            $item['sort_order'] = (int) $index;
        }
        unset($item);

        return $rows;
    }

    /**
     * Show the form for creating a new event.
     * Requires active Event Host privileges.
     */
    public function create(Request $request): mixed
    {
        $user = $request->user();

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Event creation form metadata',
            ]);
        }

        if ($request->filled('draft')) {
            $draft = $this->manageable->find($user, (string) $request->query('draft'));
            abort_unless($draft->status === 'draft', 404);
            $draft->load(['menuItems' => fn ($query) => $query->withoutGlobalScopes()->orderBy('sort_order')]);
        }

        $organizerId = isset($draft) ? (string) $draft->organizer_id : ($user ? $this->organizerForNewEvent($request) : null);
        $paymentPolicy = $this->paymentOptions->forForm($organizerId);

        return view('events.create', [
            'states' => UsState::where('is_enabled', true)->orderBy('name')->get(),
            'markets' => TargetMarket::where('is_enabled', true)->orderByDesc('is_featured')->orderBy('discovery_priority')->get(),
            'timezones' => LocationAddressNormalizer::supportedTimezones(),
            'traditions' => (array) config('traditions', []),
            'draft' => isset($draft) ? $draft : null,
            'paymentPolicy' => $paymentPolicy,
        ]);
    }

    /** Save a server-confirmed draft snapshot during the creation workflow. */
    public function autosave(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'ticket_tiers_submitted' => ['sometimes', 'boolean'],
            'title' => ['nullable', 'string', 'max:255'],
            'tagline' => ['nullable', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:128', 'regex:/^[a-z0-9-]+$/'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category' => ['nullable', 'string', 'max:128'],
            'traditions' => ['nullable', 'array', 'max:4'],
            'traditions.*' => ['string', Rule::in(array_keys((array) config('traditions', [])))],
            'event_date_iso' => ['nullable', 'date_format:Y-m-d'],
            'date_str' => ['nullable', 'string', 'max:128'],
            'time_str' => ['nullable', 'string', 'max:128'],
            'timezone' => ['nullable', Rule::in(LocationAddressNormalizer::supportedTimezones())],
            'venue_name' => ['nullable', 'string', 'max:255'], 'street_address' => ['nullable', 'string', 'max:255'],
            'venue_building_name' => ['nullable', 'string', 'max:180'], 'city' => ['nullable', 'string', 'max:120'],
            'state_code' => ['nullable', 'string', 'size:2', Rule::exists('us_states', 'code')->where('is_enabled', true)], 'zip_code' => ['nullable', 'regex:/^\d{5}(?:-\d{4})?$/'],
            'organizer_name' => ['nullable', 'string', 'max:255'], 'organizer_phone' => ['nullable', 'string', 'max:32'],
            'organizer_whatsapp' => ['nullable', 'string', 'max:32'], 'organizer_email' => ['nullable', 'email', 'max:255'],
            'advance_order_deadline' => ['nullable', 'date'], 'packaging_fee_usd' => ['nullable', 'numeric', 'min:0'],
            'pickup_instructions' => ['nullable', 'string', 'max:1000'], 'refund_policy_deadline_hours' => ['nullable', 'integer', 'min:0', 'max:720'],
            'refund_policy_notes' => ['nullable', 'string', 'max:2000'],
            'payment_policy_submitted' => ['nullable', 'boolean'],
            'enable_cash' => ['nullable', 'boolean'],
            'enable_zelle' => ['nullable', 'boolean'],
            'enable_cashapp' => ['nullable', 'boolean'],
            'enable_bank' => ['nullable', 'boolean'],
            'zelle_handle' => ['nullable', 'string', 'max:128', 'regex:/^([^\s@]+@[^\s@]+\.[^\s@]+|\+?[0-9][0-9\s().-]{6,})$/'],
            'zelle_instructions' => ['nullable', 'string', 'max:2000'],
            'cashapp_handle' => ['nullable', 'string', 'max:64', 'regex:/^\$?[A-Za-z0-9_]{1,20}$/'],
            'cash_app_instructions' => ['nullable', 'string', 'max:2000'],
            'bank_transfer_instructions' => ['nullable', 'string', 'max:2000'],
            'require_transfer_reference' => ['nullable', 'boolean'],
            'require_sender_name' => ['nullable', 'boolean'],
            'ticket_tiers' => ['nullable', 'array', 'max:20'], 'ticket_tiers.*.name' => ['nullable', 'string', 'max:120'],
            'ticket_tiers.*.price' => ['nullable', 'numeric', 'min:0'], 'ticket_tiers.*.available_stock' => ['nullable', 'integer', 'min:1'],
            'ticket_tiers.*.max_per_customer' => ['nullable', 'integer', 'min:1', 'max:100'],
            'ticket_tiers.*.description' => ['nullable', 'string', 'max:300'], 'ticket_tiers.*.sale_start' => ['nullable', 'date'],
            'ticket_tiers.*.sale_end' => ['nullable', 'date'],
        ]);

        $organizerId = $this->organizerForNewEvent($request);
        if ($organizerId === null) {
            return response()->json(['message' => 'Choose an organizer context before saving this draft.'], 422);
        }
        $title = trim((string) ($data['title'] ?? ''));
        $eventData = array_merge($data, [
            'title' => mb_strlen($title) >= 3 ? $title : 'Untitled event draft',
            'date_str' => $data['date_str'] ?? '', 'time_str' => $data['time_str'] ?? '',
            'venue_name' => $data['venue_name'] ?? '', 'organizer_name' => $data['organizer_name'] ?? $user->name,
            'organizer_phone' => $data['organizer_phone'] ?? $user->phone ?? '0000000',
            'advance_order_deadline' => $data['advance_order_deadline'] ?? now()->addDays(14)->toIso8601String(),
            'country_code' => 'US', 'currency' => 'USD', 'organizer_id' => $organizerId, 'status' => 'draft',
            'ticket_tiers' => collect($data['ticket_tiers'] ?? [])->filter(fn ($row) => filled($row['name'] ?? null) && is_numeric($row['price'] ?? null) && is_numeric($row['available_stock'] ?? null))
                ->map(fn ($row) => ['name' => $row['name'], 'price' => $row['price'], 'available_stock' => $row['available_stock'], 'max_per_customer' => min((int) ($row['max_per_customer'] ?? 1), (int) $row['available_stock']), 'description' => $row['description'] ?? '', 'sale_start' => $row['sale_start'] ?? null, 'sale_end' => $row['sale_end'] ?? null])->values()->all(),
        ]);
        if (filled($eventData['street_address'] ?? null) && filled($eventData['city'] ?? null) && filled($eventData['state_code'] ?? null) && filled($eventData['zip_code'] ?? null)) {
            $eventData = app(LocationAddressNormalizer::class)->normalize($eventData);
        } else {
            $eventData['timezone'] = ($eventData['timezone'] ?? null) ?: config('events.market.default_timezone', 'America/New_York');
        }
        $key = $request->input('creation_key');
        $existingDraft = $this->manageable->createdWithKey($organizerId, is_string($key) ? $key : null);
        if ($existingDraft !== null) {
            $this->paymentOptions->sync($user, $organizerId, $data);
            $event = $existingDraft;
        } else {
            $event = $this->events->createEvent($user, $eventData + ['creation_key' => is_string($key) ? $key : null]);
        }

        return response()->json(['saved' => true, 'event_id' => $event->id, 'resume_url' => route('events.create', ['draft' => $event->id]), 'edit_url' => route('events.edit', $event->id), 'saved_at' => now()->toIso8601String()], 201);
    }

    /**
     * Show the form for editing an existing event.
     */
    public function edit(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'data' => $event,
            ]);
        }

        // Only managers reach this screen (managedEvent). ensureFor() also creates the QR identity for events
        // made before QR codes existed.
        $qrService = app(EventQrService::class);
        $qr = $qrService->ensureFor($event);
        $qrDestination = $qrService->destinationUrl($qr);

        $paymentPolicy = $this->paymentOptions->forForm((string) $event->organizer_id);

        return view('events.edit', [
            'event' => $event,
            'qr' => $qr,
            'qrDestination' => $qrDestination,
            'states' => UsState::where('is_enabled', true)->orderBy('name')->get(),
            'markets' => TargetMarket::where('is_enabled', true)->orderByDesc('is_featured')->orderBy('discovery_priority')->get(),
            'timezones' => LocationAddressNormalizer::supportedTimezones(),
            'paymentPolicy' => $paymentPolicy,
        ]);
    }

    /**
     * Store a newly created event for the active organizer.
     */
    public function store(StoreEventRequest $request): mixed
    {
        $user = $request->user();

        // A draft may leave the address unfinished; the readiness check asks for it before publishing.
        $validated = app(LocationAddressNormalizer::class)->normalize($request->safe()->except(['flyer', 'ticket_tiers', 'menu_items'])
            + ['event_status' => 'draft']);
        $menuItems = (array) $request->validated('menu_items', []);
        if ($menuItems !== []) {
            $validated['menu_items'] = self::menuItemsFromForm($menuItems, (string) ($validated['currency'] ?? 'USD'));
        }
        if ($request->boolean('traditions_submitted')) {
            $validated['traditions'] = array_values(array_unique((array) $request->validated('traditions', [])));
        }
        // The country picker: an empty choice is a choice too. Synced by EventManagementService on create.
        unset($validated['country_ids_submitted']);
        if ($request->boolean('country_ids_submitted')) {
            $validated['country_ids'] = array_values(array_unique((array) $request->validated('country_ids', [])));
        }
        if ($request->boolean('ticket_tiers_submitted') || $request->has('ticket_tiers')) {
            $validated['ticket_tiers'] = $this->tierForm->toTiers((array) $request->validated('ticket_tiers', []), [], $validated['timezone'] ?? null);
        }
        $requestedStatus = $validated['status'] ?? 'draft';
        unset($validated['status']);
        $organizerId = $user ? $this->organizerForNewEvent($request) : null;
        if ($organizerId === null) {
            $message = 'Choose the organizer this event belongs to. Your account is not linked to exactly one organizer you can manage.';
            if ($request->wantsJson()) {
                return response()->json(['error' => $message], 403);
            }
            abort(403, $message);
        }
        $validated['organizer_id'] = $organizerId;

        // A refresh or retry of the same form (same creation key) returns the event it already created.
        if (($existing = $this->manageable->createdWithKey($organizerId, $validated['creation_key'] ?? null)) !== null) {
            return $request->wantsJson()
                ? response()->json(['success' => true, 'message' => 'This event was already created.', 'data' => $existing], 200)
                : redirect()->route('events.edit', $existing->id)->with('status', "'{$existing->title}' was already saved. You're editing it now.");
        }

        if (empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['title']).'-'.Str::random(6);
        }

        // The event, its ticket types, starter menu items and catalog links are created together or not at all
        // (createEvent's transaction). Creating an event from the form always needs its own Event Compliance
        // acknowledgement.
        try {
            app(EventComplianceService::class)->assertComplete($validated);
            $event = $this->events->createEvent($user, $validated);
        } catch (\InvalidArgumentException $e) {
            if ($request->wantsJson()) {
                return response()->json(['error' => $e->getMessage()], 422);
            }

            return back()->withInput()->withErrors(['compliance' => $e->getMessage()]);
        } catch (UniqueConstraintViolationException $e) {
            // Two submissions of the same form raced; the other one created the event.
            $existing = $this->manageable->createdWithKey($organizerId, $validated['creation_key'] ?? null);
            if ($existing === null) {
                throw $e;
            }

            return redirect()->route('events.edit', $existing->id)->with('status', "'{$existing->title}' was already saved. You're editing it now.");
        }

        // The flyer first, so the readiness check below sees it. A flyer that cannot be used never loses the event.
        $flyerProblem = $this->storeFlyerUpload($request, $event);
        $event->refresh();

        // Publishing runs the readiness check. If something is missing the event stays a saved draft and the host
        // sees the review screen: the form is not sent back, so trying again cannot create a second event.
        $publishProblem = null;
        if ($requestedStatus === 'published') {
            try {
                $event = $this->events->setStatus($user, $event->id, 'published');
            } catch (\InvalidArgumentException $exception) {
                $publishProblem = $exception->getMessage();
            }
        }
        if ($flyerProblem !== null && $publishProblem === null && ! $request->wantsJson()) {
            return redirect()->route('events.edit', $event->id)
                ->with('error', "'{$event->title}' is saved, but the flyer was not: {$flyerProblem}");
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $publishProblem ? 'Event saved as a draft. '.$publishProblem : 'Event created successfully',
                'data' => $event,
            ], 201);
        }

        if ($publishProblem !== null) {
            return redirect()->route('events.review', $event->id)
                ->with('error', "'{$event->title}' is saved as a draft. Finish the items below, then publish.");
        }

        return redirect()->route('events.edit', $event->id)->with('status', $event->status === 'published'
            ? "'{$event->title}' is published. Guests can now find it and buy tickets."
            : "'{$event->title}' is saved as a draft. Nothing is on sale until you publish it.");
    }

    /**
     * The final review before publishing: every readiness check, with links to the section that fixes it.
     */
    public function review(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        $issues = $this->events->publicationReadiness($event, $request->user());
        $menu = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')->where('is_active', true)->get();

        return view('events.review', [
            'event' => $event,
            'issues' => $issues,
            'blocking' => array_values(array_filter($issues, fn ($i) => $i['critical'])),
            'suggestions' => array_values(array_filter($issues, fn ($i) => ! $i['critical'])),
            'sections' => EventPublicationReadiness::SECTIONS,
            'tiers' => TicketTierCatalog::sellable($event),
            'itemCount' => $menu->reject(fn ($m) => $m->isPackage())->count(),
            'packageCount' => $menu->filter(fn ($m) => $m->isPackage())->count(),
        ]);
    }

    /**
     * Update the specified event from the edit form. Everything the form changes is saved through
     * EventManagementService::updateEvent, which checks it, saves it in one transaction and audits it.
     */
    public function update(StoreEventRequest $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        // A draft may keep an unfinished address (the readiness check asks for it before publishing).
        $changes = $request->safe()->except(['flyer', 'ticket_tiers', 'menu_items', 'country_ids', 'country_ids_submitted', 'traditions_submitted', 'ticket_tiers_submitted']);
        if ($request->boolean('traditions_submitted')) {
            // Unticking every box is a choice too: the event then shows no traditions.
            $changes['traditions'] = array_values(array_unique((array) $request->validated('traditions', [])));
        }
        if ($request->boolean('ticket_tiers_submitted')) {
            $changes['ticket_tiers'] = $this->tierForm->toTiers((array) $request->validated('ticket_tiers', []), (array) ($event->ticket_tiers ?? []), $event->timezone);
        }
        // Countries come from the picker and live in their own table; an empty choice is a choice too.
        if ($request->boolean('country_ids_submitted')) {
            $changes['country_ids'] = array_values(array_unique((array) $request->validated('country_ids', [])));
        }
        // Status and ordering are never set by saving the form: publishing goes through the readiness check
        // (setStatus) and ordering through toggleOrdering, so a crafted form cannot put a draft on sale.
        $requestedStatus = $changes['status'] ?? null;
        unset($changes['status'], $changes['is_ordering_open'], $changes['organizer_id'], $changes['creation_key']);

        try {
            $event = $this->events->updateEvent($request->user(), $event->id, $changes);
        } catch (\InvalidArgumentException $e) {
            if ($request->boolean('ticket_tiers_submitted') && stripos($e->getMessage(), 'ticket tier') !== false) {
                throw ValidationException::withMessages(['ticket_tiers' => $e->getMessage()]);
            }
            if ($request->wantsJson()) {
                return response()->json(['error' => $e->getMessage()], 422);
            }

            return back()->withInput()->withErrors(['compliance' => $e->getMessage()]);
        }

        $flyerProblem = $this->storeFlyerUpload($request, $event);
        $event->refresh();
        if ($flyerProblem !== null && ! $request->wantsJson()) {
            return redirect()->route('events.edit', $event->id)->with('error', "Your changes are saved, but the flyer was not: {$flyerProblem}");
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Event updated successfully',
                'data' => $event,
            ]);
        }

        // Asked to publish with the save: only through the readiness check.
        if ($requestedStatus === 'published' && $event->status !== 'published') {
            try {
                $this->events->setStatus($request->user(), $event->id, 'published');
            } catch (\InvalidArgumentException $e) {
                return redirect()->route('events.review', $event->id)->with('error', "Your changes are saved, but '{$event->title}' is not ready to publish yet.");
            }

            return redirect()->route('events.edit', $event->id)->with('status', "'{$event->title}' is saved and published.");
        }

        // Back to the form, so the host sees what was saved.
        return redirect()->route('events.edit', $event->id)->with('status', "Event '{$event->title}' saved.");
    }

    /**
     * Toggle advance ordering status.
     */
    public function toggleOrdering(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        // Only a published event can take orders; a draft is opened by publishing it, after the readiness check.
        try {
            $event = $this->events->setOrderingOpen($request->user(), $event->id, ! $event->is_ordering_open);
        } catch (\InvalidArgumentException $e) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $event->is_ordering_open ? 'Ordering opened' : 'Ordering closed',
                'is_ordering_open' => $event->is_ordering_open,
            ]);
        }

        return back()->with('status', $event->is_ordering_open ? 'Advance ordering opened.' : 'Advance ordering closed.');
    }

    /**
     * Upload an event flyer with tenant-scoped isolation.
     */
    public function uploadFlyer(UploadFlyerRequest $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        $problem = $this->storeFlyerUpload($request, $event);
        $event->refresh();

        if ($request->wantsJson()) {
            return $problem !== null
                ? response()->json(['success' => false, 'error' => $problem], 422)
                : response()->json([
                    'success' => true,
                    'message' => 'Flyer uploaded successfully',
                    'flyer_path' => $event->flyer_path,
                    'flyer_url' => $event->display_image_url,
                    'event' => $event,
                ]);
        }

        return $problem !== null ? back()->with('error', $problem) : back()->with('status', 'Flyer uploaded successfully.');
    }

    /**
     * Stores the request's flyer through the media service: checked, re-encoded (dropping EXIF and anything
     * appended), kept as the untouched original plus responsive variants, on the private disk under the event's
     * organizer. The host's alt text, focal point and optional crop (percent) come from the same form.
     *
     * @return string|null why the flyer could not be used, or null when it was stored (or none was sent)
     */
    private function storeFlyerUpload(Request $request, Event $event): ?string
    {
        if (! $request->hasFile('flyer')) {
            return null;
        }
        $crop = null;
        $cropFields = ['x' => 'flyer_crop_x', 'y' => 'flyer_crop_y', 'width' => 'flyer_crop_width', 'height' => 'flyer_crop_height'];
        if (collect($cropFields)->every(fn ($field) => is_numeric($request->input($field)))) {
            $crop = array_map(fn ($field) => max(0, min(100, (int) $request->input($field))), $cropFields);
            if ($crop['width'] < 10 || $crop['height'] < 10 || ($crop['x'] === 0 && $crop['y'] === 0 && $crop['width'] === 100 && $crop['height'] === 100)) {
                $crop = null;
            }
        }

        try {
            app(EventMediaService::class)->uploadFlyer(
                $request->user(), $event->id, $request->file('flyer'),
                $request->input('flyer_alt_text') ?: $event->flyer_alt_text,
                (int) ($request->input('flyer_position_x', $event->flyer_position_x ?? 50)),
                (int) ($request->input('flyer_position_y', $event->flyer_position_y ?? 50)),
                $crop,
            );
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Remove the promotional flyer from the event.
     */
    public function removeFlyer(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        // The same removal as the API: the original and every variant are deleted, and the change is audited.
        $event = app(EventMediaService::class)->removeFlyer($request->user(), $event->id);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Flyer removed successfully',
                'event' => $event,
            ]);
        }

        return back()->with('status', 'Flyer removed successfully.');
    }

    /**
     * Publish the event, making it publicly discoverable.
     */
    public function publish(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        try {
            $event = $this->events->setStatus($request->user(), $event->id, 'published');
        } catch (\InvalidArgumentException $e) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'error' => $e->getMessage(),
                    'issues' => $this->events->publicationReadiness($event, $request->user())], 422);
            }

            return redirect()->route('events.review', $event->id)->with('error', 'This event is not ready to publish yet. Finish the items below.');
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Event published successfully. Now visible to the public.',
                'event' => $event,
                'shareable_url' => $event->shareable_url,
                'social_meta' => $event->social_metadata,
            ]);
        }

        return back()->with('status', "Event '{$event->title}' published successfully.");
    }

    /**
     * Unpublish the event, temporarily withdrawing it from public view.
     */
    public function unpublish(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        try {
            $event = $this->events->setStatus($request->user(), $event->id, 'unpublished');
        } catch (\InvalidArgumentException $e) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Event unpublished. Hidden from anonymous visitors.',
                'event' => $event,
            ]);
        }

        return back()->with('status', "Event '{$event->title}' unpublished.");
    }

    /**
     * Cancel the event: it leaves discovery, ordering closes, and it can never be reopened. Existing orders and
     * tickets are kept so refunds can be handled. The host gives a reason, which is written to the audit log.
     */
    public function cancel(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $event = $this->events->cancelEvent($request->user(), $event->id, $data['reason']);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Event cancelled.', 'event' => $event]);
        }

        return redirect()->route('host.dashboard')->with('status', "'{$event->title}' is cancelled. Ticket holders keep their orders until you refund them.");
    }

    /**
     * Duplicate a managed event into a new draft Ã¢â‚¬â€ same content, ticket inventory,
     * menu, schedule and gallery. Orders and sales are never copied.
     */
    public function duplicate(Request $request, string $id): mixed
    {
        $copy = $this->events->duplicateEvent($request->user(), $id);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Event duplicated as a draft.',
                'event' => $copy,
                'redirect' => route('events.edit', $copy->id),
            ]);
        }

        return redirect()->route('events.edit', $copy->id)
            ->with('status', "'{$copy->title}' created as a draft. Review the details, then publish when ready.");
    }

    /**
     * Public-facing event page view (No authentication required).
     */
    public function publicShow(string $slugOrId): JsonResponse
    {
        $event = Event::withoutGlobalScopes()
            ->where('status', 'published')
            ->where(function ($q) use ($slugOrId) {
                $q->where('slug', $slugOrId)->orWhere('id', $slugOrId);
            })
            ->with(['menuItems' => function ($q) {
                $q->where('is_active', true)->orderBy('sort_order');
            }])
            ->first();

        if (! $event) {
            return response()->json([
                'success' => false,
                'message' => 'Event not found or not currently published.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'event' => $event,
                'is_ordering_allowed' => $event->isOrderingAllowed(),
                'shareable_url' => $event->shareable_url,
                'social_meta' => $event->social_metadata,
            ],
        ]);
    }
}
