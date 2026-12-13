<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\SyncsMinorUnits;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\MediaStorageService;
use App\Support\Currency;
use App\Support\ResponsiveImage;
use App\Traits\BelongsToTenant;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Refund and cancellation policy columns (added to events and host_payment_policies in one migration loop, which
 * static analysis cannot read):
 *
 * @property string $refund_policy_mode
 * @property string $host_cancellation_policy
 * @property string $postponement_policy
 * @property string $weather_cancellation_policy
 * @property int|null $food_order_cancellation_deadline_hours
 * @property int|null $food_order_modification_deadline_hours
 * @property array<int, string>|null $non_refundable_ticket_categories
 *
 * The column is required once saved, but a draft built in memory (wizard previews, tests) may not have one yet:
 * @property Carbon|null $advance_order_deadline
 *
 * Set once the event is completed, by the scheduler or by hand (EventCompletion, decision 0012):
 * @property Carbon|null $completed_at
 */
class Event extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes, SyncsMinorUnits;

    /** Why an administrator removed an event; 'other' demands an additional written justification. */
    public const REMOVAL_CATEGORIES = [
        'inaccurate_information' => 'Inaccurate event information',
        'event_cancellation' => 'Event cancellation',
        'fraudulent_listing' => 'Fraudulent or misleading listing',
        'unauthorized_listing' => 'Unauthorized listing',
        'copyright_complaint' => 'Copyright complaint',
        'duplicate_event' => 'Duplicate event',
        'organizer_request' => 'Organizer request',
        'safety_legal_concern' => 'Safety or legal concern',
        'policy_violation' => 'Policy violation',
        'other' => 'Other',
    ];

    /** @use HasFactory<EventFactory> */
    use HasFactory;

    /**
     * New events get UUID keys, but the seeded demo catalogue uses readable keys such as
     * "evt-kingston-harbour-fry". Accept both so route model binding (worker terminal, ordering,
     * host staff pages) can find demo events. The lookup itself is unchanged: exact key match,
     * with the normal scopes applied.
     */
    protected function isValidUniqueId(mixed $value): bool
    {
        return Str::isUuid($value)
            || (is_string($value) && preg_match('/^evt-[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) === 1 && strlen($value) <= 64);
    }

    protected $hidden = [
        'virtual_url',
        'virtual_access_instructions',
        'food_permit_number',
        'alcohol_permit_number',
        'compliance_acknowledgement_id',
        'compliance_suspended_by',
        'compliance_suspension_reason',
        'creation_key',
    ];

    protected $fillable = [
        'organizer_id',
        'event_series_id',
        'slug',
        'title',
        'tagline',
        'category',
        'photo_subject',
        'summary',
        'event_types',
        'event_format',
        'expected_attendance',
        'age_restriction',
        'dress_code',
        'accessibility_information',
        'languages',
        'faqs',
        'show_attendee_count',
        'has_free_tier',
        'min_ticket_price_minor',
        'max_ticket_price_minor',
        'registration_questions',
        'waiver_text',
        'visibility',
        'is_featured',
        'virtual_url',
        'virtual_access_instructions',
        'date_str',
        'event_date_iso',
        'time_str',
        'start_time',
        'end_time',
        'timezone',
        'venue_name',
        'venue_building_name',
        'street_address',
        'city',
        'state_code',
        'target_market_id',
        'zip_code',
        'country_code',
        'latitude',
        'longitude',
        'venue_address',
        'coordinates',
        'description',
        'currency',
        'payment_methods',
        'organizer_name',
        'organizer_phone',
        'organizer_whatsapp',
        'organizer_email',
        'advance_order_deadline',
        'is_ordering_open',
        'status',
        'pickup_instructions',
        'packaging_fee_usd',
        'packaging_fee_jmd',
        'packaging_fee_minor',
        'supports_food_ordering',
        'ticket_tiers',
        'traditions',
        'flyer_path',
        'flyer_thumbnail_path',
        'flyer_variants',
        'flyer_moderation_status',
        'flyer_alt_text',
        'flyer_position_x',
        'flyer_position_y',
        'flyer_mime_type',
        'flyer_size_bytes',
        'flyer_width',
        'flyer_height',
        'is_flyer_public',
        'flyer_provenance',
        'flyer_provenance_detail',
        'flyer_source_url',
        'flyer_licence',
        'flyer_generation_meta',
        'refund_policy_deadline_hours',
        'refund_policy_notes',
        'refund_policy_mode',
        'host_cancellation_policy',
        'postponement_policy',
        'weather_cancellation_policy',
        'food_order_cancellation_deadline_hours',
        'food_order_modification_deadline_hours',
        'non_refundable_ticket_categories',
        'end_date_iso',
        'starts_at',
        'ends_at',
        'doors_open_time',
        'setup_time',
        'food_service_start_time',
        'food_service_end_time',
        'ticket_sales_start_at',
        'ticket_sales_end_at',
        'early_bird_starts_at',
        'early_bird_ends_at',
        'venue_type',
        'venue_instructions',
        'parking_information',
        'location_source',
        'location_place_id',
        'location_verified_at',
        'food_ordering_mode',
        'food_fulfillment',
        'food_delivery_instructions',
        'food_service_fee_minor',
        'food_pickup_windows',
        'food_max_orders',
        'fundraising_goal_minor',
        'fundraising_label',
        'creation_key',
        'serves_alcohol',
        'alcohol_age_verification_required',
        'food_permit_status',
        'food_permit_number',
        'alcohol_permit_status',
        'alcohol_permit_number',
        'allergen_disclosure_confirmed',
        'temperature_and_sanitation_confirmed',
        'compliance_verified_at',
        'compliance_jurisdiction_county',
        'compliance_jurisdiction_municipality',
        'compliance_acknowledgement_id',
        'compliance_reacknowledgement_required',
        'compliance_reacknowledgement_reason',
        'compliance_arrangement_fingerprint',
        // How food and alcohol are provided, and where (EventRequirementChecklist).
        'food_service_mode',
        'alcohol_service_mode',
        'uses_licensed_caterer',
        'uses_licensed_alcohol_vendor',
        'food_prepared_elsewhere',
        'food_prep_state_code',
        'food_prep_county',
        'food_prep_city',
        'alcohol_served_elsewhere',
        'alcohol_service_state_code',
        'alcohol_service_county',
        'alcohol_service_city',
    ];

    /** How guests may order food: before the event, on the day during food service, or both. */
    public const FOOD_ORDERING_MODES = ['preorder' => 'Preorders only', 'event_day' => 'Event-day purchases only', 'both' => 'Preorders and event-day purchases'];

    /** How food reaches guests. Delivery means to a table or a designated area at the venue. */
    public const FOOD_FULFILLMENT = ['pickup' => 'Pickup only', 'pickup_and_delivery' => 'Pickup, or delivery to a table or area'];

    public const FOOD_PERMIT_STATUSES = [
        'not_applicable' => 'No food prepared or served',
        'licensed_caterer_or_venue' => 'Licensed restaurant, caterer, or commercial kitchen',
        'temporary_food_permit_obtained' => 'Temporary / special-event food permit obtained',
        'permit_pending_inspection' => 'Permit application submitted — pending municipal inspection',
        'cottage_or_exempt_disclosed' => 'Exempt community / cottage food with required state disclosure',
    ];

    public const ALCOHOL_PERMIT_STATUSES = [
        'no_alcohol' => 'No alcohol sold, supplied, or served',
        'licensed_venue_or_bar' => 'Served under venue or licensed bar liquor licence',
        'special_event_permit_obtained' => 'Special-event / temporary alcohol permit obtained',
        'licensed_caterer_bartender' => 'Served by licensed alcohol caterer with certified bartenders',
    ];

    public const VENUE_TYPES = ['park' => 'Park or outdoor space', 'hall' => 'Hall or community center', 'restaurant' => 'Restaurant or bar',
        'church' => 'Church or place of worship', 'school' => 'School or campus', 'stadium' => 'Stadium or arena', 'beach' => 'Beach or waterfront',
        'private' => 'Private residence', 'street' => 'Street or block party', 'other' => 'Other'];

    protected $casts = [
        'compliance_suspended_at' => 'datetime',
        'advance_order_deadline' => 'datetime',
        'is_ordering_open' => 'boolean',
        'is_flyer_public' => 'boolean',
        'packaging_fee_usd' => 'decimal:2',
        'packaging_fee_jmd' => 'integer',
        'packaging_fee_minor' => 'integer',
        'supports_food_ordering' => 'boolean',
        'ticket_tiers' => 'array',
        'traditions' => 'array',
        'event_types' => 'array',
        'languages' => 'array',
        'faqs' => 'array',
        'show_attendee_count' => 'boolean',
        'has_free_tier' => 'boolean',
        'min_ticket_price_minor' => 'integer',
        'max_ticket_price_minor' => 'integer',
        'registration_questions' => 'array',
        'is_featured' => 'boolean',
        'expected_attendance' => 'integer',
        'payment_methods' => 'array',
        'flyer_size_bytes' => 'integer',
        'flyer_variants' => 'array',
        'flyer_generation_meta' => 'array',
        'vendor_applications_open' => 'boolean',
        'allow_ticket_transfers' => 'boolean',
        'waitlist_enabled' => 'boolean',
        'vendor_applications_close_at' => 'datetime',
        'flyer_width' => 'integer',
        'flyer_height' => 'integer',
        'flyer_position_x' => 'integer',
        'flyer_position_y' => 'integer',
        'refund_policy_deadline_hours' => 'integer',
        'food_order_cancellation_deadline_hours' => 'integer',
        'food_order_modification_deadline_hours' => 'integer',
        'non_refundable_ticket_categories' => 'array',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'completed_at' => 'datetime',
        'removed_at' => 'datetime',
        'ticket_sales_start_at' => 'datetime',
        'ticket_sales_end_at' => 'datetime',
        'early_bird_starts_at' => 'datetime',
        'early_bird_ends_at' => 'datetime',
        'location_verified_at' => 'datetime',
        'food_service_fee_minor' => 'integer',
        'food_pickup_windows' => 'array',
        'food_max_orders' => 'integer',
        'fundraising_goal_minor' => 'integer',
        'serves_alcohol' => 'boolean',
        'alcohol_age_verification_required' => 'boolean',
        'allergen_disclosure_confirmed' => 'boolean',
        'temperature_and_sanitation_confirmed' => 'boolean',
        'compliance_verified_at' => 'datetime',
        'compliance_reacknowledgement_required' => 'boolean',
        'uses_licensed_caterer' => 'boolean',
        'uses_licensed_alcohol_vendor' => 'boolean',
        'food_prepared_elsewhere' => 'boolean',
        'alcohol_served_elsewhere' => 'boolean',
    ];

    /**
     * Whether a guest may order food at this moment, and if not, why. Preorders close at the ordering deadline;
     * event-day purchases are open during food service hours on the event's days.
     *
     * @return array{open: bool, reason: ?string}
     */
    public function foodOrderingState(?\DateTimeInterface $now = null): array
    {
        $now ??= now();
        $mode = $this->food_ordering_mode ?: 'preorder';
        $deadline = $this->advance_order_deadline;
        $preorderOpen = $deadline === null || $now->getTimestamp() <= $deadline->getTimestamp();
        $serviceOpen = $this->isDuringFoodService($now);

        if ($mode === 'preorder') {
            return $preorderOpen ? ['open' => true, 'reason' => null] : ['open' => false, 'reason' => 'Food preorders for this event have closed.'];
        }
        if ($mode === 'event_day') {
            return $serviceOpen ? ['open' => true, 'reason' => null] : ['open' => false, 'reason' => 'Food can be bought only during food service hours at the event.'];
        }

        return $preorderOpen || $serviceOpen ? ['open' => true, 'reason' => null] : ['open' => false, 'reason' => 'Food preorders have closed and food service is not open right now.'];
    }

    /** Whether food service is running now, on any day of the event. */
    public function isDuringFoodService(\DateTimeInterface $now): bool
    {
        if (! $this->food_service_start_time || ! $this->food_service_end_time || ! $this->event_date_iso) {
            return false;
        }
        // Plain PHP dates, so this also runs where Carbon is not loaded.
        $tz = new \DateTimeZone($this->timezone ?: config('events.market.default_timezone', 'America/New_York'));
        $first = new \DateTimeImmutable(substr((string) $this->event_date_iso, 0, 10), $tz);
        $last = $this->end_date_iso ? new \DateTimeImmutable(substr((string) $this->end_date_iso, 0, 10), $tz) : $first;
        $nowTs = $now->getTimestamp();
        for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
            $open = \DateTimeImmutable::createFromFormat('Y-m-d H:i', $day->format('Y-m-d').' '.$this->food_service_start_time, $tz);
            $close = \DateTimeImmutable::createFromFormat('Y-m-d H:i', $day->format('Y-m-d').' '.$this->food_service_end_time, $tz);
            if (! $open || ! $close) {
                return false;
            }
            if ($close <= $open) {
                $close = $close->modify('+1 day');
            }
            if ($nowTs >= $open->getTimestamp() && $nowTs < $close->getTimestamp()) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{start: string, end: string, max_orders: ?int}> */
    public function pickupWindows(): array
    {
        return array_values(array_filter((array) ($this->food_pickup_windows ?? []), fn ($w) => is_array($w) && ! empty($w['start']) && ! empty($w['end'])));
    }

    /**
     * The recurring series this event was generated from, if any.
     *
     * @return BelongsTo<EventSeries, $this>
     */
    public function series(): BelongsTo
    {
        return $this->belongsTo(EventSeries::class, 'event_series_id');
    }

    /**
     * @return HasMany<MenuItem, $this>
     */
    public function menuItems(): HasMany
    {
        return $this->hasMany(MenuItem::class, 'event_id');
    }

    /**
     * @return BelongsToMany<CulturalCategory, $this>
     */
    public function culturalCategories(): BelongsToMany
    {
        return $this->belongsToMany(CulturalCategory::class, 'event_cultural_categories');
    }

    /**
     * @return BelongsToMany<Country, $this>
     */
    public function countries(): BelongsToMany
    {
        return $this->belongsToMany(Country::class, 'event_countries');
    }

    /**
     * @return BelongsToMany<Dish, $this, Pivot, 'pivot'>
     */
    public function dishes(): BelongsToMany
    {
        return $this->belongsToMany(Dish::class, 'event_dishes')->withPivot([
            'id', 'alternative_spellings', 'is_fusion', 'dietary_type',
        ])->withTimestamps();
    }

    /**
     * @return HasMany<EventDish, $this>
     */
    public function customDishes(): HasMany
    {
        return $this->hasMany(EventDish::class)->whereNull('dish_id');
    }

    /**
     * @return BelongsTo<UsState, $this>
     */
    public function state(): BelongsTo
    {
        return $this->belongsTo(UsState::class, 'state_code', 'code');
    }

    /**
     * @return BelongsTo<TargetMarket, $this>
     */
    public function targetMarket(): BelongsTo
    {
        return $this->belongsTo(TargetMarket::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'event_id');
    }

    /**
     * Determine if advance ordering is currently allowed for this event.
     */
    public function isOrderingAllowed(): bool
    {
        if (! $this->is_ordering_open || $this->status !== 'published') {
            return false;
        }

        if ($this->advance_order_deadline && now()->greaterThan($this->advance_order_deadline)) {
            return false;
        }

        return true;
    }

    /**
     * Check if this event can be publicly viewed by anonymous visitors.
     */
    public function isPubliclyViewable(): bool
    {
        return $this->status === 'published' && $this->visibility !== 'private';
    }

    /**
     * Image to show for this event. Uploaded flyers go through the access-checked media route;
     * seeded events point at a public /images path. Without a flyer the event gets a typographic flyer of its
     * own name, date and place (App\Support\GeneratedFlyer), never a photo of one culture standing in for it.
     */
    public function getDisplayImageUrlAttribute(): string
    {
        $path = (string) ($this->flyer_path ?? '');
        if (MediaStorageService::isStoredPath($path) && $this->flyerIsPublic()) {
            // Versioned by the stored file, so a replaced flyer is fetched afresh.
            return route('api.media.flyer', ['eventId' => $this->id, 'v' => substr(sha1($path), 0, 10)]);
        }
        // A host's linked artwork is theirs; a bundled stock photo is never an event's cover (ImageSubjects), so an
        // event without its own flyer is shown by artwork made from its own details instead.
        if (str_starts_with($path, 'https://')) {
            return $path;
        }

        return $this->id ? route('events.generated-flyer', $this->id) : '/images/event-placeholder.svg';
    }

    public function getDisplayThumbnailUrlAttribute(): string
    {
        if (MediaStorageService::isStoredPath($this->flyer_thumbnail_path) && $this->flyerIsPublic()) {
            return "/api/v1/media/events/{$this->id}/flyer?variant=thumbnail";
        }

        return $this->display_image_url;
    }

    /** Whether the host uploaded artwork (or the event points at a real image), rather than using the generated flyer. */
    public function hasFlyer(): bool
    {
        $path = (string) ($this->flyer_path ?? '');
        if (MediaStorageService::isStoredPath($path)) {
            return $this->flyerIsPublic();
        }

        // Only the host's own artwork counts as a flyer; a bundled photo of some other event never does.
        return str_starts_with($path, 'https://');
    }

    /** Whether an administrator hid the uploaded flyer (moderation); the generated flyer shows in its place. */
    public function flyerIsHidden(): bool
    {
        return ($this->flyer_moderation_status ?? 'approved') === 'hidden';
    }

    /** Whether the flyer was attached for the event and still waits for its host to approve it. */
    public function flyerIsPending(): bool
    {
        return ($this->flyer_moderation_status ?? 'approved') === 'pending';
    }

    /** Whether the uploaded flyer may be shown publicly: approved, neither hidden nor awaiting the host's review. */
    public function flyerIsPublic(): bool
    {
        return ($this->flyer_moderation_status ?? 'approved') === 'approved';
    }

    /** The event's cover (its flyer, or the generated artwork) as a responsive image. */
    public function coverImage(): ResponsiveImage
    {
        return ResponsiveImage::forEventCover($this);
    }

    /**
     * The event's gallery photos people may see: approved ones, in the host's order.
     *
     * @return Collection<int, EventMedia>
     */
    public function visibleGallery(): Collection
    {
        $media = $this->relationLoaded('mediaItems') ? $this->mediaItems : $this->mediaItems()->get();

        return $media->where('media_type', 'gallery')->filter->publiclyVisible()->values();
    }

    /**
     * Approved host photos of one kind ('cover' main photo, 'venue'), in the host's order.
     *
     * @return Collection<int, EventMedia>
     */
    public function visiblePhotos(string $kind): Collection
    {
        $media = $this->relationLoaded('mediaItems') ? $this->mediaItems : $this->mediaItems()->get();

        return $media->where('media_type', $kind)->filter->publiclyVisible()->sortBy('sort_order')->values();
    }

    /**
     * The schedule: activities in time order.
     *
     * @return HasMany<EventActivity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(EventActivity::class)->orderBy('starts_at');
    }

    /**
     * The stages and places activities happen at.
     *
     * @return HasMany<EventStage, $this>
     */
    public function stages(): HasMany
    {
        return $this->hasMany(EventStage::class)->orderBy('sort_order');
    }

    /**
     * The DJs, performers, bands, speakers and hosts on the bill.
     *
     * @return HasMany<EventPerformer, $this>
     */
    public function performers(): HasMany
    {
        return $this->hasMany(EventPerformer::class)->orderBy('sort_order');
    }

    /**
     * @return HasMany<EventMedia, $this>
     */
    public function mediaItems(): HasMany
    {
        return $this->hasMany(EventMedia::class)->orderBy('sort_order')->orderBy('created_at');
    }

    /**
     * Social posts prepared for this event's promotional content.
     *
     * @return HasMany<SocialPost, $this>
     */
    public function socialPosts(): HasMany
    {
        return $this->hasMany(SocialPost::class);
    }

    /**
     * Historical source references for the event's flyer (the flyer is columns on this model, so
     * references attach to the event with image_role 'flyer').
     *
     * @return MorphMany<ImageSourceReference, $this>
     */
    public function flyerSourceReferences(): MorphMany
    {
        return $this->morphMany(ImageSourceReference::class, 'imageable');
    }

    /**
     * Social-post image attachments that use this event's flyer.
     *
     * @return MorphMany<SocialPostImage, $this>
     */
    public function flyerSocialPostImages(): MorphMany
    {
        return $this->morphMany(SocialPostImage::class, 'imageable');
    }

    public function flyerProvenanceLabel(): string
    {
        return EventMedia::PROVENANCE[$this->flyer_provenance ?? 'unknown'] ?? EventMedia::PROVENANCE['unknown'];
    }

    /**
     * Everything drawn on the venue plan — admission areas, tables, food stations, vendor booths, parking.
     *
     * @return HasMany<VenueArea, $this>
     */
    public function venueAreas(): HasMany
    {
        return $this->hasMany(VenueArea::class)->orderBy('sort_order');
    }

    /**
     * Translated content for the languages declared in `languages`.
     *
     * @return HasMany<EventTranslation, $this>
     */
    public function translations(): HasMany
    {
        return $this->hasMany(EventTranslation::class);
    }

    /**
     * Customer reviews; only visible ones count toward the public rating.
     *
     * @return HasMany<EventReview, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(EventReview::class);
    }

    /**
     * Visible-review aggregate for cards and the event page.
     *
     * @return array{count: int, average: ?float}
     */
    public function ratingSummary(): array
    {
        $row = $this->reviews()->where('is_visible', true)
            ->selectRaw('COUNT(*) as cnt, AVG(rating) as avg_rating')->toBase()->first();
        $count = (int) ($row->cnt ?? 0);

        return [
            'count' => $count,
            'average' => $count ? round((float) $row->avg_rating, 1) : null,
        ];
    }

    /**
     * The traditions and cuisines this event celebrates, as config/traditions.php keys: the host's own choice,
     * or, until the host chooses, a suggestion from the event's title, description and active menu.
     *
     * @return list<string>
     */
    public function traditionKeys(): array
    {
        $catalog = (array) config('traditions', []);
        $chosen = is_array($this->traditions) ? array_values(array_filter($this->traditions, fn ($key) => isset($catalog[$key]))) : [];
        if ($this->traditions !== null) {
            return $chosen;
        }

        $menu = $this->relationLoaded('menuItems')
            ? $this->menuItems->where('is_active', true)->map(fn ($item) => $item->name.' '.$item->description)->implode(' ')
            : '';
        $text = mb_strtolower(implode(' ', [$this->title, $this->tagline, $this->description, $this->category, $menu]));
        $found = [];
        foreach ($catalog as $key => $tradition) {
            foreach ($tradition['words'] ?? [] as $word) {
                if (preg_match('/\b'.preg_quote($word, '/').'/u', $text) === 1) {
                    $found[] = $key;
                    break;
                }
            }
        }

        return $found;
    }

    /** @return list<string> human labels for traditionKeys() */
    public function traditionLabels(): array
    {
        return array_map(fn ($key) => (string) config("traditions.{$key}.label", $key), $this->traditionKeys());
    }

    /**
     * Generate the unique, shareable public URL for this event.
     */
    public function getShareableUrlAttribute(): string
    {
        $identifier = $this->slug ?: $this->id;

        return "https://islandevents.app/e/{$identifier}";
    }

    /**
     * Generate social sharing metadata for OpenGraph and Twitter cards.
     *
     * @return array{og_title: string, og_description: string, og_image: string, og_url: string}
     */
    public function getSocialMetadataAttribute(): array
    {
        return [
            'og_title' => "{$this->title} | EventBite",
            'og_description' => $this->tagline ?: ($this->description ? substr($this->description, 0, 150).'...' : ''),
            'og_image' => $this->flyer_path ? "https://islandevents.app/storage/{$this->flyer_path}" : 'https://islandevents.app/images/default_caribbean_feast.jpg',
            'og_url' => $this->shareable_url,
        ];
    }

    /** @return array<string, string> */
    protected function minorUnitPairs(): array
    {
        return [strtoupper($this->minorUnitCurrency()) === 'JMD' ? 'packaging_fee_jmd' : 'packaging_fee_usd' => 'packaging_fee_minor'];
    }

    protected function minorUnitCurrency(): string
    {
        return (string) ($this->currency ?: Currency::defaultCode());
    }

    protected static function booted(): void
    {
        static::saving(function (self $event): void {
            if (! $event->exists || $event->isDirty('ticket_tiers') || $event->isDirty('currency')) {
                $event->syncTicketPriceSummary();
            }
        });
    }

    /**
     * Compute indexed min/max minor-unit ticket prices and free-tier availability from a raw ticket_tiers payload.
     *
     * @return array{min_minor: ?int, max_minor: ?int, has_free_tier: bool}
     */
    public static function summarizeTicketPrices(mixed $rawTiers, string $currency): array
    {
        $tiers = is_string($rawTiers) ? json_decode($rawTiers, true) : $rawTiers;
        if (! is_array($tiers)) {
            return ['min_minor' => null, 'max_minor' => null, 'has_free_tier' => false];
        }

        $normalizedCurrency = strtoupper($currency !== '' ? $currency : Currency::defaultCode());
        $prices = [];
        $hasFree = false;

        foreach ($tiers as $tier) {
            if (! is_array($tier)) {
                continue;
            }
            if (($tier['isActive'] ?? $tier['is_active'] ?? true) === false) {
                continue;
            }
            if (($tier['visibility'] ?? 'public') !== 'public') {
                continue;
            }
            $minor = TicketTierCatalog::priceMinorFor($tier, $normalizedCurrency);
            if ($minor === null) {
                continue;
            }
            if ($minor === 0) {
                $hasFree = true;
            }
            $prices[] = $minor;
        }

        return [
            'min_minor' => $prices === [] ? null : min($prices),
            'max_minor' => $prices === [] ? null : max($prices),
            'has_free_tier' => $hasFree,
        ];
    }

    /** Synchronize denormalized SQL price columns on the model before save. */
    public function syncTicketPriceSummary(): void
    {
        $summary = self::summarizeTicketPrices($this->ticket_tiers, $this->minorUnitCurrency());
        $this->setAttribute('min_ticket_price_minor', $summary['min_minor']);
        $this->setAttribute('max_ticket_price_minor', $summary['max_minor']);
        $this->setAttribute('has_free_tier', $summary['has_free_tier']);
    }

    /**
     * @return HasMany<EventComplianceAcknowledgement, $this>
     */
    public function complianceAcknowledgements(): HasMany
    {
        return $this->hasMany(EventComplianceAcknowledgement::class, 'event_id', 'id')
            ->orderByDesc('accepted_at_utc');
    }

    /**
     * @return BelongsTo<EventComplianceAcknowledgement, $this>
     */
    public function activeComplianceAcknowledgement(): BelongsTo
    {
        return $this->belongsTo(EventComplianceAcknowledgement::class, 'compliance_acknowledgement_id', 'id');
    }
}
