<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Event;
use App\Models\MenuItem;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Inventory\IngredientStockService;
use App\Services\Menu\MealPackage;
use App\Services\OrderPlacementException;
use App\Services\PriceCalculationService;
use App\Support\Money;
use Illuminate\Support\Str;

/**
 * Food lines for an order: each dish or meal package is checked against its availability and the host's
 * per-customer limit, reserved from stock (and its ingredients), priced exactly and frozen as an order line.
 * Runs inside the order transaction, with the menu item row locked.
 */
final class FoodLineReserver
{
    /**
     * The lines for one ordered dish or package.
     *
     * @param  array<string, mixed>  $entry  the order request's line
     * @param  list<array<string, mixed>>  $linesSoFar  lines already in this order, for the per-customer limit
     * @return list<array<string, mixed>>
     */
    public function reserve(MenuItem $menuItem, int $quantity, array $entry, Event $event, ?User $authUser, string $currency, array $linesSoFar): array
    {
        if (! $menuItem->isAvailableAt()) {
            throw new OrderPlacementException("'{$menuItem->name}' is not available to order right now.");
        }
        $this->assertWithinCustomerLimit($menuItem, $quantity, $event, $authUser, $linesSoFar);

        if ($menuItem->isPackage()) {
            // A package line carries the price; its parts follow as component lines priced at zero, each
            // reserving its own stock, so they are prepared and handed over like single items.
            if ($menuItem->available_stock !== null) {
                if ($menuItem->available_stock < $quantity) {
                    throw new OrderPlacementException("Only {$menuItem->available_stock} '{$menuItem->name}' left.");
                }
                $menuItem->decrement('available_stock', $quantity);
            }

            return $this->packageLines($menuItem, $quantity, (array) ($entry['package'] ?? []), $currency, $event, $entry['special_instructions'] ?? null);
        }

        // Stock limit check
        if ($menuItem->available_stock !== null) {
            if ($menuItem->available_stock < $quantity) {
                throw new OrderPlacementException("Insufficient stock for '{$menuItem->name}'. Available: {$menuItem->available_stock}, Requested: {$quantity}.");
            }
            // Decrement inventory atomically
            $menuItem->decrement('available_stock', $quantity);
        }
        app(IngredientStockService::class)->consumeForUnits($menuItem, $quantity);

        // Authoritative Price Calculation in exact minor units
        $selectedChoices = $entry['selected_choices'] ?? [];
        // Passed through as given (text or number) and parsed exactly; never cast to float.
        $customDonationAmount = $entry['custom_donation_amount'] ?? null;
        $portionSize = $entry['portion_size'] ?? null;

        $priceResult = PriceCalculationService::calculateItemPrice(
            $menuItem,
            $currency,
            $selectedChoices,
            $customDonationAmount,
            $portionSize
        );

        // "Leave out" ingredient requests, checked against the dish's own ingredient list.
        $removals = self::removedIngredients($menuItem, $entry['removed_ingredients'] ?? null);
        $optionsSummary = $priceResult['selected_options_summary'];
        foreach ($removals as $removed) {
            $optionsSummary[] = 'No '.$removed;
        }
        // Choices and removals are frozen with the line so a later modification can re-price it.
        $customizations = array_filter([
            'removed_ingredients' => $removals !== [] ? $removals : null,
            'selected_choices' => is_array($selectedChoices) && $selectedChoices !== [] ? $selectedChoices : null,
        ]);

        // Prepare historical immutable snapshot
        return [[
            'id' => (string) Str::uuid(),
            'menu_item_id' => $menuItem->id,
            'name' => $menuItem->name, // Frozen snapshot of name
            'category' => $menuItem->category, // Frozen snapshot of category
            'pricing_type' => $menuItem->pricing_type,
            'base_price' => Money::ofMinor($priceResult['base_price_minor'], $currency)->toDecimalString(), // Frozen snapshot of base price
            'selected_options_summary' => $optionsSummary, // Frozen options
            'customizations' => $customizations !== [] ? $customizations : null,
            'options_minor' => $priceResult['options_extra_minor'],
            'custom_donation_amount' => $menuItem->pricing_type === 'custom_amount'
                ? Money::ofMinor($priceResult['final_price_minor'], $currency)->toDecimalString()
                : null,
            'unit_price_minor' => $priceResult['final_price_minor'], // Frozen snapshot, exact
            'currency' => $currency,
            'quantity' => $quantity,
            'collected_quantity' => 0,
            'special_instructions' => $entry['special_instructions'] ?? null,
            'vendor_assignment' => $menuItem->vendor_assignment, // Frozen snapshot of vendor assignment
            'handover_status' => 'pending',
            'line_type' => OrderItem::ITEM,
        ]];
    }

    /**
     * Food lines for one meal package: the package line (it carries the whole price) and a zero-priced component
     * line per part, each reserving that item's stock.
     *
     * @param  array<string, mixed>  $selection  request input: the buyer's choices for the package
     * @return list<array<string, mixed>>
     */
    public function packageLines(MenuItem $package, int $quantity, array $selection, string $currency, Event $event, ?string $instructions): array
    {
        $menu = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')->get()->keyBy('id');
        $priced = MealPackage::price($package, $selection, $currency, $menu);
        $headerId = (string) Str::uuid();
        $lines = [[
            'id' => $headerId,
            'menu_item_id' => $package->id,
            'name' => $package->name,
            'category' => $package->category,
            'pricing_type' => 'package',
            'base_price' => Money::ofMinor($priced['base_minor'], $currency)->toDecimalString(),
            'selected_options_summary' => $priced['summary'],
            'options_minor' => $priced['extras_minor'],
            'custom_donation_amount' => null,
            'unit_price_minor' => $priced['unit_minor'],
            'currency' => $currency,
            'quantity' => $quantity,
            'collected_quantity' => 0,
            'special_instructions' => $instructions !== null ? (trim($instructions) ?: null) : null,
            'vendor_assignment' => $package->vendor_assignment,
            'handover_status' => 'pending',
            'line_type' => OrderItem::PACKAGE,
        ]];

        // Parts reserve stock together: the same item may appear twice (an included side and an extra portion).
        $needed = [];
        foreach ($priced['parts'] as $part) {
            $needed[$part['item']->id] = ($needed[$part['item']->id] ?? 0) + $part['quantity'] * $quantity;
        }
        foreach ($needed as $itemId => $units) {
            $locked = MenuItem::withoutGlobalScopes()->whereKey($itemId)->lockForUpdate()->first();
            if ($locked && $locked->available_stock !== null) {
                if ($locked->available_stock < $units) {
                    throw new OrderPlacementException("Not enough {$locked->name} left for this many '{$package->name}'. Available: {$locked->available_stock}.");
                }
                $locked->decrement('available_stock', $units);
            }
            if ($locked) {
                app(IngredientStockService::class)->consumeForUnits($locked, $units);
            }
        }

        foreach ($priced['parts'] as $part) {
            $lines[] = [
                'id' => (string) Str::uuid(),
                'menu_item_id' => $part['item']->id,
                'name' => $part['label'],
                'category' => $part['item']->category,
                'pricing_type' => 'fixed',
                'base_price' => '0.00',
                'selected_options_summary' => [$package->name],
                'options_minor' => 0,
                'custom_donation_amount' => null,
                'unit_price_minor' => 0,
                'currency' => $currency,
                'quantity' => $part['quantity'] * $quantity,
                'collected_quantity' => 0,
                'special_instructions' => null,
                'vendor_assignment' => $part['item']->vendor_assignment,
                'handover_status' => 'pending',
                'line_type' => OrderItem::COMPONENT,
                'package_line_id' => $headerId,
            ];
        }

        return $lines;
    }

    /**
     * The host's per-customer limit for an item: what this order adds to what the customer already ordered at this
     * event (orders not cancelled or refunded) must stay within it.
     *
     * @param  list<array<string, mixed>>  $linesSoFar
     */
    public function assertWithinCustomerLimit(MenuItem $item, int $quantity, Event $event, ?User $user, array $linesSoFar): void
    {
        $limit = (int) ($item->max_per_order ?? 0);
        if ($limit <= 0) {
            return;
        }
        // Plain arrays: this service also runs under the legacy test runner, which has no collection helpers.
        $inThisOrder = array_sum(array_map(fn ($line) => (int) $line['quantity'], array_filter($linesSoFar,
            fn ($line) => ($line['menu_item_id'] ?? null) === $item->id && ($line['line_type'] ?? OrderItem::ITEM) !== OrderItem::COMPONENT)));
        $before = 0;
        if ($user) {
            $before = (int) OrderItem::query()->where('menu_item_id', $item->id)->where('line_type', '!=', OrderItem::COMPONENT)
                ->whereHas('order', fn ($q) => $q->withoutGlobalScopes()->where('event_id', $event->id)->where('user_id', $user->id)
                    ->whereNotIn('status', ['cancelled', 'refunded']))
                ->sum('quantity');
        }
        if ($before + $inThisOrder + $quantity > $limit) {
            $left = max(0, $limit - $before - $inThisOrder);
            throw new OrderPlacementException("'{$item->name}' is limited to {$limit} per customer".($before > 0 ? "; you can add {$left} more" : '').'.');
        }
    }

    /**
     * Ingredient removals the customer asked for on one dish, returned as the dish's own ingredient
     * names (canonical casing). Anything not on the ingredient list is refused rather than silently
     * dropped, so the kitchen never gets a request it can't act on.
     *
     * @return list<string>
     */
    public static function removedIngredients(MenuItem $item, mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }
        $known = $item->ingredientList();
        if ($known === []) {
            if (array_filter($raw, fn ($v) => trim((string) $v) !== '') !== []) {
                throw new OrderPlacementException("'{$item->name}' has no ingredient list, so ingredients can't be left out. Use special instructions instead.");
            }

            return [];
        }
        $byLower = [];
        foreach ($known as $ingredient) {
            $byLower[mb_strtolower($ingredient)] = $ingredient;
        }
        $out = [];
        foreach ($raw as $requested) {
            $name = trim((string) $requested);
            if ($name === '') {
                continue;
            }
            $canonical = $byLower[mb_strtolower($name)] ?? null;
            if ($canonical === null) {
                throw new OrderPlacementException("'{$name}' isn't an ingredient of '{$item->name}'.");
            }
            $out[] = $canonical;
        }

        return array_values(array_unique($out));
    }
}
