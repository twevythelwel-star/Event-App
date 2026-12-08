<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Event;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * The customer's in-progress order for one event, kept in their session between the ticket, food
 * and checkout steps. It holds choices only (ids and quantities); prices are always recomputed.
 * Each cart carries one idempotency key, so resubmitting checkout returns the same order.
 */
final class CheckoutCart
{
    public function __construct(private readonly Session $session) {}

    /**
     * The cart always has tiers, items and key; the setters below add the rest once the buyer gets that far.
     *
     * @return array{tiers: array<string, int>, items: array<string, array>, key: string, seats?: list<string>,
     *               discount_code?: string|null, packages?: list<array>, food?: array<string, mixed>}
     */
    public function get(Event $event): array
    {
        $cart = $this->session->get($this->sessionKey($event));

        if (! is_array($cart) || ! isset($cart['key'])) {
            $cart = ['tiers' => [], 'items' => [], 'key' => (string) Str::uuid()];
            $this->session->put($this->sessionKey($event), $cart);
        }

        return $cart;
    }

    public function exists(Event $event): bool
    {
        $cart = $this->session->get($this->sessionKey($event));

        return is_array($cart) && (($cart['tiers'] ?? []) !== [] || ($cart['items'] ?? []) !== [] || ($cart['packages'] ?? []) !== []);
    }

    /** @param array<string, int> $tiers */
    public function setTiers(Event $event, array $tiers): void
    {
        $cart = $this->get($event);
        $cart['tiers'] = array_filter(array_map('intval', $tiers), fn (int $qty) => $qty > 0);
        $this->session->put($this->sessionKey($event), $cart);
    }

    /**
     * The seats chosen for seated ticket types (held only when the order is placed).
     *
     * @param  list<string>  $seatIds
     */
    public function setSeats(Event $event, array $seatIds): void
    {
        $cart = $this->get($event);
        $cart['seats'] = array_values(array_unique(array_map('strval', $seatIds)));
        $this->session->put($this->sessionKey($event), $cart);
    }

    public function setDiscountCode(Event $event, ?string $code): void
    {
        $cart = $this->get($event);
        $cart['discount_code'] = $code;
        $this->session->put($this->sessionKey($event), $cart);
    }

    /** @param array<string, array> $items */
    public function setItems(Event $event, array $items): void
    {
        $cart = $this->get($event);
        $cart['items'] = array_filter($items, fn (array $entry) => (int) ($entry['quantity'] ?? 0) > 0);
        $this->session->put($this->sessionKey($event), $cart);
    }

    /**
     * Meal packages, one entry per differently customised package: menu_item_id, quantity, selection
     * (substitutions, choices, add_ons) and instructions.
     *
     * @param  list<array>  $packages
     */
    public function setPackages(Event $event, array $packages): void
    {
        $cart = $this->get($event);
        $cart['packages'] = array_values(array_filter($packages, fn (array $entry) => (int) ($entry['quantity'] ?? 0) > 0));
        $this->session->put($this->sessionKey($event), $cart);
    }

    /** How the food is collected: method (pickup or delivery), pickup_window, delivery_location. */
    public function setFood(Event $event, array $food): void
    {
        $cart = $this->get($event);
        $cart['food'] = $food;
        $this->session->put($this->sessionKey($event), $cart);
    }

    public function clear(Event $event): void
    {
        $this->session->forget($this->sessionKey($event));
    }

    private function sessionKey(Event $event): string
    {
        return 'checkout.'.$event->id;
    }
}
