<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AutosaveEventDraftRequest;
use App\Http\Requests\StoreEventRequest;
use App\Models\Event;
use App\Models\TargetMarket;
use App\Models\UsState;
use App\Services\Compliance\EventComplianceService;
use App\Services\EventManagementService;
use App\Services\EventQr\EventQrService;
use App\Services\Events\EventPageData;
use App\Services\Events\FlyerUpload;
use App\Services\Events\HostPaymentPolicySync;
use App\Services\Events\ManageableEvents;
use App\Services\Events\TicketTierForm;
use App\Services\LocationAddressNormalizer;
use App\Services\TenantContext;
use App\Traits\FindsManagedEvents;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Hosts create and edit their events: the create form and its autosaved draft, the edit form, saving either,
 * and a preview of the public page. Only events the user manages are reachable (FindsManagedEvents).
 */
class EventEditorController extends Controller
{
    use FindsManagedEvents;

    public function __construct(
        private readonly EventManagementService $events,
        private readonly ManageableEvents $manageable,
        private readonly HostPaymentPolicySync $paymentOptions,
        private readonly TicketTierForm $tierForm,
        private readonly EventPageData $pageData,
    ) {}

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
    public function autosave(AutosaveEventDraftRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();

        $organizerId = $this->organizerForNewEvent($request);
        if ($organizerId === null) {
            return response()->json(['message' => 'Choose an organizer context before saving this draft.'], 422);
        }
        $title = trim((string) ($data['title'] ?? ''));
        // Validated as an array of rows (AutosaveEventDraftRequest); a draft may have none yet.
        $tierRows = is_array($data['ticket_tiers'] ?? null) ? $data['ticket_tiers'] : [];
        $eventData = array_merge($data, [
            'title' => mb_strlen($title) >= 3 ? $title : 'Untitled event draft',
            'date_str' => $data['date_str'] ?? '', 'time_str' => $data['time_str'] ?? '',
            'venue_name' => $data['venue_name'] ?? '', 'organizer_name' => $data['organizer_name'] ?? $user->name,
            'organizer_phone' => $data['organizer_phone'] ?? $user->phone ?? '0000000',
            'advance_order_deadline' => $data['advance_order_deadline'] ?? now()->addDays(14)->toIso8601String(),
            'country_code' => 'US', 'currency' => 'USD', 'organizer_id' => $organizerId, 'status' => 'draft',
            'ticket_tiers' => collect($tierRows)->filter(fn ($row) => filled($row['name'] ?? null) && is_numeric($row['price'] ?? null) && is_numeric($row['available_stock'] ?? null))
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
        $flyerProblem = app(FlyerUpload::class)->store($request, $event);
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

        $flyerProblem = app(FlyerUpload::class)->store($request, $event);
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
     * Preview the event as it will appear to the public.
     * Only accessible to event managers. Reuses the actual show view with preview mode flag.
     */
    public function preview(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);

        return view('events.preview', ['event' => $event] + $this->pageData->purchaseOptions($event, qrOnlyWhenPublished: false));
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
}
