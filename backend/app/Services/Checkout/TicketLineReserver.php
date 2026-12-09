<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Event;
use App\Models\MenuItem;
use App\Models\OrderItem;
use App\Services\Inventory\IngredientStockService;
use App\Services\OrderPlacementException;
use App\Support\Money;
use Illuminate\Support\Str;

/**
 * Ticket lines for an order: checks a ticket type is on sale to this buyer, reserves the tickets from its stock and
 * prices them, with any food the ticket includes. Runs inside the order transaction with the event row locked.
 */
final class TicketLineReserver
{
    /** @param  array<int, mixed>  $ticketTiers */
    public function isTicketTierItemId(string $itemId, array $ticketTiers): bool
    {
        foreach ($ticketTiers as $tier) {
            if (isset($tier['id']) && (string) $tier['id'] === $itemId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reserves tickets of one type and prices them: price steps by tickets sold (ticket by ticket across a step),
     * early-bird and group prices (TicketPricing), within the type's stock and release schedule and never into
     * tickets other buyers hold (TicketInventory). Food a bundle includes is reserved as zero-priced parts of the
     * ticket line, prepared and handed over like any dish. Called with the event row locked.
     *
     * @param  array<string, int>  $soldByTier
     * @param  array<int, mixed>  $ticketTiers  the event's tiers; the reserved stock is taken off them
     * @return list<array<string, mixed>> order lines
     */
    public function reserve(
        string $itemId,
        int $quantity,
        string $currency,
        array &$ticketTiers,
        bool &$ticketTiersModified,
        ?Event $event = null,
        ?int $userId = null,
        array &$soldByTier = [],
    ): array {
        // Match against host-configured ticket_tiers first
        foreach ($ticketTiers as $idx => $tier) {
            if (isset($tier['id']) && (string) $tier['id'] === $itemId) {
                $name = (string) ($tier['name'] ?? 'Admission Ticket');
                // The tier's own sale dates, inside the event's ticket sales period.
                $window = TicketTierCatalog::saleWindow(TicketTierCatalog::withEventSaleWindow($tier, $event));
                if ($window !== 'open') {
                    throw new OrderPlacementException($window === 'ended'
                        ? "Sales for '{$name}' have ended."
                        : "'{$name}' is not on sale yet.");
                }
                $maxPerCustomer = TicketTierCatalog::maxPerOrder($tier);
                if ($maxPerCustomer > 0 && $quantity > $maxPerCustomer) {
                    throw new OrderPlacementException("Maximum {$maxPerCustomer} '{$name}' tickets allowed per order.");
                }
                $minPerOrder = TicketTierCatalog::minPerOrder($tier);
                if ($quantity < $minPerOrder) {
                    throw new OrderPlacementException("Minimum {$minPerOrder} '{$name}' tickets required per order.");
                }
                if (($tier['isActive'] ?? true) === false || ($tier['visibility'] ?? 'public') !== 'public') {
                    throw new OrderPlacementException("'{$name}' is not available for public purchase.");
                }

                // Stock first, then the release schedule and other buyers' holds (the buyer's own holds are theirs).
                $sold = (int) ($soldByTier[$itemId] ?? 0);
                $availKey = TicketTierCatalog::availabilityKey($tier);
                if ($availKey !== null && (int) $tier[$availKey] < $quantity) {
                    throw new OrderPlacementException("Insufficient ticket inventory for '{$name}'. Available: {$tier[$availKey]}, Requested: {$quantity}.");
                }
                if ($event) {
                    $free = TicketInventory::availableFor($event, $tier, $userId, $soldByTier);
                    if ($free !== null && $free < $quantity) {
                        throw new OrderPlacementException($free === 0
                            ? "'{$name}' is sold out right now.".(TicketPricing::nextRelease($tier) ? ' More are released later.' : '')
                            : "Only {$free} '{$name}' can be bought right now.");
                    }
                }
                if ($availKey !== null) {
                    $ticketTiers[$idx][$availKey] = (int) $tier[$availKey] - $quantity;
                    $ticketTiersModified = true;
                }

                // Only the host's own prices in the order currency; never a guessed or converted one.
                $priced = TicketPricing::lines($tier, $currency, $event, $quantity, $sold);
                if ($priced === []) {
                    throw new OrderPlacementException("'{$name}' has no {$currency} price set by the organizer, so it can't be sold yet.");
                }
                $soldByTier[$itemId] = $sold + $quantity;

                $lines = [];
                foreach ($priced as $part) {
                    $lines[] = [
                        'id' => (string) Str::uuid(),
                        'menu_item_id' => null,
                        'ticket_tier_id' => $itemId,
                        'name' => $name,
                        'category' => 'Tickets',
                        'pricing_type' => 'fixed',
                        'base_price' => Money::ofMinor($part['unit_price_minor'], $currency)->toDecimalString(),
                        'selected_options_summary' => array_filter(['Digital Admission Pass', $part['label'] ? ucfirst($part['label']) : null]),
                        'options_minor' => 0,
                        'custom_donation_amount' => null,
                        'unit_price_minor' => $part['unit_price_minor'],
                        'currency' => $currency,
                        'quantity' => $part['quantity'],
                        'collected_quantity' => 0,
                        'special_instructions' => null,
                        'handover_status' => 'pending',
                        'line_type' => OrderItem::TICKET,
                    ];
                }

                // A bundle: the food it includes, per ticket, reserved now and priced inside the ticket.
                foreach (TicketPricing::bundleItems($tier) as $included) {
                    $dish = MenuItem::withoutGlobalScopes()->where('id', $included['menu_item_id'])->where('event_id', $event?->id)
                        ->whereNull('deleted_at')->lockForUpdate()->first();
                    if (! $dish) {
                        throw new OrderPlacementException("Food included with '{$name}' is no longer available. Contact the host.");
                    }
                    $units = $included['quantity'] * $quantity;
                    if ($dish->available_stock !== null) {
                        if ((int) $dish->available_stock < $units) {
                            throw new OrderPlacementException("'{$name}' includes {$dish->name}, and only {$dish->available_stock} are left.");
                        }
                        $dish->available_stock = (int) $dish->available_stock - $units;
                        $dish->save();
                    }
                    app(IngredientStockService::class)->consumeForUnits($dish, $units);
                    $lines[] = [
                        'id' => (string) Str::uuid(), 'menu_item_id' => $dish->id, 'ticket_tier_id' => null, 'name' => $dish->name,
                        'category' => (string) ($dish->category ?: 'Food'), 'pricing_type' => 'fixed', 'base_price' => '0.00',
                        'selected_options_summary' => ["Included with {$name}"], 'options_minor' => 0, 'custom_donation_amount' => null,
                        'unit_price_minor' => 0, 'currency' => $currency, 'quantity' => $units, 'collected_quantity' => 0,
                        'special_instructions' => null, 'handover_status' => 'pending', 'line_type' => OrderItem::COMPONENT,
                        'package_line_id' => $lines[0]['id'],
                    ];
                }

                return $lines;
            }
        }

        throw new OrderPlacementException("Ticket type '{$itemId}' is not on sale for this event.");
    }
}
