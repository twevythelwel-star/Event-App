<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Enums\AccountType;
use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\User;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\Compliance\EventPublicationGates;

/**
 * Everything checked before an event may be published, as a list of problems. A critical problem blocks
 * publication; the rest are recommendations shown on the review screen. An empty list means ready.
 */
final class EventPublicationReadiness
{
    /** The event form's sections, for linking a readiness problem to where it is fixed. */
    public const SECTIONS = [
        'overview' => 'Basics', 'location' => 'When and where', 'contact' => 'Contact', 'menu' => 'Food ordering',
        'tickets' => 'Tickets', 'payments' => 'Payments', 'policy' => 'Cancellations and refunds', 'compliance' => 'Food, alcohol and legal compliance', 'event-compliance' => 'Event Compliance',
        'identity' => 'Host verification and acknowledgements', 'requirements' => 'Permits and local requirements',
        'branding' => 'Flyer and images', 'publishing' => 'Publishing',
    ];

    public function __construct(
        private readonly EventPublicationGates $gates,
        private readonly MapLocationService $maps,
    ) {}

    /** @return list<array{section: string, message: string, critical: bool}> */
    public function check(Event $event, ?User $user = null): array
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
            if (! $event->location_verified_at && $this->maps->enabled()) {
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
            // A host policy always carries a refund deadline (48 hours unless changed), so only its absence counts.
            if ($policy === null) {
                $add('policy', 'Set a refund policy: when guests can ask for a refund, and on what terms.');
            }
        }

        // The compliance publication gates (EventPublicationGates): the hosts' identity verification and host
        // acknowledgements, the event's own acknowledgement, its food and alcohol declarations, and every
        // requirement an administrator's rule makes mandatory for its jurisdiction. A compliance administrator's
        // override of a requirement item shows as a note and no longer blocks.
        foreach ($this->gates->check($event, $user) as $gate) {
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
}
