<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Models\Event;
use App\Models\EventQrCode;
use App\Models\EventReview;
use App\Models\EventTranslation;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrganizerFollow;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Checkout\PaymentOptions;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\Pricing\ChargeCalculator;
use App\Support\Currency;
use App\Support\EventListing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What the public event page shows (and the host's preview of it). Everything is read from the event's own
 * configuration; ordering itself happens in CheckoutController.
 */
final class EventPageData
{
    /** Settled orders: they count as attendance and allow a review. */
    private const SETTLED = ['paid', 'partially_paid', 'confirmed', 'completed'];

    /**
     * The purchase panel: prices, availability, payment methods, charges and the event QR.
     *
     * @return array{currency: string, tiers: list<array<string, mixed>>, menu: Collection<int, MenuItem>, availability: array<string, mixed>, fromPriceText: ?string, canOrder: bool, purchasesClosed: bool, paymentMethods: mixed, chargeRules: mixed, packagingFeeMinor: int, policy: ?HostPaymentPolicy, eventQr: array{image: string, link: string}|null}
     */
    public function purchaseOptions(Event $event, bool $qrOnlyWhenPublished = true): array
    {
        $currency = $event->currency ?: Currency::defaultCode();
        $menu = $event->menuItems->where('is_active', true)->sortBy('sort_order')->values();
        $availability = EventListing::availability($event);
        // A cancelled or finished event sells nothing, whatever its tiers and menu say (decision 0014).
        $purchasesClosed = EventPurchaseEligibility::isClosed($event);
        $canOrder = ! $purchasesClosed && (in_array($availability['key'], ['on_sale', 'food'], true)
            || ($event->isOrderingAllowed() && $menu->isNotEmpty() && $event->supports_food_ordering));

        $qr = EventQrCode::where('event_id', $event->id)->first();
        $eventQr = $qr && $qr->isReady() && (! $qrOnlyWhenPublished || $event->status === 'published')
            ? ['image' => route('event-qr.public', $qr->public_code), 'link' => route('event-qr.resolve', $qr->public_code)]
            : null;

        return [
            'currency' => $currency,
            'tiers' => TicketTierCatalog::sellable($event),
            'menu' => $menu,
            'availability' => $availability,
            'fromPriceText' => EventListing::fromPriceText($event),
            'canOrder' => $canOrder,
            'purchasesClosed' => $purchasesClosed,
            // Accepted payment methods: names only. Account details are shown on the customer's own order.
            'paymentMethods' => PaymentOptions::forEvent($event),
            'chargeRules' => (new ChargeCalculator)->applicableRules($event),
            'packagingFeeMinor' => $menu->isNotEmpty() ? (int) $event->packaging_fee_minor : 0,
            'policy' => HostPaymentPolicy::where('organizer_id', $event->organizer_id)->first(),
            'eventQr' => $eventQr,
        ];
    }

    /**
     * Up to four upcoming published events: same category or same city first, then soonest. Bounded queries.
     *
     * @return Collection<int, Event>
     */
    public function relatedEvents(Event $event): Collection
    {
        $relatedQuery = $this->upcomingPublicEventsExcept($event);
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
            $relatedEvents = $this->upcomingPublicEventsExcept($event)
                ->orderByRaw('event_date_iso IS NULL')->orderBy('event_date_iso')->limit(4)->get()
                ->reject(fn (Event $related) => EventListing::hasEnded($related))->values();
        }

        return $relatedEvents;
    }

    /**
     * Reviews: the public aggregate and latest visible reviews, plus whether this signed-in customer can leave one
     * (a settled order), their own review, and whether they follow the organizer.
     *
     * @return array{ratingSummary: mixed, visibleReviews: Collection<int, EventReview>, reviewData: array{can_review: bool, existing: ?EventReview}, followingOrganizer: bool}
     */
    public function reviews(Event $event, ?User $user): array
    {
        $reviewData = ['can_review' => false, 'existing' => null];
        $followingOrganizer = false;
        if ($user) {
            $reviewData['can_review'] = Order::allTenants()->where('event_id', $event->id)
                ->where('user_id', $user->id)
                ->whereIn('status', self::SETTLED)->exists();
            $reviewData['existing'] = $event->reviews()->where('user_id', $user->id)->first();
            $followingOrganizer = OrganizerFollow::where('user_id', $user->id)
                ->where('organizer_id', $event->organizer_id)->exists();
        }

        return [
            'ratingSummary' => $event->ratingSummary(),
            'visibleReviews' => $event->reviews()->where('is_visible', true)
                ->with('user:id,name')->latest('created_at')->limit(6)->get(),
            'reviewData' => $reviewData,
            'followingOrganizer' => $followingOrganizer,
        ];
    }

    /** Social proof: how many tickets are held for settled orders, when the host shows it. */
    public function attendeeCount(Event $event): ?int
    {
        return $event->show_attendee_count
            ? Ticket::whereHas('order', fn ($q) => $q->allTenants()
                ->where('event_id', $event->id)
                ->whereIn('status', [...self::SETTLED, 'partially_refunded']))
                ->count()
            : null;
    }

    /**
     * Fundraising progress: donation (custom-amount) line totals on settled orders.
     *
     * @return array{raised_minor: int, goal_minor: int}|null
     */
    public function fundraising(Event $event): ?array
    {
        if (! $event->fundraising_goal_minor) {
            return null;
        }
        $raisedMinor = (int) OrderItem::whereNotNull('custom_donation_amount')
            ->whereHas('order', fn ($q) => $q->allTenants()->where('event_id', $event->id)
                ->whereIn('status', self::SETTLED))
            ->sum('line_total_minor');

        return ['raised_minor' => $raisedMinor, 'goal_minor' => (int) $event->fundraising_goal_minor];
    }

    /**
     * Translated content: the requested language must be declared on the event and have a saved translation; its
     * fields overlay the originals in memory (never saved).
     *
     * @return array{activeLang: ?string, availableTranslations: Collection<string, EventTranslation>}
     */
    public function applyTranslation(Event $event, ?string $requested): array
    {
        $activeLang = null;
        $translationLangs = collect($event->languages ?? [])
            ->map(fn ($l) => Str::lower(trim((string) $l)))->filter()->unique()->values();
        $availableTranslations = $event->translations
            ->filter(fn ($t) => $translationLangs->contains(Str::lower($t->locale)))
            ->keyBy(fn ($t) => Str::lower($t->locale));
        $requestedLang = Str::lower(trim((string) $requested));
        if ($requestedLang !== '' && $availableTranslations->has($requestedLang)) {
            $t = $availableTranslations->get($requestedLang);
            foreach (['title', 'summary', 'description', 'venue_instructions'] as $field) {
                if (filled($t->{$field})) {
                    $event->{$field} = $t->{$field};
                }
            }
            $activeLang = $requestedLang;
        }

        return ['activeLang' => $activeLang, 'availableTranslations' => $availableTranslations];
    }

    /** @return Builder<Event> */
    private function upcomingPublicEventsExcept(Event $event): Builder
    {
        return Event::allTenants()->with(['menuItems' => fn ($q) => $q->where('is_active', true)])
            ->where('status', 'published')->where('visibility', 'public')->whereKeyNot($event->id)
            ->where(fn ($q) => $q->whereNull('event_date_iso')->orWhereDate('event_date_iso', '>=', now()->toDateString()));
    }
}
