<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\TenantRole;
use App\Exceptions\SecurityException;
use App\Models\Country;
use App\Models\Dish;
use App\Models\Event;
use App\Models\EventDish;
use App\Models\HostEventSetting;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\OrganizerFollow;
use App\Models\OrganizerUser;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Notifications\OrganizerEventPublishedNotification;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\Compliance\EventComplianceService;
use App\Services\Compliance\EventPublicationGates;
use App\Services\EventQr\EventQrService;
use App\Services\Events\EventDetails;
use App\Services\Events\EventSchedule;
use App\Services\Events\MapLocationService;
use App\Services\Menu\MealPackage;
use App\Services\Notifications\NotificationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Event Host editing of their own events and menus.
 *
 * Only organizer members whose role can manage event configuration (event owners, platform admins) and
 * System Administrators may edit; payment verifiers, collectors and assigned event staff may not.
 * Every lookup is scoped to the user's organizers, so another organizer's event behaves as not found.
 */
class EventManagementService
{
    public const STATUSES = ['draft', 'published', 'unpublished', 'cancelled'];

    public const PAYMENT_POLICY_FIELDS = [
        'payment_policy_submitted',
        'enable_cash',
        'enable_zelle',
        'enable_cashapp',
        'enable_bank',
        'zelle_handle',
        'zelle_instructions',
        'cashapp_handle',
        'cash_app_instructions',
        'bank_transfer_instructions',
        'require_transfer_reference',
        'require_sender_name',
    ];

    public function __construct(
        protected MediaStorageService $media
    ) {}

    /**
     * Organizer ids whose events this user may edit, or null for every organizer (System Administrators).
     */
    public function manageableOrganizerIds(User $user): ?Collection
    {
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return null;
        }

        return OrganizerUser::where('user_id', $user->id)
            ->where('is_active', true)
            ->get()
            ->filter(function (OrganizerUser $membership) {
                $role = $membership->role instanceof TenantRole ? $membership->role : TenantRole::tryFrom((string) $membership->role);

                return $role?->canManageEventConfiguration() ?? false;
            })
            ->pluck('organizer_id')
            ->values();
    }

    /**
     * @return Builder<Event>
     */
    public function eventsQuery(User $user): Builder
    {
        $query = Event::withoutGlobalScopes()
            ->with(['menuItems' => fn ($q) => $q->withoutGlobalScopes()->whereNull('deleted_at')->orderBy('sort_order')])
            ->orderBy('advance_order_deadline');

        $organizers = $this->manageableOrganizerIds($user);

        return $organizers === null ? $query : $query->whereIn('organizer_id', $organizers);
    }

    public function findEvent(User $user, string $eventId): Event
    {
        $event = $this->eventsQuery($user)->whereKey($eventId)->first();
        if (! $event) {
            throw (new ModelNotFoundException('Event not found.'))->setModel(Event::class);
        }

        return $event;
    }

    /**
     * Create a new event (defaults to draft status unless explicitly published after passing readiness checks).
     *
     * @param  array<string, mixed>  $data  Validated event fields (snake_case)
     */
    public function createEvent(User $user, array $data): Event
    {
        $organizers = $this->manageableOrganizerIds($user);
        if ($organizers !== null && $organizers->isEmpty()) {
            throw new SecurityException('You are not authorized to create events.');
        }

        $requestedOrgId = $data['organizer_id'] ?? null;
        if ($organizers !== null) {
            if ($requestedOrgId !== null && ! $organizers->contains($requestedOrgId)) {
                throw new SecurityException('You may only create events for organizers you manage.');
            }
            $organizerId = $requestedOrgId ?: (string) $organizers->first();
        } else {
            $organizerId = $requestedOrgId ?: 'org-kingston-youth';
        }

        // Every new event starts as a draft, which may leave the address unfinished; publishing checks it.
        $data = app(LocationAddressNormalizer::class)->normalize($data + ['event_status' => 'draft']);
        $data = EventDetails::prepare($data);
        $data['organizer_id'] = $organizerId;
        $this->assertCulturalSelectionValid(null, $data);
        // The Event Compliance declarations: checked here when given, recorded once the event exists. A draft
        // saved before the host reaches them cannot be published until they are confirmed (publicationReadiness).
        $acknowledges = app(EventComplianceService::class)->submitted($data);
        if ($acknowledges) {
            app(EventComplianceService::class)->assertComplete($data);
        }

        // Saved host defaults (Settings → Event defaults) pre-fill anything the wizard/form left blank.
        $defaults = HostEventSetting::where('organizer_id', $organizerId)->first();

        $timezone = $data['timezone'] ?? $defaults->default_timezone ?? config('events.market.default_timezone', 'America/New_York');
        $this->assertValidTimezone($timezone);

        if (isset($data['ticket_tiers']) && is_array($data['ticket_tiers'])) {
            $data['ticket_tiers'] = $this->setTicketCurrency($data['ticket_tiers'], (string) ($data['currency'] ?? config('events.market.default_currency', 'USD')));
            $this->assertTicketTiersValid($data['ticket_tiers'], (string) ($data['currency'] ?? config('events.market.default_currency', 'USD')));
        }
        $menuItems = is_array($data['menu_items'] ?? null) ? $data['menu_items'] : [];
        unset($data['menu_items']);
        $paymentInputs = Arr::only($data, self::PAYMENT_POLICY_FIELDS);
        $data = Arr::except($data, self::PAYMENT_POLICY_FIELDS);
        $this->syncPaymentPolicy($user, $organizerId, $paymentInputs);

        $deadlineRaw = $data['advance_order_deadline']
            ?? (isset($defaults->default_order_deadline_hours)
                ? now($timezone)->addHours((int) $defaults->default_order_deadline_hours)->toIso8601String()
                : now($timezone)->addDays(14)->toIso8601String());
        $deadlineUtc = Carbon::parse($deadlineRaw, $timezone)->utc();
        $organizerPolicy = HostPaymentPolicy::where('organizer_id', $organizerId)->first();

        $title = trim((string) ($data['title'] ?? 'Untitled Community Event'));
        $slug = ! empty($data['slug'])
            ? $data['slug']
            : Str::slug($title).'-'.strtolower(Str::random(6));

        $event = Event::withoutGlobalScopes()->create([
            'id' => 'evt-'.strtolower(Str::random(10)),
            'organizer_id' => $organizerId,
            'slug' => $slug,
            'title' => $title,
            'tagline' => $data['tagline'] ?? '',
            'category' => $data['category'] ?? 'Community',
            'photo_subject' => PhotoLibrary::isSubject($data['photo_subject'] ?? null) ? $data['photo_subject'] : null,
            'summary' => $data['summary'] ?? null,
            'event_types' => $data['event_types'] ?? [],
            'event_format' => $data['event_format'] ?? 'in_person',
            'expected_attendance' => $data['expected_attendance'] ?? null,
            'age_restriction' => $data['age_restriction'] ?? null,
            'dress_code' => $data['dress_code'] ?? null,
            'accessibility_information' => $data['accessibility_information'] ?? null,
            'languages' => $data['languages'] ?? [],
            'visibility' => $data['visibility'] ?? 'public',
            'virtual_url' => $data['virtual_url'] ?? null,
            'virtual_access_instructions' => $data['virtual_access_instructions'] ?? null,
            'is_featured' => $user->hasRole(AccountType::SYSTEM_ADMIN) && (bool) ($data['is_featured'] ?? false),
            'date_str' => $data['date_str'] ?? '',
            'event_date_iso' => $data['event_date_iso'] ?? null,
            'time_str' => $data['time_str'] ?? '',
            'start_time' => $data['start_time'] ?? null,
            'end_time' => $data['end_time'] ?? null,
            'timezone' => $timezone,
            'venue_name' => $data['venue_name'] ?? $defaults->default_location ?? '',
            'venue_building_name' => $data['venue_building_name'] ?? null,
            'street_address' => $data['street_address'] ?? null,
            'city' => $data['city'] ?? null,
            'state_code' => $data['state_code'] ?? null,
            'target_market_id' => $data['target_market_id'] ?? null,
            'zip_code' => $data['zip_code'] ?? null,
            'country_code' => $data['country_code'] ?? 'US',
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'venue_address' => $data['venue_address'] ?? '',
            'coordinates' => $data['coordinates'] ?? '',
            'description' => $data['description'] ?? '',
            'traditions' => $data['traditions'] ?? null,
            'currency' => $data['currency'] ?? $defaults->default_currency ?? config('events.market.default_currency', 'USD'),
            'organizer_name' => $data['organizer_name'] ?? $user->name,
            'organizer_phone' => $data['organizer_phone'] ?? ($user->phone ?? '+1 (305) 555-0100'),
            'organizer_whatsapp' => $data['organizer_whatsapp'] ?? '',
            'organizer_email' => $data['organizer_email'] ?? $user->email,
            'advance_order_deadline' => $deadlineUtc,
            'is_ordering_open' => false,
            'status' => 'draft',
            'pickup_instructions' => $data['pickup_instructions'] ?? $defaults->default_pickup_instructions ?? '',
            'packaging_fee_usd' => $data['packaging_fee_usd'] ?? 0,
            'packaging_fee_jmd' => $data['packaging_fee_jmd'] ?? 0,
            'supports_food_ordering' => $data['supports_food_ordering'] ?? true,
            'refund_policy_deadline_hours' => $data['refund_policy_deadline_hours'] ?? $organizerPolicy->refund_policy_deadline_hours ?? 48,
            'refund_policy_notes' => $data['refund_policy_notes'] ?? $organizerPolicy?->refund_policy_notes,
            'refund_policy_mode' => $data['refund_policy_mode'] ?? $organizerPolicy->refund_policy_mode ?? 'manual_full_and_partial',
            'host_cancellation_policy' => $data['host_cancellation_policy'] ?? $organizerPolicy->host_cancellation_policy ?? 'contact_organizer',
            'postponement_policy' => $data['postponement_policy'] ?? $organizerPolicy->postponement_policy ?? 'tickets_valid_for_new_date',
            'weather_cancellation_policy' => $data['weather_cancellation_policy'] ?? $organizerPolicy->weather_cancellation_policy ?? 'contact_organizer',
            'food_order_cancellation_deadline_hours' => $data['food_order_cancellation_deadline_hours'] ?? $organizerPolicy->food_order_cancellation_deadline_hours ?? 24,
            'food_order_modification_deadline_hours' => $data['food_order_modification_deadline_hours'] ?? $organizerPolicy->food_order_modification_deadline_hours ?? 24,
            'non_refundable_ticket_categories' => $data['non_refundable_ticket_categories'] ?? $organizerPolicy->non_refundable_ticket_categories ?? [],
            'ticket_tiers' => $data['ticket_tiers'] ?? [],
            'flyer_alt_text' => $data['flyer_alt_text'] ?? ($title.' event flyer'),
            'flyer_position_x' => $data['flyer_position_x'] ?? 50,
            'flyer_position_y' => $data['flyer_position_y'] ?? 50,
            'is_flyer_public' => false,
            // The create form's key: a retried submission finds this event instead of creating another.
            'creation_key' => isset($data['creation_key']) && Str::isUuid((string) $data['creation_key']) ? (string) $data['creation_key'] : null,
            'serves_alcohol' => (bool) ($data['serves_alcohol'] ?? false),
            'alcohol_age_verification_required' => (bool) ($data['alcohol_age_verification_required'] ?? false),
            'food_permit_status' => $data['food_permit_status'] ?? null,
            'food_permit_number' => $data['food_permit_number'] ?? null,
            'alcohol_permit_status' => $data['alcohol_permit_status'] ?? ((! empty($data['serves_alcohol'])) ? null : 'no_alcohol'),
            'alcohol_permit_number' => $data['alcohol_permit_number'] ?? null,
            // How food and alcohol are provided, and where (the requirements checklist).
            ...Arr::only($data, ['food_service_mode', 'alcohol_service_mode', 'uses_licensed_caterer', 'uses_licensed_alcohol_vendor',
                'food_prep_state_code', 'food_prep_county', 'food_prep_city', 'alcohol_service_state_code', 'alcohol_service_county', 'alcohol_service_city']),
            'food_prepared_elsewhere' => (bool) ($data['food_prepared_elsewhere'] ?? false),
            'alcohol_served_elsewhere' => (bool) ($data['alcohol_served_elsewhere'] ?? false),
            'allergen_disclosure_confirmed' => (bool) ($data['allergen_disclosure_confirmed'] ?? false),
            'temperature_and_sanitation_confirmed' => (bool) ($data['temperature_and_sanitation_confirmed'] ?? false),
            'compliance_verified_at' => (! empty($data['allergen_disclosure_confirmed']) && ! empty($data['temperature_and_sanitation_confirmed'])) ? now() : null,
            'compliance_jurisdiction_county' => $data['compliance_jurisdiction_county'] ?? null,
            'compliance_jurisdiction_municipality' => $data['compliance_jurisdiction_municipality'] ?? ($data['city'] ?? null),
            // Timetable, venue details, verified map pin and food plan (prepared by EventDetails).
            ...Arr::only($data, ['end_date_iso', 'starts_at', 'ends_at', 'doors_open_time', 'setup_time',
                'food_service_start_time', 'food_service_end_time', 'ticket_sales_start_at', 'ticket_sales_end_at', 'early_bird_starts_at', 'early_bird_ends_at',
                'venue_type', 'venue_instructions', 'parking_information', 'location_source', 'location_place_id', 'location_verified_at',
                'food_ordering_mode', 'food_fulfillment', 'food_delivery_instructions', 'food_service_fee_minor', 'food_pickup_windows', 'food_max_orders',
                'fundraising_goal_minor', 'fundraising_label']),
        ]);
        $this->syncCulturalCatalog($event, $data);
        if ($acknowledges) {
            app(EventComplianceService::class)->record($user, $event, $data, 'event_creation');
        }

        // Event creation via the dashboard also supports starter menu items in the same request.
        if ($menuItems !== []) {
            foreach ($menuItems as $index => $item) {
                if (! is_array($item) || ! filled($item['name'] ?? null)) {
                    continue;
                }
                $this->createMenuItem($user, $event->id, array_merge($item, [
                    'sort_order' => $item['sort_order'] ?? (int) $index,
                    'pricing_type' => $item['pricing_type'] ?? 'fixed',
                ]));
            }
        }

        $this->audit($user, 'event_created', 'events', $event->id, "Draft event '{$event->title}' created via Event Wizard.");

        // The event's promotional QR identity and artwork; artwork failure never fails event creation.
        app(EventQrService::class)->ensureFor($event);

        return $this->findEvent($user, $event->id);
    }

    /**
     * Duplicate a managed event into a new draft: same content, ticket inventory,
     * menu, schedule, performers, stages and gallery. Orders, sales, check-ins and
     * payout history are never copied — the draft starts clean and unpublished.
     */
    public function duplicateEvent(User $user, string $eventId): Event
    {
        $source = $this->findEvent($user, $eventId);

        $data = [
            'organizer_id' => $source->organizer_id,
            'title' => mb_substr($source->title.' (Copy)', 0, 255),
            'tagline' => $source->tagline,
            'category' => $source->category,
            'photo_subject' => $source->photo_subject,
            'summary' => $source->summary,
            'event_types' => $source->event_types,
            'event_format' => $source->event_format,
            'expected_attendance' => $source->expected_attendance,
            'age_restriction' => $source->age_restriction,
            'dress_code' => $source->dress_code,
            'accessibility_information' => $source->accessibility_information,
            'languages' => $source->languages,
            'visibility' => $source->visibility,
            'virtual_url' => $source->virtual_url,
            'virtual_access_instructions' => $source->virtual_access_instructions,
            'date_str' => $source->date_str,
            'event_date_iso' => $source->event_date_iso,
            'time_str' => $source->time_str,
            'start_time' => $source->start_time,
            'end_time' => $source->end_time,
            'timezone' => $source->timezone,
            'venue_name' => $source->venue_name,
            'venue_building_name' => $source->venue_building_name,
            'street_address' => $source->street_address,
            'city' => $source->city,
            'state_code' => $source->state_code,
            'target_market_id' => $source->target_market_id,
            'zip_code' => $source->zip_code,
            'country_code' => $source->country_code,
            'latitude' => $source->latitude,
            'longitude' => $source->longitude,
            'venue_address' => $source->venue_address,
            'coordinates' => $source->coordinates,
            'description' => $source->description,
            'currency' => $source->currency,
            'payment_methods' => $source->payment_methods,
            'organizer_name' => $source->organizer_name,
            'organizer_phone' => $source->organizer_phone,
            'organizer_whatsapp' => $source->organizer_whatsapp,
            'organizer_email' => $source->organizer_email,
            'advance_order_deadline' => $source->advance_order_deadline->toIso8601String(),
            'pickup_instructions' => $source->pickup_instructions,
            'packaging_fee_usd' => $source->packaging_fee_usd,
            'packaging_fee_jmd' => $source->packaging_fee_jmd,
            'supports_food_ordering' => $source->supports_food_ordering,
            'ticket_tiers' => $source->ticket_tiers ?? [],
            'traditions' => $source->traditions,
            'refund_policy_deadline_hours' => $source->refund_policy_deadline_hours,
            'refund_policy_notes' => $source->refund_policy_notes,
            'refund_policy_mode' => $source->refund_policy_mode,
            'host_cancellation_policy' => $source->host_cancellation_policy,
            'postponement_policy' => $source->postponement_policy,
            'weather_cancellation_policy' => $source->weather_cancellation_policy,
            'food_order_cancellation_deadline_hours' => $source->food_order_cancellation_deadline_hours,
            'food_order_modification_deadline_hours' => $source->food_order_modification_deadline_hours,
            'non_refundable_ticket_categories' => $source->non_refundable_ticket_categories,
            'serves_alcohol' => $source->serves_alcohol,
            'alcohol_age_verification_required' => $source->alcohol_age_verification_required,
            'food_permit_status' => $source->food_permit_status,
            'food_permit_number' => $source->food_permit_number,
            'alcohol_permit_status' => $source->alcohol_permit_status,
            'alcohol_permit_number' => $source->alcohol_permit_number,
            'food_prepared_elsewhere' => $source->food_prepared_elsewhere,
            'alcohol_served_elsewhere' => $source->alcohol_served_elsewhere,
            'allergen_disclosure_confirmed' => $source->allergen_disclosure_confirmed,
            'temperature_and_sanitation_confirmed' => $source->temperature_and_sanitation_confirmed,
            'compliance_jurisdiction_county' => $source->compliance_jurisdiction_county,
            'compliance_jurisdiction_municipality' => $source->compliance_jurisdiction_municipality,
        ];

        // Timetable, venue details, verified map pin and food-plan fields — the same keys
        // createEvent reads through EventDetails::prepare. Read via the model so JSON casts apply.
        foreach ([
            'end_date_iso', 'starts_at', 'ends_at', 'doors_open_time', 'setup_time',
            'food_service_start_time', 'food_service_end_time', 'ticket_sales_start_at', 'ticket_sales_end_at',
            'early_bird_starts_at', 'early_bird_ends_at', 'venue_type', 'venue_instructions',
            'parking_information', 'location_source', 'location_place_id', 'location_verified_at',
            'food_ordering_mode', 'food_fulfillment', 'food_delivery_instructions', 'food_service_fee_minor',
            'food_pickup_windows', 'food_max_orders', 'food_service_mode', 'alcohol_service_mode',
            'fundraising_goal_minor', 'fundraising_label',
            'uses_licensed_caterer', 'uses_licensed_alcohol_vendor', 'food_prep_state_code',
            'food_prep_county', 'food_prep_city', 'alcohol_service_state_code', 'alcohol_service_county',
            'alcohol_service_city',
        ] as $key) {
            $data[$key] = $source->{$key};
        }

        $copy = $this->createEvent($user, $data);

        // Flyer artwork points at the same stored files; keep the source's moderation state.
        if ($source->flyer_path) {
            $copy->forceFill([
                'flyer_path' => $source->flyer_path,
                'flyer_thumbnail_path' => $source->flyer_thumbnail_path,
                'flyer_variants' => $source->flyer_variants,
                'flyer_mime_type' => $source->flyer_mime_type,
                'flyer_size_bytes' => $source->flyer_size_bytes,
                'flyer_width' => $source->flyer_width,
                'flyer_height' => $source->flyer_height,
                'flyer_moderation_status' => $source->flyer_moderation_status,
            ])->save();
        }

        // Child collections that define the event's offering — never orders or tickets.
        foreach (['menuItems', 'activities', 'stages', 'performers', 'mediaItems'] as $relation) {
            foreach ($source->{$relation} as $child) {
                $copy->{$relation}()->save($child->replicate());
            }
        }

        $this->audit($user, 'event_duplicated', 'events', $copy->id,
            "Event '{$source->title}' duplicated as draft '{$copy->title}'.");

        return $this->findEvent($user, $copy->id);
    }

    /**
     * @param  array<string, mixed>  $data  Validated event fields (snake_case)
     */
    public function updateEvent(User $user, string $eventId, array $data): Event
    {
        $event = $this->findEvent($user, $eventId);
        $this->assertCulturalSelectionValid($event, $data);
        $menuItems = is_array($data['menu_items'] ?? null) ? $data['menu_items'] : [];
        $this->assertMenuItemsConsistent($menuItems);
        unset($data['menu_items']);
        $paymentInputs = Arr::only($data, self::PAYMENT_POLICY_FIELDS);
        $data = Arr::except($data, self::PAYMENT_POLICY_FIELDS);
        $this->syncPaymentPolicy($user, (string) $event->organizer_id, $paymentInputs);
        $data = app(LocationAddressNormalizer::class)->normalize(array_merge([
            'street_address' => $event->street_address,
            'venue_building_name' => $event->venue_building_name,
            'city' => $event->city,
            'state_code' => $event->state_code,
            'zip_code' => $event->zip_code,
            'country_code' => $event->country_code ?? 'US',
            'latitude' => $event->latitude,
            'longitude' => $event->longitude,
            'venue_address' => $event->venue_address,
            'timezone' => $event->timezone,
            'event_format' => $event->event_format,
            'virtual_url' => $event->virtual_url,
            'event_status' => $event->status,
        ], $data));
        unset($data['event_status']);

        if (array_key_exists('timezone', $data) && $data['timezone'] !== null) {
            $this->assertValidTimezone((string) $data['timezone']);
        }

        if (array_key_exists('ticket_tiers', $data) && is_array($data['ticket_tiers'])) {
            $data['ticket_tiers'] = $this->setTicketCurrency($data['ticket_tiers'], (string) ($data['currency'] ?? $event->currency ?? config('events.market.default_currency', 'USD')));
            $this->assertTicketTiersValid($data['ticket_tiers'], (string) ($data['currency'] ?? $event->currency ?? config('events.market.default_currency', 'USD')));
        }

        if ($menuItems !== []) {
            foreach ($menuItems as $index => $item) {
                if (! is_array($item) || ! filled($item['name'] ?? null)) {
                    continue;
                }
                $this->createMenuItem($user, $eventId, array_merge($item, ['sort_order' => $item['sort_order'] ?? (int) $index, 'pricing_type' => $item['pricing_type'] ?? 'fixed']));
            }
        }

        $effectiveTimezone = $data['timezone'] ?? $event->timezone ?: config('events.market.default_timezone', 'America/New_York');

        if (array_key_exists('advance_order_deadline', $data)) {
            // Deadlines are entered in the event's own timezone
            $data['advance_order_deadline'] = Carbon::parse($data['advance_order_deadline'], $effectiveTimezone)->utc();
        }
        if (($data['is_ordering_open'] ?? false) === true && $event->status !== 'published') {
            throw new \InvalidArgumentException('Publish the event before opening it for orders.');
        }

        // The timetable, map pin and food plan, checked together with what the event already has.
        $data = EventDetails::prepare($data, $event);

        $before = $event->only(NotificationService::EVENT_NOTICE_FIELDS);
        // A material change to the jurisdiction, food or alcohol arrangements needs the declarations again.
        $compliance = app(EventComplianceService::class);
        $reacknowledges = $compliance->checkUpdate($event, $data);
        $ackContext = $compliance->materialChanges($event, $data) !== [] ? 'event_material_change_reacknowledgement' : 'event_editing';
        $event->fill($data);
        if ($event->allergen_disclosure_confirmed && $event->temperature_and_sanitation_confirmed && ! $event->compliance_verified_at) {
            $event->compliance_verified_at = now();
        }
        $event->save();
        $this->syncCulturalCatalog($event, $data);
        if ($reacknowledges) {
            $compliance->record($user, $event, $data, $ackContext);
        }
        NotificationService::afterEventSaved($event, $before);
        $this->audit($user, 'event_updated', 'events', $event->id, "Event '{$event->title}' updated: ".implode(', ', array_keys($data)).'.');

        return $this->findEvent($user, $eventId);
    }

    private function syncCulturalCatalog(Event $event, array $data): void
    {
        if (array_key_exists('cultural_category_ids', $data)) {
            $event->culturalCategories()->sync($data['cultural_category_ids'] ?? []);
        }
        if (array_key_exists('country_ids', $data)) {
            $event->countries()->sync($data['country_ids'] ?? []);
        }
        if (array_key_exists('dish_ids', $data)) {
            $selectedDishIds = $data['dish_ids'] ?? [];
            EventDish::where('event_id', $event->id)
                ->whereNotNull('dish_id')
                ->whereNotIn('dish_id', $selectedDishIds ?: [''])
                ->delete();
            foreach ($selectedDishIds as $dishId) {
                EventDish::updateOrCreate(
                    ['event_id' => $event->id, 'dish_id' => $dishId],
                    ['custom_name' => null, 'alternative_spellings' => [], 'is_fusion' => false, 'dietary_type' => 'any']
                );
            }
        }
        if (array_key_exists('custom_dishes', $data)) {
            $event->customDishes()->delete();
            foreach ($data['custom_dishes'] ?? [] as $dish) {
                $event->customDishes()->create([
                    'country_id' => $dish['country_id'],
                    'dish_id' => null,
                    'custom_name' => $dish['name'],
                    'alternative_spellings' => $dish['alternative_spellings'] ?? [],
                    'is_fusion' => $dish['is_fusion'] ?? false,
                    'dietary_type' => $dish['dietary_type'] ?? 'any',
                ]);
            }
        }
    }

    private function assertCulturalSelectionValid(?Event $event, array $data): void
    {
        $countryIds = array_values($data['country_ids'] ?? $event?->countries()->pluck('countries.id')->all() ?? []);
        $categoryIds = array_values($data['cultural_category_ids'] ?? $event?->culturalCategories()->pluck('cultural_categories.id')->all() ?? []);
        if ($countryIds !== [] && $categoryIds !== []) {
            $matchingCountries = Country::query()
                ->whereIn('countries.id', $countryIds)
                ->join('cultural_region_countries', 'cultural_region_countries.country_id', '=', 'countries.id')
                ->join('cultural_regions', 'cultural_regions.id', '=', 'cultural_region_countries.cultural_region_id')
                ->whereIn('cultural_regions.cultural_category_id', $categoryIds)
                ->distinct()
                ->pluck('countries.id');
            if ($matchingCountries->count() !== count(array_unique($countryIds))) {
                throw new \InvalidArgumentException('Each selected country must belong to one of the selected cultural identities.');
            }
        }
        foreach ($data['custom_dishes'] ?? [] as $dish) {
            if (! in_array($dish['country_id'], $countryIds, true)) {
                throw new \InvalidArgumentException('Custom dishes must belong to a country selected for this event.');
            }
        }
        if (array_key_exists('dish_ids', $data)) {
            $dishCountries = Dish::query()
                ->whereIn('dishes.id', $data['dish_ids'] ?? [])
                ->join('cuisines', 'cuisines.id', '=', 'dishes.cuisine_id')
                ->pluck('cuisines.country_id');
            if ($dishCountries->diff($countryIds)->isNotEmpty()) {
                throw new \InvalidArgumentException('Selected dishes must belong to a country selected for this event.');
            }
        }
    }

    public function setStatus(User $user, string $eventId, string $status): Event
    {
        $event = $this->findEvent($user, $eventId);

        if (! in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unsupported event status '{$status}'.");
        }
        if ($event->status === 'cancelled' && $status !== 'cancelled') {
            throw new \InvalidArgumentException('A cancelled event cannot be reopened; create a new event instead.');
        }

        if ($status === 'published') {
            // The full readiness check: nothing goes on sale while something critical is missing.
            $blocking = array_values(array_filter($this->publicationReadiness($event, $user), fn ($check) => $check['critical']));
            if ($blocking !== []) {
                throw new \InvalidArgumentException('Cannot publish yet: '.implode(' ', array_column($blocking, 'message')));
            }
            if (is_array($event->ticket_tiers) && ! empty($event->ticket_tiers)) {
                $this->assertTicketTiersValid($event->ticket_tiers, (string) ($event->currency ?: config('events.market.default_currency', 'USD')));
            }
        }

        $previous = $event->status;
        $event->status = $status;
        $event->is_flyer_public = $status === 'published';
        $event->is_ordering_open = $status === 'published';
        $event->save();

        $this->audit($user, 'event_status_changed', 'events', $event->id, "Event '{$event->title}' status {$previous} -> {$status}.");

        // Tell followers a new event is on sale. Queued + preference-gated; never blocks publishing.
        if ($status === 'published' && $previous !== 'published') {
            $this->notifyFollowersOfPublish($event);
        }

        return $this->findEvent($user, $eventId);
    }

    /** Email organizer followers that a new event is live. Chunked; each user's marketing preference applies. */
    private function notifyFollowersOfPublish(Event $event): void
    {
        try {
            OrganizerFollow::where('organizer_id', $event->organizer_id)
                ->with('user:id,email,name')
                ->chunkById(100, function ($follows) use ($event) {
                    foreach ($follows as $follow) {
                        if ($follow->user) {
                            $follow->user->notify(new OrganizerEventPublishedNotification($event));
                        }
                    }
                });
        } catch (\Throwable) {
            // Notification delivery must never fail a status change.
        }
    }

    /** The event form's sections, for linking a readiness problem to where it is fixed. */
    public const READINESS_SECTIONS = [
        'overview' => 'Basics', 'location' => 'When and where', 'contact' => 'Contact', 'menu' => 'Food ordering',
        'tickets' => 'Tickets', 'payments' => 'Payments', 'policy' => 'Cancellations and refunds', 'compliance' => 'Food, alcohol and legal compliance', 'event-compliance' => 'Event Compliance',
        'identity' => 'Host verification and acknowledgements', 'requirements' => 'Permits and local requirements',
        'branding' => 'Flyer and images', 'publishing' => 'Publishing',
    ];

    /**
     * Persist Zelle, Cash App, bank/cash switches, and verification rules submitted during event setup or editing
     * onto the organizer's HostPaymentPolicy so checkout immediately reflects the host's payment configuration.
     *
     * @param  array<string, mixed>  $data
     */
    public function syncPaymentPolicy(User $user, string $organizerId, array $data): ?HostPaymentPolicy
    {
        $relevant = Arr::except($data, ['payment_policy_submitted']);
        if (empty($data['payment_policy_submitted']) && $relevant === []) {
            return null;
        }

        $policy = HostPaymentPolicy::firstOrNew(['organizer_id' => $organizerId]);
        $wasNew = ! $policy->exists;
        $hasDestination = fn (string ...$fields): bool => collect($fields)->contains(fn (string $field) => filled($policy->getAttribute($field)));
        $hadZelleDest = $hasDestination('zelle_handle', 'zelle_instructions');
        $hadCashAppDest = $hasDestination('cashapp_handle', 'cash_app_instructions');
        $hadBankDest = $hasDestination('bank_transfer_instructions');

        if ($wasNew) {
            $policy->enable_cash = true;
            $policy->require_transfer_reference = true;
            $policy->require_sender_name = true;
        }

        foreach (['zelle_handle', 'zelle_instructions', 'cashapp_handle', 'cash_app_instructions', 'bank_transfer_instructions'] as $field) {
            if (array_key_exists($field, $data)) {
                $trimmed = trim((string) ($data[$field] ?? ''));
                $policy->{$field} = $trimmed !== '' ? $trimmed : null;
            }
        }

        foreach (['enable_cash', 'enable_zelle', 'enable_cashapp', 'enable_bank', 'require_transfer_reference', 'require_sender_name'] as $flag) {
            if (array_key_exists($flag, $data) && $data[$flag] !== null) {
                $policy->{$flag} = (bool) $data[$flag];
            }
        }

        // Auto-enable when a host enters a brand-new handle or transfer instructions during setup.
        if (! $hadZelleDest && $hasDestination('zelle_handle', 'zelle_instructions')) {
            $policy->enable_zelle = true;
        }
        if (! $hadCashAppDest && $hasDestination('cashapp_handle', 'cash_app_instructions')) {
            $policy->enable_cashapp = true;
        }
        if (! $hadBankDest && $hasDestination('bank_transfer_instructions') && ! array_key_exists('enable_bank', $data)) {
            $policy->enable_bank = true;
        }

        // Never leave a manual method switched on without any destination.
        if (! filled($policy->zelle_handle) && ! filled($policy->zelle_instructions)) {
            $policy->enable_zelle = false;
        }
        if (! filled($policy->cashapp_handle) && ! filled($policy->cash_app_instructions)) {
            $policy->enable_cashapp = false;
        }
        if (! filled($policy->bank_transfer_instructions)) {
            $policy->enable_bank = false;
        }

        $policy->save();

        AuditLogService::log(
            action: 'host_payment_policy_updated',
            targetEntity: 'host_payment_policies',
            targetId: (string) $policy->id,
            details: 'Host configured event payment options (Zelle, Cash App, pickup, and verification rules).',
            actor: $user,
            organizerId: $organizerId,
        );

        return $policy;
    }

    /**
     * Everything checked before an event may be published, as a list of problems. A critical problem blocks
     * publication; the rest are recommendations shown on the review screen. An empty list means ready.
     *
     * @return list<array{section: string, message: string, critical: bool}>
     */
    public function publicationReadiness(Event $event, ?User $user = null): array
    {
        $issues = [];
        $add = function (string $section, string $message, bool $critical = true) use (&$issues) {
            $issues[] = ['section' => $section, 'message' => $message, 'critical' => $critical];
        };
        $blank = fn ($value) => trim((string) $value) === '';

        // Basics
        if (mb_strlen(trim((string) $event->title)) < 3 || $event->title === 'Untitled event draft') {
            $add('overview', 'Give the event a name.');
        }
        if (mb_strlen(trim(strip_tags((string) $event->description))) < 20) {
            $add('overview', 'Write a description of at least a sentence or two, so guests know what to expect.');
        }

        // Date and time
        if ($blank($event->event_date_iso)) {
            $add('location', 'Set the event date.');
        } elseif (substr((string) $event->event_date_iso, 0, 10) < now($event->timezone ?: 'UTC')->toDateString() && $blank($event->end_date_iso)) {
            $add('location', 'The event date has passed. Choose a future date.');
        }
        if (! preg_match(EventSchedule::TIME, (string) $event->start_time) && $blank($event->time_str)) {
            $add('location', 'Set the start time.');
        }
        if ($blank($event->end_time)) {
            $add('location', 'Add an end time so guests can plan their evening.', false);
        }

        // Location (or the online link for virtual / hybrid events)
        if ($event->event_format === 'virtual') {
            if ($blank($event->virtual_url)) {
                $add('location', 'Add the link guests use to join the online event.');
            }
        } else {
            if ($event->event_format === 'hybrid' && $blank($event->virtual_url)) {
                $add('location', 'Add the livestream link for online guests of this hybrid event.');
            }
            if ($blank($event->venue_name)) {
                $add('location', 'Name the venue.');
            }
            $usAddress = strtoupper((string) ($event->country_code ?: 'US')) === 'US';
            if ($blank($event->street_address) || $blank($event->city) || $blank($event->zip_code) || ($usAddress && $blank($event->state_code))) {
                $add('location', 'Complete the venue address: street, city, '.($usAddress ? 'state and ZIP code.' : 'and postal code.'));
            }
            if (! $event->location_verified_at && app(MapLocationService::class)->enabled()) {
                $add('location', 'Look the address up on the map so guests get a pin and directions.', false);
            }
        }

        // Host contact
        if ($blank($event->organizer_name)) {
            $add('contact', 'Add the host or organization name.');
        }
        if (strlen(preg_replace('/\D/', '', (string) $event->organizer_phone)) < 7 || preg_replace('/\D/', '', (string) $event->organizer_phone) === '0000000') {
            $add('contact', 'Add a phone number guests can call.');
        }
        if ($blank($event->organizer_email)) {
            $add('contact', 'Add a support email for questions about orders.', false);
        }

        // Tickets and their inventory
        $currency = (string) ($event->currency ?: config('events.market.default_currency', 'USD'));
        $tiers = array_values(array_filter(is_array($event->ticket_tiers) ? $event->ticket_tiers : [],
            fn ($tier) => is_array($tier) && ($tier['is_active'] ?? $tier['isActive'] ?? true) !== false));
        $hasFood = $event->supports_food_ordering !== false
            && MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->where('is_active', true)->whereNull('deleted_at')->exists();
        if ($tiers === [] && ! $hasFood) {
            $add('tickets', 'Add at least one ticket type (free events need one at $0), or a food menu to sell.');
        }
        foreach ($tiers as $tier) {
            $name = (string) ($tier['name'] ?? 'A ticket type');
            if (TicketTierCatalog::priceMinorFor($tier, $currency) === null) {
                $add('tickets', "{$name} has no price.");
            }
            $available = TicketTierCatalog::available($tier);
            if ($available === null) {
                $add('tickets', "{$name} has no ticket quantity. Set how many are available.");
            } elseif ($available <= 0) {
                $add('tickets', "{$name} has no tickets left to sell.", false);
            }
        }
        if ($tiers !== [] && collect($tiers)->every(fn ($tier) => (TicketTierCatalog::available($tier) ?? 1) <= 0)) {
            $add('tickets', 'Every ticket type is sold out or has no tickets. Add tickets before publishing.');
        }

        // Food, when the host takes food orders
        if ($event->supports_food_ordering !== false) {
            $menu = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')->get();
            $active = $menu->where('is_active', true);
            if ($active->isEmpty()) {
                $add('menu', 'Food ordering is on but the menu is empty. Add menu items, or turn food ordering off.');
            }
            if (in_array($event->food_ordering_mode, ['event_day', 'both'], true) && ($blank($event->food_service_start_time) || $blank($event->food_service_end_time))) {
                $add('menu', 'Event-day food orders need food service hours.');
            }
            foreach ($active->filter(fn (MenuItem $item) => $item->isPackage()) as $package) {
                $ids = collect((array) ($package->package_config['components'] ?? []))->pluck('menu_item_id')
                    ->merge(collect((array) ($package->package_config['choice_groups'] ?? []))->flatMap(fn ($g) => array_column((array) ($g['options'] ?? []), 'menu_item_id')));
                if ($ids->contains(fn ($id) => ! $active->contains('id', $id))) {
                    $add('menu', "The '{$package->name}' package includes an item that is hidden or removed, so it cannot be ordered.");
                }
            }
            if ($active->isNotEmpty() && $active->every(fn (MenuItem $item) => blank($item->display_image_url))) {
                $add('menu', 'Add photos of your food. Guests order more when they can see it.', false);
            }
        }

        // Images
        if (! $event->flyer_path) {
            $add('branding', 'Upload a flyer or cover image. Until then the event uses a generated title card.', false);
        }

        // Refunds: the event's own policy or the organizer's
        if ($event->refund_policy_deadline_hours === null && $blank($event->refund_policy_notes)) {
            $policy = HostPaymentPolicy::where('organizer_id', $event->organizer_id)->first();
            if (! $policy || ($policy->refund_policy_deadline_hours === null && $blank($policy->refund_policy_notes))) {
                $add('policy', 'Set a refund policy: when guests can ask for a refund, and on what terms.');
            }
        }

        // The compliance publication gates (EventPublicationGates): the hosts' identity verification and host
        // acknowledgements, the event's own acknowledgement, its food and alcohol declarations, and every
        // requirement an administrator's rule makes mandatory for its jurisdiction. A compliance administrator's
        // override of a requirement item shows as a note and no longer blocks.
        foreach (app(EventPublicationGates::class)->check($event, $user) as $gate) {
            if ($gate['override']) {
                $add($gate['section'], 'Overridden by '.($gate['override']->grantor->name ?? 'a compliance administrator').' until '
                    .$gate['override']->review_by->format('j M Y')." ({$gate['override']->reason}): {$gate['message']}", false);
            } else {
                $add($gate['section'], $gate['message']);
            }
        }

        // Permission to publish
        if ($user && ! $user->hasRole(AccountType::EVENT_HOST) && ! $user->hasRole(AccountType::SYSTEM_ADMIN)) {
            $add('publishing', 'Only an approved event host can publish events.');
        }
        if ($event->status === 'cancelled') {
            $add('publishing', 'A cancelled event cannot be published again; create a new event instead.');
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $data  Validated menu item fields (snake_case)
     */
    public function createMenuItem(User $user, string $eventId, array $data): Event
    {
        $event = $this->findEvent($user, $eventId);
        $data = $this->normalizeMenuAvailability($data, $event->timezone);
        $this->assertMenuItemConsistent($data);
        $data = $this->withPackageConfig($event, $data);

        // A caller may choose the new item's id (a UUID), to attach a photo to it straight after.
        $item = new MenuItem(array_merge($data, [
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => $data['sort_order'] ?? ((int) $event->menuItems->max('sort_order') + 1),
        ]));
        if (isset($data['id']) && Str::isUuid((string) $data['id'])) {
            $item->id = (string) $data['id'];
        }
        $item->save();

        $this->audit($user, 'menu_item_created', 'menu_items', $event->id, "Menu item '{$data['name']}' added to '{$event->title}'.");

        return $this->findEvent($user, $eventId);
    }

    /**
     * @param  array<string, mixed>  $data  Validated menu item fields (snake_case)
     */
    public function updateMenuItem(User $user, string $eventId, string $itemId, array $data): Event
    {
        $event = $this->findEvent($user, $eventId);
        $item = $this->findMenuItem($event, $itemId);
        $data = $this->normalizeMenuAvailability($data, $event->timezone);
        $this->assertMenuItemConsistent(array_merge($item->only(['pricing_type', 'custom_option_groups', 'custom_amount_config']), $data));
        if ($item->isPackage() || ($data['item_type'] ?? null) === 'package') {
            $data = $this->withPackageConfig($event, array_merge(['item_type' => 'package', 'package_config' => $item->package_config ?? []], $data), $item->id);
        }

        // Replacing an uploaded photo with a link (or nothing) removes the stored file
        if (array_key_exists('image_url', $data) && $data['image_url'] !== $item->image_url && $item->image_path) {
            $this->media->delete($item->image_path);
            $this->media->deleteVariants($item->image_variants);
            $data['image_path'] = null;
            $data['image_variants'] = null;
        }

        $item->fill($data)->save();
        $this->audit($user, 'menu_item_updated', 'menu_items', $item->id, "Menu item '{$item->name}' updated on '{$event->title}'.");

        return $this->findEvent($user, $eventId);
    }

    /**
     * The host editor submits datetime-local values in the event's timezone; store them canonically in UTC.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeMenuAvailability(array $data, ?string $timezone): array
    {
        foreach (['available_from', 'available_until'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '') {
                $data[$field] = Carbon::parse((string) $data[$field], $timezone ?: config('app.timezone'))->utc();
            }
        }

        return $data;
    }

    /**
     * Soft delete: past orders keep their frozen item snapshots.
     */
    public function deleteMenuItem(User $user, string $eventId, string $itemId): Event
    {
        $event = $this->findEvent($user, $eventId);
        $item = $this->findMenuItem($event, $itemId);

        if ($event->status === 'published' && $event->menuItems->count() <= 1) {
            throw new \InvalidArgumentException('A published event needs at least one menu item. Unpublish it first.');
        }
        // A package is built from the event's items; removing one it uses would leave the package unorderable.
        $usedBy = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->where('item_type', 'package')->whereNull('deleted_at')
            ->get()->first(fn (MenuItem $package) => str_contains((string) json_encode($package->package_config), '"'.$item->id.'"'));
        if ($usedBy && $usedBy->id !== $item->id) {
            throw new \InvalidArgumentException("'{$item->name}' is part of the '{$usedBy->name}' package. Remove it from the package first.");
        }

        $item->delete();
        $this->audit($user, 'menu_item_deleted', 'menu_items', $item->id, "Menu item '{$item->name}' removed from '{$event->title}'.");

        return $this->findEvent($user, $eventId);
    }

    /**
     * Puts the event's menu in the given order (menu item ids, first to last). Ids not on this event are ignored;
     * items left out keep their place after the listed ones.
     */
    public function reorderMenu(User $user, string $eventId, array $orderedIds): Event
    {
        $event = $this->findEvent($user, $eventId);
        $items = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')
            ->orderBy('sort_order')->orderBy('name')->get()->keyBy('id');
        $ordered = collect($orderedIds)->map(fn ($id) => (string) $id)->filter(fn ($id) => $items->has($id))->unique()->values();
        $ordered = $ordered->merge($items->keys()->diff($ordered))->values();

        DB::transaction(function () use ($ordered, $items) {
            foreach ($ordered as $position => $id) {
                if ((int) $items[$id]->sort_order !== $position) {
                    $items[$id]->forceFill(['sort_order' => $position])->save();
                }
            }
        });
        $this->audit($user, 'menu_reordered', 'events', $event->id, "Menu order changed on '{$event->title}'.");

        return $this->findEvent($user, $eventId);
    }

    /**
     * A package's definition, checked against the event's own items (MealPackage::normalizeConfig). A package is
     * sold at its fixed price; a package cannot contain another package or itself.
     */
    private function withPackageConfig(Event $event, array $data, ?string $selfId = null): array
    {
        if (($data['item_type'] ?? 'item') !== 'package') {
            unset($data['package_config']);

            return $data;
        }
        $config = MealPackage::normalizeConfig((array) ($data['package_config'] ?? []), $event);
        if ($selfId !== null && str_contains((string) json_encode($config), '"'.$selfId.'"')) {
            throw new \InvalidArgumentException('A package cannot contain itself.');
        }
        $data['package_config'] = $config;
        $data['pricing_type'] = 'fixed';
        $data['custom_option_groups'] = null;

        return $data;
    }

    private function findMenuItem(Event $event, string $itemId): MenuItem
    {
        $item = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereKey($itemId)->first();
        if (! $item) {
            throw (new ModelNotFoundException('Menu item not found.'))->setModel(MenuItem::class);
        }

        return $item;
    }

    private function assertValidTimezone(string $timezone): void
    {
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new \InvalidArgumentException("Invalid IANA timezone '{$timezone}'.");
        }
    }

    /**
     * Validates ticket tiers pricing, stock availability, and sale windows on the server.
     *
     * @param  array<int, array<string, mixed>>  $tiers
     */
    private function assertTicketTiersValid(array $tiers, string $eventCurrency): void
    {
        foreach ($tiers as $idx => $tier) {
            if (! is_array($tier)) {
                throw new \InvalidArgumentException("Ticket tier #{$idx} must be an object.");
            }
            $name = trim((string) ($tier['name'] ?? ''));
            if (strlen($name) < 2) {
                throw new \InvalidArgumentException('Each ticket tier requires a name of at least 2 characters.');
            }
            $priceUsd = (float) ($tier['priceUSD'] ?? $tier['price_usd'] ?? -1);
            $priceJmd = (float) ($tier['priceJMD'] ?? $tier['price_jmd'] ?? -1);
            if ($priceUsd < 0 || $priceJmd < 0) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' prices cannot be negative.");
            }
            $stock = (int) ($tier['availableStock'] ?? $tier['available_stock'] ?? 0);
            if ($stock <= 0) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' must have a positive quantity limit.");
            }
            $maxPerCustomer = (int) ($tier['maxPerCustomer'] ?? $tier['max_per_customer'] ?? 1);
            if ($maxPerCustomer < 1 || $maxPerCustomer > $stock) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' maxPerCustomer must be between 1 and availableStock ({$stock}).");
            }
            $minPerOrder = (int) ($tier['minPerOrder'] ?? $tier['min_per_order'] ?? 1);
            if ($minPerOrder < 1 || $minPerOrder > $maxPerCustomer || $minPerOrder > $stock) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' minimum per order must be between 1 and its maximum per order.");
            }
            $admissionCount = (int) ($tier['admissionCount'] ?? $tier['admission_count'] ?? 1);
            if ($admissionCount < 1 || $admissionCount > 100) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' admissions per ticket must be between 1 and 100.");
            }
            if (isset($tier['category']) && (! is_string($tier['category']) || strlen($tier['category']) > 40)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' has an invalid category.");
            }
            if (isset($tier['visibility']) && ! in_array($tier['visibility'], ['public', 'hidden'], true)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' visibility must be public or hidden.");
            }
            if (isset($tier['designStyle']) && ! in_array($tier['designStyle'], ['premium_minimal', 'vip_dark', 'festival_color', 'modern_digital', 'elegant_gold', 'concert_pass'], true)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' has an unsupported design style.");
            }
            if (isset($tier['accentColor']) && ! in_array($tier['accentColor'], ['indigo', 'emerald', 'coral', 'cyan', 'violet', 'gold'], true)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' has an unsupported accent color.");
            }
            if (isset($tier['backgroundStyle']) && ! in_array($tier['backgroundStyle'], ['solid', 'gradient', 'glow'], true)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' has an unsupported background style.");
            }
            if (isset($tier['benefits']) && (! is_array($tier['benefits']) || count($tier['benefits']) > 20)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' may have at most 20 benefits.");
            }
            $saleStart = $tier['saleStartIso'] ?? $tier['sale_start_iso'] ?? null;
            $saleEnd = $tier['saleEndIso'] ?? $tier['sale_end_iso'] ?? null;
            if (! empty($saleStart) && ! empty($saleEnd)) {
                $startTs = strtotime((string) $saleStart);
                $endTs = strtotime((string) $saleEnd);
                if ($startTs === false || $endTs === false || $startTs > $endTs) {
                    throw new \InvalidArgumentException("Ticket tier '{$name}' sale start date must be on or before sale end date.");
                }
            }
        }
    }

    /**
     * The checkout has one authoritative currency per event; persist that currency on each tier for display.
     *
     * @param  array<int, mixed>  $tiers
     * @return array<int, mixed>
     */
    private function setTicketCurrency(array $tiers, string $currency): array
    {
        foreach ($tiers as &$tier) {
            if (is_array($tier)) {
                $tier['currency'] = strtoupper($currency);
            }
        }
        unset($tier);

        return $tiers;
    }

    /**
     * Customizable items need at least one option group; custom-amount items need a sane min/max range.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertMenuItemConsistent(array $data): void
    {
        $type = $data['pricing_type'] ?? 'fixed';

        if ($type === 'customizable' && empty($data['custom_option_groups'])) {
            throw new \InvalidArgumentException('Customizable items need at least one option group.');
        }

        if ($type === 'custom_amount') {
            $config = $data['custom_amount_config'] ?? null;
            if (! is_array($config)) {
                throw new \InvalidArgumentException('Custom-amount items need minimum and maximum amounts.');
            }
            foreach (['USD', 'JMD'] as $currency) {
                $min = (float) ($config["min{$currency}"] ?? 0);
                $max = (float) ($config["max{$currency}"] ?? 0);
                if ($min <= 0 || $max < $min) {
                    throw new \InvalidArgumentException("Custom-amount range in {$currency} must have a positive minimum no larger than the maximum.");
                }
            }
        }
    }

    /** @param array<int, array<string, mixed>> $items */
    private function assertMenuItemsConsistent(array $items): void
    {
        foreach ($items as $item) {
            if (is_array($item) && filled($item['name'] ?? null)) {
                $this->assertMenuItemConsistent($item);
            }
        }
    }

    private function audit(User $user, string $action, string $entity, string $targetId, string $details): void
    {
        SecurityAuditLog::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'actor_role' => $user->getActiveRole()->value,
            'action' => $action,
            'target_entity' => $entity,
            'target_id' => $targetId,
            'ip_address' => request()->ip() ?? '127.0.0.1',
            'user_agent' => request()->userAgent() ?? 'api',
            'details' => $details,
            'is_pii_access' => false,
            'created_at' => now(),
        ]);
    }
}
