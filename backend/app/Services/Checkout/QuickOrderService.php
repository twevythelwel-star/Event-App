<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use App\Payments\PaymentMethods;
use App\Services\Events\EventSchedule;
use App\Services\OrderPlacementException;
use App\Services\OrderPlacementService;
use App\Services\Payments\StripeConnectService;
use Illuminate\Support\Collection;

/**
 * 1-tap mid-event food ordering for attendees: pick dishes, then pay with Apple Pay or Google Pay (Stripe's
 * Express Checkout Element) or a saved card. The order goes through the normal OrderPlacementService (stock,
 * prices, fees and taxes re-checked under lock) and the PaymentIntent through StripeConnectService; only the
 * Stripe webhook marks it paid.
 */
final class QuickOrderService
{
    /** Orders that show the buyer is at (or holds tickets for) the event. */
    public const ATTENDEE_STATUSES = ['paid', 'partially_refunded', 'confirmed', 'completed'];

    public function __construct(
        private readonly WalkUpSaleService $catalogs,
        private readonly OrderQuoteService $quotes,
        private readonly OrderPlacementService $placement,
        private readonly StripeConnectService $stripe,
    ) {}

    public function isAttendee(User $user, Event $event): bool
    {
        return Order::withoutGlobalScopes()->whereNull('deleted_at')->where('event_id', $event->id)
            ->where('user_id', $user->id)->whereIn('status', self::ATTENDEE_STATUSES)->exists();
    }

    /** Why quick ordering is closed for this event right now, or null when it is open. */
    public function closedReason(Event $event): ?string
    {
        if ($event->supports_food_ordering === false || ! $event->is_ordering_open) {
            return 'Food ordering is closed for this event right now.';
        }
        if (! collect(PaymentMethods::availableFor($event))->contains('value', 'card') || ! $this->stripe->configured()) {
            return 'Phone payments are not set up for this event. Order at a food stand instead.';
        }

        return null;
    }

    /** @return Collection<int, array{id: string, name: string, price_minor: int}> */
    public function menu(Event $event): Collection
    {
        return $this->catalogs->catalog($event)['food'];
    }

    /**
     * The exact amount Apple Pay / Google Pay will show, priced like checkout (fees and taxes included).
     *
     * @param  array<string, int>  $quantities  menu item id => quantity
     * @return array{total_minor: int, currency: string, problems: list<string>}
     */
    public function quote(Event $event, User $user, array $quantities, ?string $table): array
    {
        $quote = $this->quotes->quote($event, [
            'items' => collect($quantities)->map(fn (int $quantity) => ['quantity' => $quantity])->all(),
            'food' => $this->foodChoice($event, $table),
        ], $user->id);

        return ['total_minor' => (int) $quote['total_minor'], 'currency' => strtolower((string) $quote['currency']),
            'problems' => array_values($quote['problems'])];
    }

    /**
     * Place the card order and open its PaymentIntent.
     *
     * @param  array<string, int>  $quantities
     * @return array{order: Order, client_secret: string}
     *
     * @throws OrderPlacementException
     */
    public function place(Event $event, User $user, array $quantities, ?string $table, string $idempotencyKey): array
    {
        $items = collect($quantities)->filter(fn (int $q) => $q > 0)
            ->map(fn (int $q, string $id) => ['menu_item_id' => $id, 'quantity' => $q])->values()->all();
        if ($items === []) {
            throw new OrderPlacementException('Add at least one dish.');
        }

        $placed = $this->placement->placeOrder($event, [
            'customer_name' => $user->name,
            'customer_phone' => $user->phone ?: $this->lastPhone($user, $event),
            'items' => $items,
            'method' => 'card',
            'food' => $this->foodChoice($event, $table),
            'notes' => $table !== null ? "Quick order from table {$table}." : 'Quick order.',
            'idempotency_key' => 'quick-'.$idempotencyKey,
        ], $user);
        if (! ($placed['success'] ?? false) || ! ($placed['order'] ?? null) instanceof Order) {
            throw new OrderPlacementException((string) ($placed['error'] ?? 'The order could not be placed.'));
        }

        $intent = $this->stripe->createPaymentIntent($placed['order'], 'card');

        return ['order' => $placed['order'], 'client_secret' => (string) $intent['client_secret']];
    }

    /**
     * Table service when the event delivers food to seats, otherwise pickup at the stand.
     *
     * @return array<string, string>
     */
    private function foodChoice(Event $event, ?string $table): array
    {
        if ($table !== null && $event->food_fulfillment === 'pickup_and_delivery') {
            return ['method' => 'delivery', 'delivery_location' => 'Table '.$table];
        }
        $firstWindow = collect($event->pickupWindows())->first();

        return ['method' => 'pickup', 'pickup_window' => $firstWindow ? EventSchedule::windowKey($firstWindow) : ''];
    }

    private function lastPhone(User $user, Event $event): string
    {
        return (string) Order::withoutGlobalScopes()->where('user_id', $user->id)->where('event_id', $event->id)
            ->whereNotNull('customer_phone')->latest()->value('customer_phone');
    }
}
