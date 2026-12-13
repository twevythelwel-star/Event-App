<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\Event;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderItem;
use App\Models\OrderModification;
use App\Models\PickupWindow;
use App\Models\User;
use App\Services\Checkout\DiscountService;
use App\Services\Events\EventPurchaseEligibility;
use App\Services\Events\EventSchedule;
use App\Services\Pricing\ChargeCalculator;
use App\Services\Pricing\OrderTotals;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Customer changes to a placed order before the host's modification cutoff
 * (events.food_order_modification_deadline_hours before the food's pickup window or the event
 * start, default 24h).
 *
 * Phase 1 scope: the simple food lines (single dishes) can be re-quantified, re-optioned and have
 * ingredients left out; the pickup window and order-level dietary flags can change. Ticket lines and
 * meal-package lines are left exactly as ordered — packages are refused rather than half-repriced.
 * Every change re-prices the whole order with the same charge rules checkout used and writes an
 * order_modifications row with the before/after totals.
 */
class OrderModificationService
{
    /** Order states whose contents may still change. */
    private const MODIFIABLE_ORDER_STATUSES = ['awaiting_payment', 'payment_submitted', 'under_verification', 'partially_paid', 'paid'];

    /** Fulfillment states before the kitchen has started on the food. */
    private const MODIFIABLE_FULFILLMENT = ['unprepared', 'accepted'];

    public function __construct(
        private readonly PickupWindowService $pickupWindows = new PickupWindowService,
    ) {}

    /**
     * Whether this order can still be modified, and if not, why. Used by the status endpoint and
     * enforced again inside the modification transaction.
     *
     * @return array{allowed: bool, reason: ?string, deadline: ?string}
     */
    public function modificationInfo(Order $order, ?Carbon $now = null): array
    {
        $now ??= now();
        $deadline = $this->modificationDeadline($order);

        if (! in_array((string) $order->status, self::MODIFIABLE_ORDER_STATUSES, true)) {
            return ['allowed' => false, 'reason' => "A {$order->status} order can no longer be modified.", 'deadline' => $deadline?->toIso8601String()];
        }
        if (! in_array((string) $order->fulfillment_status, self::MODIFIABLE_FULFILLMENT, true)) {
            return ['allowed' => false, 'reason' => 'The kitchen has already started on this order.', 'deadline' => $deadline?->toIso8601String()];
        }
        $started = $order->items->contains(fn (OrderItem $item) => in_array((string) $item->preparation_status, ['preparing', 'ready', 'collected'], true)
            || (int) $item->collected_quantity > 0);
        if ($started) {
            return ['allowed' => false, 'reason' => 'Part of this order is already being prepared or collected.', 'deadline' => $deadline?->toIso8601String()];
        }
        if ($order->items->contains(fn (OrderItem $item) => $item->line_type === OrderItem::PACKAGE)) {
            return ['allowed' => false, 'reason' => "Meal packages can't be changed online. Contact the organizer about order {$order->order_number}.", 'deadline' => $deadline?->toIso8601String()];
        }
        if ($deadline === null) {
            return ['allowed' => false, 'reason' => 'This event has no schedule to check a modification deadline against.', 'deadline' => null];
        }
        if ($now->greaterThanOrEqualTo($deadline)) {
            return ['allowed' => false, 'reason' => 'The modification deadline for this order has passed ('.$deadline->copy()->setTimezone($this->eventTimezone($order))->format('M j, g:i A').').', 'deadline' => $deadline->toIso8601String()];
        }

        return ['allowed' => true, 'reason' => null, 'deadline' => $deadline->toIso8601String()];
    }

    /**
     * Apply a customer modification inside one transaction: stock deltas, re-priced lines, new totals,
     * an order_modifications audit row.
     *
     * @param  array{items?: list<array>, pickup_window?: ?string, dietary_requirements?: ?array, reason?: ?string}  $data
     */
    public function modify(User $user, Order $order, array $data): Order
    {
        $event = Event::withoutGlobalScopes()->findOrFail($order->event_id);
        // Changing an order adds or reprices items: not once the event is cancelled or over (decision 0014).
        EventPurchaseEligibility::ensureOpen($event);

        return DB::transaction(function () use ($user, $order, $event, $data) {
            $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing(['items', 'event']);

            $info = $this->modificationInfo($locked);
            if (! $info['allowed']) {
                throw new OrderPlacementException($info['reason']);
            }

            $changes = [];
            if (array_key_exists('items', $data)) {
                $this->applyItemChanges($locked, $event, (array) $data['items'], $changes, $user);
            }

            if (array_key_exists('pickup_window', $data)) {
                $this->applyPickupWindowChange($locked, $event, $data['pickup_window'], $changes);
            }

            if (array_key_exists('dietary_requirements', $data)) {
                $tags = $this->dietaryTags($data['dietary_requirements']);
                $before = (array) ($locked->dietary_requirements ?? []);
                if ($tags !== $before) {
                    $changes[] = ['field' => 'dietary_requirements', 'from' => $before, 'to' => $tags];
                    $locked->dietary_requirements = $tags === [] ? null : $tags;
                }
            }

            if ($changes === []) {
                throw new OrderPlacementException('Nothing changed — update a quantity, option or pickup time first.');
            }

            // Re-price the whole order with the same charge rules checkout used.
            [$subtotalBefore, $totalBefore] = [(int) $locked->subtotal_minor, (int) $locked->total_minor];
            $this->reprice($locked, $event);
            if (in_array((string) $locked->status, ['paid', 'confirmed', 'partially_refunded'], true)
                && (int) $locked->total_minor > (int) $locked->amount_paid_minor) {
                throw new OrderPlacementException('A paid order cannot be modified to increase the balance owed. Place a separate order for additional items.');
            }
            $locked->save();

            OrderModification::create([
                'organizer_id' => $locked->organizer_id,
                'order_id' => $locked->id,
                'user_id' => $user->id,
                'kind' => 'customer',
                'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
                'changes' => $changes,
                'subtotal_before_minor' => $subtotalBefore,
                'total_before_minor' => $totalBefore,
                'subtotal_after_minor' => (int) $locked->subtotal_minor,
                'total_after_minor' => (int) $locked->total_minor,
                'currency' => $locked->currency,
            ]);

            return $locked->fresh(['items', 'charges', 'event']);
        });
    }

    /**
     * The instant modifications close: the host's deadline hours before the food's pickup window
     * (or, without windows, before the event starts). Null when no reference time exists.
     */
    public function modificationDeadline(Order $order): ?Carbon
    {
        $event = $order->event ?? Event::withoutGlobalScopes()->find($order->event_id);
        if (! $event) {
            return null;
        }
        $hours = (int) ($event->food_order_modification_deadline_hours ?? 24);

        $reference = $this->foodReferenceInstant($order, $event);

        return $reference?->copy()->subHours($hours);
    }

    /**
     * When the food is due: the booked pickup window's start on the event date, else the event start,
     * else food service opening on the event date.
     */
    private function foodReferenceInstant(Order $order, Event $event): ?Carbon
    {
        // The booked slot, by id or by the legacy key.
        $window = $order->pickup_window_id
            ? PickupWindow::withoutGlobalScopes()->find($order->pickup_window_id)
            : null;
        if (! $window && $order->pickup_window) {
            $configured = collect($event->pickupWindows())->first(
                fn (array $w) => EventSchedule::windowKey($w) === $order->pickup_window
            );
            if (is_array($configured)) {
                $window = new PickupWindow([
                    'event_id' => $event->id,
                    'key' => $order->pickup_window,
                    'start_time' => $configured['start'],
                    'end_time' => $configured['end'],
                ]);
            }
        }
        if ($window instanceof PickupWindow) {
            $at = $this->pickupWindows->windowStartAt($window, $event);
            if ($at) {
                return $at;
            }
        }

        if ($event->starts_at) {
            return Carbon::instance($event->starts_at);
        }
        $date = substr((string) ($event->event_date_iso ?: ''), 0, 10);
        $time = $event->food_service_start_time ?: $event->start_time;
        if ($date !== '' && $time) {
            try {
                return Carbon::createFromFormat('Y-m-d H:i', "{$date} {$time}", $this->eventTimezone($event));
            } catch (\Throwable) {
            }
        }

        return null;
    }

    private function eventTimezone(Event|Order $model): string
    {
        $event = $model instanceof Event ? $model : $model->event;

        return (string) ($event?->timezone ?: config('app.timezone'));
    }

    /**
     * Replace the order's simple food lines with the submitted set. The submission is the complete
     * new set of single-dish lines: lines left out are removed, new dishes can be added, kept lines
     * are re-priced. Ticket and package lines are never touched. Stock is reconciled per menu item
     * at the end (wanted total minus what the order held before).
     *
     * @param  list<array>  $entries
     * @param  list<array>  $changes
     */
    private function applyItemChanges(Order $order, Event $event, array $entries, array &$changes, User $user): void
    {
        $order->loadMissing('items');
        $lines = $order->items->where('line_type', OrderItem::ITEM)->whereNotNull('menu_item_id')->values();
        $byId = $lines->keyBy('id');

        // What the order reserved per dish before this change (all simple food lines).
        $reservedBefore = $lines->groupBy('menu_item_id')
            ->map(fn ($group) => (int) $group->sum('quantity'))
            ->all();

        $wanted = [];       // menu_item_id => total quantity wanted on this order
        $submittedIds = []; // order_item ids kept or created
        $seenLineIds = [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $lineId = (string) ($entry['order_item_id'] ?? '');
            if ($lineId !== '') {
                if (isset($seenLineIds[$lineId])) {
                    throw new OrderPlacementException('The same dish was submitted twice.');
                }
                $seenLineIds[$lineId] = true;
            }
            $line = $lineId !== '' ? $byId->get($lineId) : null;
            if ($lineId !== '' && ! $line) {
                throw new OrderPlacementException("One of the dishes in your modification isn't on this order.");
            }
            // A line without an id adds a new dish; it must name a menu item of this event.
            $menuItemId = $line ? (string) $line->menu_item_id : (string) ($entry['menu_item_id'] ?? '');
            if ($menuItemId === '') {
                throw new OrderPlacementException('Each change needs the dish it applies to.');
            }

            $menuItem = MenuItem::withoutGlobalScopes()
                ->where('id', $menuItemId)->where('event_id', $event->id)->where('is_active', true)
                ->lockForUpdate()->first();
            if (! $menuItem || $menuItem->isPackage()) {
                throw new OrderPlacementException("That dish isn't available for this event anymore.");
            }
            if (! $menuItem->isAvailableAt()) {
                throw new OrderPlacementException("'{$menuItem->name}' is not available to order right now.");
            }

            $quantity = (int) ($entry['quantity'] ?? 0);
            if ($quantity < 0 || $quantity > 20) {
                throw new OrderPlacementException("Invalid quantity {$quantity} for '{$menuItem->name}'.");
            }

            // Choices and the custom amount are kept from the stored line when the change doesn't resend them.
            $customizations = (array) ($line->customizations ?? []);
            $choices = array_key_exists('selected_choices', $entry)
                ? (array) $entry['selected_choices']
                : (array) ($customizations['selected_choices'] ?? []);
            $customAmount = array_key_exists('custom_donation_amount', $entry)
                ? $entry['custom_donation_amount']
                : $line?->custom_donation_amount;

            $this->assertWithinCustomerLimitForModification($menuItem, $quantity, $order, $user, $wanted);

            $price = PriceCalculationService::calculateItemPrice(
                $menuItem,
                (string) $order->currency,
                $choices,
                $customAmount,
            );
            $removals = OrderPlacementService::removedIngredients(
                $menuItem,
                array_key_exists('removed_ingredients', $entry)
                    ? $entry['removed_ingredients']
                    : ($customizations['removed_ingredients'] ?? null)
            );
            $instructions = array_key_exists('special_instructions', $entry)
                ? (trim((string) $entry['special_instructions']) ?: null)
                : $line?->special_instructions;

            $wanted[$menuItem->id] = ($wanted[$menuItem->id] ?? 0) + $quantity;

            if ($quantity === 0) {
                if ($line) {
                    $changes[] = ['item' => $line->name, 'from' => (int) $line->quantity, 'to' => 0, 'removed' => true];
                    $submittedIds[] = $line->id; // marked handled; deleted below with the other unsubmitted? no—delete now
                    $line->delete();
                }

                continue;
            }

            $summary = $price['selected_options_summary'];
            foreach ($removals as $removed) {
                $summary[] = 'No '.$removed;
            }
            $newCustomizations = array_filter([
                'removed_ingredients' => $removals !== [] ? $removals : null,
                'selected_choices' => $choices !== [] ? $choices : null,
            ]);

            $attributes = [
                'menu_item_id' => $menuItem->id,
                'name' => $menuItem->name,
                'category' => $menuItem->category,
                'pricing_type' => $menuItem->pricing_type,
                'base_price' => Money::ofMinor($price['base_price_minor'], (string) $order->currency)->toDecimalString(),
                'selected_options_summary' => $summary,
                'options_minor' => $price['options_extra_minor'],
                'custom_donation_amount' => $menuItem->pricing_type === 'custom_amount'
                    ? Money::ofMinor($price['final_price_minor'], (string) $order->currency)->toDecimalString()
                    : null,
                'unit_price_minor' => $price['final_price_minor'],
                'quantity' => $quantity,
                'special_instructions' => $instructions,
                'customizations' => $newCustomizations !== [] ? $newCustomizations : null,
                'vendor_assignment' => $menuItem->vendor_assignment,
                'preparation_status' => 'pending',
                'prep_minutes' => $menuItem->prep_minutes,
            ];

            if ($line) {
                $beforeQty = (int) $line->quantity;
                $beforeUnit = (int) $line->unit_price_minor;
                $line->fill($attributes)->save();
                $changes[] = ['item' => $menuItem->name, 'from' => $beforeQty, 'to' => $quantity,
                    'unit_before_minor' => $beforeUnit, 'unit_after_minor' => (int) $line->unit_price_minor];
                $submittedIds[] = $line->id;
            } else {
                $newLine = new OrderItem($attributes + [
                    'order_id' => $order->id,
                    'currency' => $order->currency,
                    'collected_quantity' => 0,
                    'handover_status' => 'pending',
                    'line_type' => OrderItem::ITEM,
                ]);
                $newLine->save();
                $changes[] = ['item' => $menuItem->name, 'from' => 0, 'to' => $quantity, 'added' => true];
            }
        }

        // Simple food lines the customer left out of the submission are removed.
        foreach ($lines as $line) {
            if (! in_array($line->id, $submittedIds, true) && $line->exists) {
                $changes[] = ['item' => $line->name, 'from' => (int) $line->quantity, 'to' => 0, 'removed' => true];
                $line->delete();
            }
        }

        // The order must still contain something.
        $remaining = OrderItem::where('order_id', $order->id)->count();
        if ($remaining === 0) {
            throw new OrderPlacementException('An order must keep at least one item.');
        }

        $this->reconcileStock($reservedBefore, $wanted);
    }

    /**
     * The host's per-customer limit for an item on a modified order: the customer's other live orders
     * at the event plus what this submission already asks for.
     *
     * @param  array<string, int>  $wantedSoFar  menu_item_id => quantity submitted so far
     */
    private function assertWithinCustomerLimitForModification(MenuItem $item, int $quantity, Order $order, User $user, array $wantedSoFar): void
    {
        $limit = (int) ($item->max_per_order ?? 0);
        if ($limit <= 0) {
            return;
        }
        $inThisOrder = ($wantedSoFar[$item->id] ?? 0) + $quantity;
        $before = (int) OrderItem::query()
            ->where('menu_item_id', $item->id)
            ->where('line_type', '!=', OrderItem::COMPONENT)
            ->whereHas('order', fn ($q) => $q->withoutGlobalScopes()->where('event_id', $order->event_id)
                ->where('user_id', $user->id)->where('id', '!=', $order->id)
                ->whereNotIn('status', ['cancelled', 'refunded']))
            ->sum('quantity');
        if ($before + $inThisOrder > $limit) {
            $left = max(0, $limit - $before - ($wantedSoFar[$item->id] ?? 0));
            throw new OrderPlacementException("'{$item->name}' is limited to {$limit} per customer".($before > 0 ? "; you can add {$left} more" : '').'.');
        }
    }

    /**
     * Move reserved stock to match the new quantities: per menu item, wanted total minus what the
     * order held before this change. Positive deltas check stock first; negative deltas return it.
     *
     * @param  array<string, int>  $reservedBefore  menu_item_id => quantity held before
     * @param  array<string, int>  $wanted  menu_item_id => quantity wanted after
     */
    private function reconcileStock(array $reservedBefore, array $wanted): void
    {
        $deltas = [];
        foreach ($wanted as $menuItemId => $qty) {
            $deltas[$menuItemId] = $qty - (int) ($reservedBefore[$menuItemId] ?? 0);
        }
        foreach ($reservedBefore as $menuItemId => $qty) {
            if (! array_key_exists($menuItemId, $wanted)) {
                $deltas[$menuItemId] = -$qty; // removed entirely: return the reservation
            }
        }

        foreach ($deltas as $menuItemId => $delta) {
            if ($delta === 0) {
                continue;
            }
            $item = MenuItem::withoutGlobalScopes()->whereKey($menuItemId)->lockForUpdate()->first();
            if (! $item || $item->available_stock === null) {
                continue; // uncapped items need no stock bookkeeping
            }
            if ($delta > 0) {
                if ((int) $item->available_stock < $delta) {
                    throw new OrderPlacementException("Not enough {$item->name} left for that change.");
                }
                $item->decrement('available_stock', $delta);
            } else {
                $item->increment('available_stock', -$delta);
            }
        }
    }

    /**
     * Move the order to another pickup window, re-checking the slot exists and has capacity.
     */
    private function applyPickupWindowChange(Order $order, Event $event, mixed $key, array &$changes): void
    {
        $key = trim((string) ($key ?? ''));
        $hasFood = $order->items->contains(fn (OrderItem $item) => $item->menu_item_id !== null && $item->line_type !== OrderItem::COMPONENT);
        if (! $hasFood) {
            throw new OrderPlacementException('This order has no food to pick up.');
        }

        if ($key === '') {
            if ($order->pickup_window !== null) {
                $changes[] = ['field' => 'pickup_window', 'from' => $order->pickup_window, 'to' => null];
                $order->pickup_window = null;
                $order->pickup_window_id = null;
            }

            return;
        }

        $configured = collect($event->pickupWindows())->first(
            fn (array $w) => EventSchedule::windowKey($w) === $key
        );
        if (! $configured) {
            throw new OrderPlacementException('Choose one of the pickup times offered for this event.');
        }
        $slot = $this->pickupWindows->windowFor($event, $key);
        if (! $slot) {
            throw new OrderPlacementException('That pickup time is no longer available.');
        }
        $taken = $this->pickupWindows->ordersPlaced($slot, $order->id);
        if ($slot->max_orders && $taken >= $slot->max_orders) {
            throw new OrderPlacementException("The {$slot->start_time}–{$slot->end_time} pickup time is full. Choose another.");
        }

        if ($order->pickup_window !== $key || $order->pickup_window_id !== $slot->id) {
            $changes[] = ['field' => 'pickup_window', 'from' => $order->pickup_window, 'to' => $key];
            $order->pickup_window = $key;
            $order->pickup_window_id = $slot->id;
        }
    }

    /** @return list<string> validated dietary tags */
    private function dietaryTags(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $valid = array_keys(MenuItem::DIETARY_TAGS);

        return array_values(array_unique(array_filter(array_map(
            fn ($tag) => strtolower(trim((string) $tag)), $raw
        ), fn (string $tag) => in_array($tag, $valid, true))));
    }

    /**
     * Rebuild the order's priced lines and charge rows from its current items, then fill the totals
     * columns. Discount codes are re-priced from their current rule but never re-redeemed.
     */
    private function reprice(Order $order, Event $event): void
    {
        // Reload: applyItemChanges may have created, updated or deleted lines on the loaded relation.
        $order->load('items');
        $lines = [];
        foreach ($order->items as $item) {
            if ($item->line_type === OrderItem::COMPONENT) {
                continue; // priced inside its package line
            }
            $lines[] = [
                'kind' => $item->ticket_tier_id ? 'ticket' : 'food',
                'tier_id' => $item->ticket_tier_id,
                'id' => $item->id,
                'quantity' => (int) $item->quantity,
                'line_total_minor' => (int) $item->unit_price_minor * (int) $item->quantity,
            ];
        }

        $extraDiscounts = [];
        $code = null;
        if ($order->discount_code_id) {
            $code = DiscountCode::find($order->discount_code_id);
            if ($code && $code->is_active) {
                $extraDiscounts[] = DiscountService::chargeLine($code, $lines, (string) $order->currency);
            }
        }

        $totals = OrderTotals::from(
            (string) $order->currency,
            $lines,
            (new ChargeCalculator)->charges($event, $lines, (string) $order->currency, $extraDiscounts),
        );

        // The frozen charge lines are rebuilt to match the new totals; the modification row keeps
        // the before/after figures for audit.
        $order->charges()->delete();
        foreach ($totals->charges as $charge) {
            OrderCharge::create($charge + ['order_id' => $order->id]);
        }
        if ($code) {
            $saving = (int) collect($totals->charges)->where('kind', 'discount')->where('label', "Code {$code->code}")->sum('amount_minor');
            DiscountRedemption::where('order_id', $order->id)->update(['amount_minor' => $saving]);
        }

        foreach ($totals->orderAttributes() as $key => $value) {
            $order->{$key} = $value;
        }
        // Major-unit mirrors follow via the model's minor-unit sync on save.
    }
}
