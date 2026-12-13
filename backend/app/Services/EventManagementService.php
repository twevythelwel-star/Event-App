<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountType;
use App\Exceptions\SecurityException;
use App\Models\Event;
use App\Models\HostEventSetting;
use App\Models\HostPaymentPolicy;
use App\Models\OrganizerFollow;
use App\Models\User;
use App\Notifications\OrganizerEventPublishedNotification;
use App\Services\Compliance\EventComplianceService;
use App\Services\EventQr\EventQrService;
use App\Services\Events\EventCulturalCatalog;
use App\Services\Events\EventDetails;
use App\Services\Events\EventMenuService;
use App\Services\Events\EventPublicationReadiness;
use App\Services\Events\HostPaymentPolicySync;
use App\Services\Events\ManageableEvents;
use App\Services\Events\TicketTierRules;
use App\Services\Notifications\NotificationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An Event Host's events through their life: creating, duplicating, editing and changing status.
 *
 * Who may edit which event is ManageableEvents' decision; every method here looks events up through it.
 * Each change is checked in full before anything is written, then saved in one transaction with everything
 * it touches (the organizer's payment options, the cultural catalog, the compliance acknowledgement, starter
 * menu items and the audit entry). Work outside the database (QR artwork, notifications) runs after commit.
 *
 * Menus, publication readiness and the payment policy have their own classes; the methods here that
 * forward to them are kept for existing callers.
 */
class EventManagementService
{
    public const STATUSES = ['draft', 'published', 'unpublished', 'cancelled'];

    public const PAYMENT_POLICY_FIELDS = HostPaymentPolicySync::FIELDS;

    public const READINESS_SECTIONS = EventPublicationReadiness::SECTIONS;

    /** Event fields EventDetails::prepare fills (timetable, venue details, verified map pin and food plan). */
    private const DETAIL_FIELDS = ['end_date_iso', 'starts_at', 'ends_at', 'doors_open_time', 'setup_time',
        'food_service_start_time', 'food_service_end_time', 'ticket_sales_start_at', 'ticket_sales_end_at', 'early_bird_starts_at', 'early_bird_ends_at',
        'venue_type', 'venue_instructions', 'parking_information', 'location_source', 'location_place_id', 'location_verified_at',
        'food_ordering_mode', 'food_fulfillment', 'food_delivery_instructions', 'food_service_fee_minor', 'food_pickup_windows', 'food_max_orders',
        'fundraising_goal_minor', 'fundraising_label'];

    /** How food and alcohol are provided, and where (the requirements checklist). */
    private const SERVICE_FIELDS = ['food_service_mode', 'alcohol_service_mode', 'uses_licensed_caterer', 'uses_licensed_alcohol_vendor',
        'food_prep_state_code', 'food_prep_county', 'food_prep_city', 'alcohol_service_state_code', 'alcohol_service_county', 'alcohol_service_city'];

    /** Collections that define an event's offering, copied by duplicateEvent (never orders or tickets). */
    private const DUPLICATED_RELATIONS = ['menuItems', 'activities', 'stages', 'performers', 'mediaItems'];

    public function __construct(
        protected ManageableEvents $manageable,
        protected EventMenuService $menu,
        protected TicketTierRules $tierRules,
        protected EventCulturalCatalog $culture,
        protected HostPaymentPolicySync $paymentPolicy,
        protected EventPublicationReadiness $readiness,
        protected EventComplianceService $compliance,
        protected LocationAddressNormalizer $addresses,
    ) {}

    /**
     * Organizer ids whose events this user may edit, or null for every organizer (System Administrators).
     *
     * @return Collection<int, string>|null
     */
    public function manageableOrganizerIds(User $user): ?Collection
    {
        return $this->manageable->organizerIds($user);
    }

    /** @return Builder<Event> */
    public function eventsQuery(User $user): Builder
    {
        return $this->manageable->query($user);
    }

    public function findEvent(User $user, string $eventId): Event
    {
        return $this->manageable->find($user, $eventId);
    }

    /**
     * Create a new event (always a draft; publishing runs the readiness checks).
     *
     * @param  array<string, mixed>  $data  Validated event fields (snake_case)
     */
    public function createEvent(User $user, array $data): Event
    {
        $event = DB::transaction(fn (): Event => $this->createDraft($user, $data));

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

        $copy = DB::transaction(function () use ($user, $source): Event {
            $copy = $this->createDraft($user, $this->duplicateFields($source));

            // Flyer artwork points at the same stored files; keep the source's moderation state.
            if ($source->flyer_path) {
                $copy->forceFill($source->only(['flyer_path', 'flyer_thumbnail_path', 'flyer_variants', 'flyer_mime_type',
                    'flyer_size_bytes', 'flyer_width', 'flyer_height', 'flyer_moderation_status']))->save();
            }
            foreach (self::DUPLICATED_RELATIONS as $relation) {
                foreach ($source->{$relation} as $child) {
                    $copy->{$relation}()->save($child->replicate());
                }
            }
            $this->audit($user, $copy, 'event_duplicated', "Event '{$source->title}' duplicated as draft '{$copy->title}'.");

            return $copy;
        });

        app(EventQrService::class)->ensureFor($copy);

        return $this->findEvent($user, $copy->id);
    }

    /**
     * @param  array<string, mixed>  $data  Validated event fields (snake_case)
     */
    public function updateEvent(User $user, string $eventId, array $data): Event
    {
        $event = $this->findEvent($user, $eventId);
        $this->culture->assertValid($event, $data);
        $menuItems = is_array($data['menu_items'] ?? null) ? $data['menu_items'] : [];
        $this->menu->assertAllConsistent($menuItems);
        unset($data['menu_items']);
        $paymentInputs = Arr::only($data, self::PAYMENT_POLICY_FIELDS);
        $data = Arr::except($data, self::PAYMENT_POLICY_FIELDS);
        $data = $this->addresses->normalize(array_merge([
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
            $data['ticket_tiers'] = $this->validTiers($data['ticket_tiers'], (string) ($data['currency'] ?? $event->currency ?? config('events.market.default_currency', 'USD')));
        }
        $effectiveTimezone = $data['timezone'] ?? $event->timezone ?: config('events.market.default_timezone', 'America/New_York');
        if (array_key_exists('advance_order_deadline', $data)) {
            // Deadlines are entered in the event's own timezone; a blank one leaves the deadline as it is.
            if (blank($data['advance_order_deadline'])) {
                unset($data['advance_order_deadline']);
            } else {
                $data['advance_order_deadline'] = Carbon::parse($data['advance_order_deadline'], $effectiveTimezone)->utc();
            }
        }
        if (($data['is_ordering_open'] ?? false) === true && $event->status !== 'published') {
            throw new \InvalidArgumentException('Publish the event before opening it for orders.');
        }

        // The timetable, map pin and food plan, checked together with what the event already has.
        $data = EventDetails::prepare($data, $event);

        $before = $event->only(NotificationService::EVENT_NOTICE_FIELDS);
        // A material change to the jurisdiction, food or alcohol arrangements needs the declarations again.
        $reacknowledges = $this->compliance->checkUpdate($event, $data);
        $ackContext = $this->compliance->materialChanges($event, $data) !== [] ? 'event_material_change_reacknowledgement' : 'event_editing';

        DB::transaction(function () use ($user, $event, $data, $paymentInputs, $menuItems, $reacknowledges, $ackContext): void {
            $this->paymentPolicy->sync($user, (string) $event->organizer_id, $paymentInputs);
            $this->menu->createMany($user, $event->id, $menuItems);
            // The compliance declarations and the cultural catalog selections are stored below by their own services.
            $event->fill(Arr::except($data, [...EventComplianceService::fieldNames(), ...EventCulturalCatalog::INPUT_KEYS]));
            if ($event->allergen_disclosure_confirmed && $event->temperature_and_sanitation_confirmed && ! $event->compliance_verified_at) {
                $event->compliance_verified_at = now();
            }
            $event->save();
            $this->culture->sync($event, $data);
            if ($reacknowledges) {
                $this->compliance->record($user, $event, $data, $ackContext);
            }
            $this->audit($user, $event, 'event_updated', "Event '{$event->title}' updated: ".implode(', ', array_keys($data)).'.');
        });

        // Guests hear about a changed date, time or place only once the change is saved.
        NotificationService::afterEventSaved($event, $before);

        return $this->findEvent($user, $eventId);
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
                $this->tierRules->assertValid($event->ticket_tiers);
            }
        }

        $previous = $event->status;
        DB::transaction(function () use ($user, $event, $status, $previous): void {
            $event->status = $status;
            // A published event shows its flyer once it has one; until then it uses the generated title card.
            $event->is_flyer_public = $status === 'published' && filled($event->flyer_path);
            $event->is_ordering_open = $status === 'published';
            $event->save();
            $this->audit($user, $event, 'event_status_changed', "Event '{$event->title}' status {$previous} -> {$status}.");
        });

        // Tell followers a new event is on sale. Queued + preference-gated; never blocks publishing.
        if ($status === 'published' && $previous !== 'published') {
            $this->notifyFollowersOfPublish($event);
        }

        return $this->findEvent($user, $eventId);
    }

    /**
     * Cancel the event: it leaves discovery, ordering closes, and it can never be reopened. Orders and tickets
     * are kept so refunds can be handled; the host's reason goes into the audit log.
     */
    public function cancelEvent(User $user, string $eventId, string $reason): Event
    {
        return DB::transaction(function () use ($user, $eventId, $reason): Event {
            $event = $this->setStatus($user, $eventId, 'cancelled');
            $this->audit($user, $event, 'event_cancelled', "Event '{$event->title}' cancelled: {$reason}");

            return $event;
        });
    }

    /** Open or close advance ordering. Only a published event takes orders. */
    public function setOrderingOpen(User $user, string $eventId, bool $open): Event
    {
        $event = $this->findEvent($user, $eventId);
        if ($open && $event->status !== 'published') {
            throw new \InvalidArgumentException('Publish the event before opening it for orders.');
        }
        if ($open && $event->completed_at !== null) {
            throw new \InvalidArgumentException('This event is completed and no longer takes orders.');
        }
        if ($event->is_ordering_open !== $open) {
            DB::transaction(function () use ($user, $event, $open): void {
                $event->forceFill(['is_ordering_open' => $open])->save();
                $this->audit($user, $event, $open ? 'event_ordering_opened' : 'event_ordering_closed',
                    'Advance ordering '.($open ? 'opened' : 'closed')." for '{$event->title}'.");
            });
        }

        return $event;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function syncPaymentPolicy(User $user, string $organizerId, array $data): ?HostPaymentPolicy
    {
        return $this->paymentPolicy->sync($user, $organizerId, $data);
    }

    /** @return list<array{section: string, message: string, critical: bool}> */
    public function publicationReadiness(Event $event, ?User $user = null): array
    {
        return $this->readiness->check($event, $user);
    }

    /** @param  array<string, mixed>  $data  Validated menu item fields (snake_case) */
    public function createMenuItem(User $user, string $eventId, array $data): Event
    {
        return $this->menu->create($user, $eventId, $data);
    }

    /** @param  array<string, mixed>  $data  Validated menu item fields (snake_case) */
    public function updateMenuItem(User $user, string $eventId, string $itemId, array $data): Event
    {
        return $this->menu->update($user, $eventId, $itemId, $data);
    }

    public function deleteMenuItem(User $user, string $eventId, string $itemId): Event
    {
        return $this->menu->delete($user, $eventId, $itemId);
    }

    /** @param  array<int, mixed>  $orderedIds */
    public function reorderMenu(User $user, string $eventId, array $orderedIds): Event
    {
        return $this->menu->reorder($user, $eventId, $orderedIds);
    }

    /**
     * Checks the new event's input in full, then writes it and everything it brings with it. Runs inside the
     * caller's transaction.
     *
     * @param  array<string, mixed>  $data  Validated event fields (snake_case)
     */
    private function createDraft(User $user, array $data): Event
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
        $data = $this->addresses->normalize($data + ['event_status' => 'draft']);
        $data = EventDetails::prepare($data);
        $data['organizer_id'] = $organizerId;
        $this->culture->assertValid(null, $data);
        // The Event Compliance declarations: checked here when given, recorded once the event exists. A draft
        // saved before the host reaches them cannot be published until they are confirmed (publicationReadiness).
        $acknowledges = $this->compliance->submitted($data);
        if ($acknowledges) {
            $this->compliance->assertComplete($data);
        }

        // Saved host defaults (Settings → Event defaults) pre-fill anything the wizard/form left blank.
        $defaults = HostEventSetting::where('organizer_id', $organizerId)->first();

        $timezone = $data['timezone'] ?? $defaults->default_timezone ?? config('events.market.default_timezone', 'America/New_York');
        $this->assertValidTimezone($timezone);

        if (isset($data['ticket_tiers']) && is_array($data['ticket_tiers'])) {
            $data['ticket_tiers'] = $this->validTiers($data['ticket_tiers'], (string) ($data['currency'] ?? config('events.market.default_currency', 'USD')));
        }
        $menuItems = is_array($data['menu_items'] ?? null) ? $data['menu_items'] : [];
        $this->menu->assertAllConsistent($menuItems);
        unset($data['menu_items']);
        $paymentInputs = Arr::only($data, self::PAYMENT_POLICY_FIELDS);
        $data = Arr::except($data, self::PAYMENT_POLICY_FIELDS);
        $this->paymentPolicy->sync($user, $organizerId, $paymentInputs);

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
            ...Arr::only($data, self::SERVICE_FIELDS),
            'food_prepared_elsewhere' => (bool) ($data['food_prepared_elsewhere'] ?? false),
            'alcohol_served_elsewhere' => (bool) ($data['alcohol_served_elsewhere'] ?? false),
            'allergen_disclosure_confirmed' => (bool) ($data['allergen_disclosure_confirmed'] ?? false),
            'temperature_and_sanitation_confirmed' => (bool) ($data['temperature_and_sanitation_confirmed'] ?? false),
            'compliance_verified_at' => (! empty($data['allergen_disclosure_confirmed']) && ! empty($data['temperature_and_sanitation_confirmed'])) ? now() : null,
            'compliance_jurisdiction_county' => $data['compliance_jurisdiction_county'] ?? null,
            'compliance_jurisdiction_municipality' => $data['compliance_jurisdiction_municipality'] ?? ($data['city'] ?? null),
            ...Arr::only($data, self::DETAIL_FIELDS),
        ]);
        $this->culture->sync($event, $data);
        if ($acknowledges) {
            $this->compliance->record($user, $event, $data, 'event_creation');
        }
        // Event creation via the dashboard also supports starter menu items in the same request.
        $this->menu->createMany($user, $event->id, $menuItems);
        $this->audit($user, $event, 'event_created', "Draft event '{$event->title}' created via Event Wizard.");

        return $event;
    }

    /**
     * The fields a duplicate copies from its source: everything createDraft reads, read through the model so
     * JSON casts apply.
     *
     * @return array<string, mixed>
     */
    private function duplicateFields(Event $source): array
    {
        $data = $source->only([
            'organizer_id', 'tagline', 'category', 'photo_subject', 'summary', 'event_types', 'event_format',
            'expected_attendance', 'age_restriction', 'dress_code', 'accessibility_information', 'languages', 'visibility',
            'virtual_url', 'virtual_access_instructions', 'date_str', 'event_date_iso', 'time_str', 'start_time', 'end_time',
            'timezone', 'venue_name', 'venue_building_name', 'street_address', 'city', 'state_code', 'target_market_id',
            'zip_code', 'country_code', 'latitude', 'longitude', 'venue_address', 'coordinates', 'description', 'currency',
            'payment_methods', 'organizer_name', 'organizer_phone', 'organizer_whatsapp', 'organizer_email',
            'pickup_instructions', 'packaging_fee_usd', 'packaging_fee_jmd', 'supports_food_ordering', 'traditions',
            'refund_policy_deadline_hours', 'refund_policy_notes', 'refund_policy_mode', 'host_cancellation_policy',
            'postponement_policy', 'weather_cancellation_policy', 'food_order_cancellation_deadline_hours',
            'food_order_modification_deadline_hours', 'non_refundable_ticket_categories', 'serves_alcohol',
            'alcohol_age_verification_required', 'food_permit_status', 'food_permit_number', 'alcohol_permit_status',
            'alcohol_permit_number', 'food_prepared_elsewhere', 'alcohol_served_elsewhere', 'allergen_disclosure_confirmed',
            'temperature_and_sanitation_confirmed', 'compliance_jurisdiction_county', 'compliance_jurisdiction_municipality',
            ...self::DETAIL_FIELDS, ...self::SERVICE_FIELDS,
        ]);
        $data['title'] = mb_substr($source->title.' (Copy)', 0, 255);
        $data['advance_order_deadline'] = $source->advance_order_deadline->toIso8601String();
        $data['ticket_tiers'] = $source->ticket_tiers ?? [];

        return $data;
    }

    /**
     * @param  array<int, mixed>  $tiers
     * @return array<int, mixed> the tiers, each carrying the event's currency
     */
    private function validTiers(array $tiers, string $currency): array
    {
        $tiers = $this->tierRules->withCurrency($tiers, $currency);
        $this->tierRules->assertValid($tiers);

        return $tiers;
    }

    /** Email organizer followers that a new event is live. Chunked; each user's marketing preference applies. */
    private function notifyFollowersOfPublish(Event $event): void
    {
        try {
            OrganizerFollow::where('organizer_id', $event->organizer_id)
                ->with('user:id,email,name')
                ->chunkById(100, function ($follows) use ($event): void {
                    foreach ($follows as $follow) {
                        if ($follow->user) {
                            $follow->user->notify(new OrganizerEventPublishedNotification($event));
                        }
                    }
                });
        } catch (\Throwable $e) {
            // Notification delivery must never fail a status change.
            report($e);
        }
    }

    private function assertValidTimezone(string $timezone): void
    {
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new \InvalidArgumentException("Invalid IANA timezone '{$timezone}'.");
        }
    }

    private function audit(User $user, Event $event, string $action, string $details): void
    {
        AuditLogService::log(action: $action, targetEntity: 'events', targetId: (string) $event->id, details: $details,
            actor: $user, organizerId: (string) $event->organizer_id, eventId: (string) $event->id);
    }
}
