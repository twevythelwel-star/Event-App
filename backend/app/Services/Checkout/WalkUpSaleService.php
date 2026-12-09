<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\CashPayment;
use App\Models\Event;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use App\Services\CashLedgerService;
use App\Services\OrderPlacementException;
use App\Services\OrderPlacementService;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Walk-up Box Office & Kitchen POS: on-site staff sell tickets and food to a buyer standing at the desk.
 *
 * The sale goes through the same order placement as online checkout (stock locks, ticket release schedules,
 * waitlist holds, fees and taxes), then is settled at once with an audited cash receipt. Both steps share one
 * transaction: a sale is either a paid order with its receipt and tickets, or nothing at all.
 */
final class WalkUpSaleService
{
    public function __construct(
        private readonly OrderPlacementService $placement,
        private readonly CashLedgerService $ledger,
    ) {}

    /**
     * What the desk can sell: ticket types on sale now and active dishes, each priced in the event's currency.
     *
     * @return array{tickets: Collection<int, array{id: string, name: string, price_minor: int}>, food: Collection<int, array{id: string, name: string, price_minor: int}>}
     */
    public function catalog(Event $event): array
    {
        $currency = (string) ($event->currency ?: 'USD');

        $tickets = collect(is_array($event->ticket_tiers) ? $event->ticket_tiers : [])
            ->filter(fn ($tier) => is_array($tier) && filled($tier['id'] ?? null) && ($tier['isActive'] ?? true) !== false
                && TicketTierCatalog::saleWindow(TicketTierCatalog::withEventSaleWindow($tier, $event)) === 'open')
            ->map(fn (array $tier) => [
                'id' => (string) $tier['id'],
                'name' => (string) ($tier['name'] ?? 'Ticket'),
                'price_minor' => (int) (TicketTierCatalog::currentPriceMinor($tier, $currency, $event) ?? 0),
            ])
            ->values();

        $food = $event->supports_food_ordering === false ? collect() : MenuItem::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('is_active', true)
            ->orderBy('category')
            ->orderBy('name')
            ->get()
            ->map(fn (MenuItem $item) => [
                'id' => (string) $item->id,
                'name' => (string) $item->name,
                'price_minor' => $item->priceMinorIn($currency),
            ])
            ->values();

        return ['tickets' => $tickets, 'food' => $food];
    }

    /**
     * Ring up one walk-up sale and settle it in cash.
     *
     * @param  array{customer_name: string, customer_phone: string, email?: ?string, items: list<array{id: string, quantity: int}>,
     *     amount_tendered?: float|int|string|null, waiver_accepted?: bool, registration_answers?: array<string, string>, idempotency_key?: ?string}  $sale
     * @return array{order: Order, receipt: ?CashPayment, change_minor: int}
     *
     * @throws OrderPlacementException when the sale cannot be made (sold out, food closed, too little cash)
     */
    public function sell(User $staff, Event $event, array $sale): array
    {
        $items = collect($sale['items'])
            ->filter(fn (array $line) => (int) ($line['quantity'] ?? 0) > 0)
            ->map(fn (array $line) => ['menu_item_id' => (string) $line['id'], 'quantity' => (int) $line['quantity']])
            ->values()
            ->all();
        if ($items === []) {
            throw new OrderPlacementException('Add at least one ticket or dish to the sale.');
        }

        return DB::transaction(function () use ($staff, $event, $sale, $items): array {
            $placed = $this->placement->placeOrder($event, [
                'customer_name' => $sale['customer_name'],
                'customer_phone' => $sale['customer_phone'],
                'email' => filled($sale['email'] ?? null) ? strtolower(trim((string) $sale['email'])) : null,
                'items' => $items,
                'waiver_accepted' => (bool) ($sale['waiver_accepted'] ?? false),
                'registration_answers' => (array) ($sale['registration_answers'] ?? []),
                'idempotency_key' => $sale['idempotency_key'] ?? null,
            ], null, $staff);

            if (! ($placed['success'] ?? false) || ! ($placed['order'] ?? null) instanceof Order) {
                throw new OrderPlacementException((string) ($placed['error'] ?? 'The sale could not be completed.'));
            }

            /** @var Order $order */
            $order = $placed['order'];
            $dueMinor = $order->balanceMinor();
            if ($dueMinor <= 0) {
                // A free sale, or the same sale submitted twice (idempotency key): nothing more to collect.
                return ['order' => $order, 'receipt' => null, 'change_minor' => 0];
            }

            $tenderedMinor = filled($sale['amount_tendered'] ?? null)
                ? Money::parse((string) $sale['amount_tendered'], (string) $order->currency)->minor()
                : $dueMinor;
            if ($tenderedMinor < $dueMinor) {
                throw new OrderPlacementException('Cash tendered is less than the total of '.Money::formatMinor($dueMinor, (string) $order->currency).'.');
            }

            $result = $this->ledger->recordReceipt($staff, [
                'order_id' => $order->id,
                'amount' => Money::ofMinor($dueMinor, (string) $order->currency)->toDecimalString(),
                'notes' => 'Walk-up POS sale.',
            ]);

            return [
                'order' => $result['order'] ?? $order->fresh(),
                'receipt' => $result['receipt'],
                'change_minor' => $tenderedMinor - $dueMinor,
            ];
        });
    }
}
