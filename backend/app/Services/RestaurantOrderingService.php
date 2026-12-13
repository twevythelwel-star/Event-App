<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RestaurantMenuItem;
use App\Models\RestaurantProfile;
use App\Models\User;
use App\Payments\PaymentMethods;
use App\Services\Checkout\InitialPaymentState;
use App\Services\Checkout\OrderNumbers;
use App\Services\Notifications\NotificationService;
use App\Services\Pricing\OrderTotals;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Places an order against a restaurant's standing menu — no event, no tickets, no seating.
 * Mirrors OrderPlacementService's guarantees (guest checkout, idempotency, exact minor-unit
 * totals, organizer payment policy, post-commit notifications) but prices only restaurant
 * menu lines and reuses the organizer-level payment evaluation.
 */
class RestaurantOrderingService
{
    private const MAX_ITEMS_PER_LINE = 50;

    private const MAX_PREORDER_DAYS = 30;

    public function __construct(
        private readonly InitialPaymentState $paymentState,
        private readonly OrderNumbers $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  customer details, fulfillment_method, items, payment, preorder_for/delivery_location, notes, idempotency_key
     * @return array{success: bool, order?: Order, error?: string, status_code?: int, guest_token?: string|null}
     */
    public function placeOrder(RestaurantProfile $profile, array $payload, ?User $user = null): array
    {
        $authUser = $user ?? (function_exists('auth') ? auth()->user() : null);
        $isGuestCheckout = $authUser === null && ! empty($payload['is_guest']) && empty($payload['_allow_guest_test']);
        if (! $authUser && ! $isGuestCheckout && empty($payload['_allow_guest_test'])) {
            return [
                'success' => false,
                'error' => 'Authentication required: sign in or check out as a guest.',
                'status_code' => 401,
            ];
        }
        $guestEmail = null;
        if ($isGuestCheckout) {
            $guestEmail = strtolower(trim((string) ($payload['guest_email'] ?? $payload['email'] ?? '')));
            if (! filter_var($guestEmail, FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'error' => 'A valid email address is required for guest checkout.'];
            }
        }

        if (! $profile->is_published) {
            return ['success' => false, 'error' => 'This restaurant is not taking orders right now.', 'status_code' => 409];
        }

        $mode = (string) ($payload['fulfillment_method'] ?? '');
        if (! $profile->offersOrdering($mode)) {
            return ['success' => false, 'error' => 'That ordering option is not offered by this restaurant.', 'status_code' => 422];
        }

        // Preorders name a ready-by time; deliveries name where the food goes.
        $preorderFor = null;
        if ($mode === 'preorder') {
            try {
                $preorderFor = Carbon::parse((string) ($payload['preorder_for'] ?? ''))->startOfMinute();
            } catch (\Throwable) {
                $preorderFor = null;
            }
            if ($preorderFor === null || $preorderFor->isPast() || $preorderFor->gt(now()->addDays(self::MAX_PREORDER_DAYS))) {
                return ['success' => false, 'error' => 'Choose a pickup time within the next '.self::MAX_PREORDER_DAYS.' days.'];
            }
        }
        $deliveryLocation = null;
        if ($mode === 'delivery') {
            $deliveryLocation = mb_substr(trim((string) ($payload['delivery_location'] ?? '')), 0, 160);
            if ($deliveryLocation === '') {
                return ['success' => false, 'error' => 'A delivery address is required.'];
            }
        }

        $customerName = trim((string) ($payload['customer_name'] ?? ($authUser->name ?? '')));
        $customerPhone = preg_replace('/\D/', '', (string) ($payload['customer_phone'] ?? ($authUser->phone ?? '')));
        if (mb_strlen($customerName) < 2) {
            return ['success' => false, 'error' => 'Customer name is required.'];
        }
        if (strlen((string) $customerPhone) < 7) {
            return ['success' => false, 'error' => 'A valid phone number is required for pickup and order updates.'];
        }

        $itemsPayload = (array) ($payload['items'] ?? []);
        if ($itemsPayload === []) {
            return ['success' => false, 'error' => 'Your order must contain at least one item.'];
        }

        $currency = (string) ($profile->organizer?->default_currency ?: 'USD');
        $idempotencyKey = isset($payload['idempotency_key']) ? trim((string) $payload['idempotency_key']) : '';

        try {
            return DB::transaction(function () use ($profile, $payload, $customerName, $customerPhone, $itemsPayload, $currency, $authUser, $idempotencyKey, $isGuestCheckout, $guestEmail, $mode, $preorderFor, $deliveryLocation) {
                // Re-check under the profile lock so an unpublished profile or a changed
                // ordering mode cannot be ordered against mid-checkout.
                $profile = RestaurantProfile::withoutGlobalScopes()->whereKey($profile->id)->lockForUpdate()->first();
                if (! $profile || ! $profile->is_published || ! $profile->offersOrdering($mode)) {
                    throw new OrderPlacementException('This restaurant is not taking orders right now.');
                }

                if ($idempotencyKey !== '' && ($existing = $this->findByIdempotencyKey($profile, $idempotencyKey))) {
                    return $this->idempotentResult($existing, $authUser, $guestEmail, $isGuestCheckout);
                }

                $orderItemsToCreate = [];
                $pricedLines = [];
                foreach ($itemsPayload as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $menuItemId = (string) ($entry['restaurant_menu_item_id'] ?? '');
                    $quantity = (int) ($entry['quantity'] ?? 0);
                    if ($quantity === 0) {
                        continue;
                    }
                    if ($quantity < 0 || $quantity > self::MAX_ITEMS_PER_LINE) {
                        throw new OrderPlacementException("Invalid requested quantity: {$quantity}.");
                    }

                    $menuItem = RestaurantMenuItem::where('id', $menuItemId)
                        ->where('organizer_id', $profile->organizer_id)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();
                    if (! $menuItem) {
                        throw new OrderPlacementException('A menu item in this order is no longer available.');
                    }

                    [$line, $priced] = $this->priceLine($menuItem, $quantity, $entry, $currency);
                    $orderItemsToCreate[] = $line;
                    $pricedLines[] = $priced;
                }

                if ($orderItemsToCreate === []) {
                    throw new OrderPlacementException('Your order must contain at least one item.');
                }

                $totals = OrderTotals::from($currency, $pricedLines, []);
                $totalMinor = $totals->totalMinor();

                $paymentMethod = (string) ($payload['method'] ?? 'cash');
                $available = PaymentMethods::availableForOrganizer((string) $profile->organizer_id, $currency, $totalMinor);
                if (! in_array($paymentMethod, array_column($available, 'value'), true)) {
                    throw new OrderPlacementException('That payment method is not available for this order.');
                }

                $payment = $this->paymentState->decideForOrganizer(
                    (string) $profile->organizer_id,
                    $paymentMethod,
                    $totalMinor,
                    $currency,
                    trim((string) ($payload['payment_reference'] ?? '')),
                    trim((string) ($payload['sender_name'] ?? '')),
                );

                [$orderNumber, $ticketCode] = $this->numbers->next();
                $guestToken = $isGuestCheckout ? 'gtok_'.bin2hex(random_bytes(32)) : null;

                $order = Order::create([
                    'organizer_id' => $profile->organizer_id,
                    'event_id' => null,
                    'restaurant_profile_id' => $profile->id,
                    'user_id' => $authUser?->id,
                    'is_guest_order' => $isGuestCheckout,
                    'guest_email' => $isGuestCheckout ? $guestEmail : null,
                    'guest_name' => $isGuestCheckout ? $customerName : null,
                    'guest_phone' => $isGuestCheckout ? $customerPhone : null,
                    'guest_token_hash' => $guestToken !== null ? hash('sha256', $guestToken) : null,
                    'guest_token_expires_at' => $guestToken !== null ? now()->addDays(max(1, (int) config('commerce.guest_token_days', 400))) : null,
                    'ticket_code' => $ticketCode,
                    'order_number' => $orderNumber,
                    'customer_name' => $customerName,
                    'customer_phone' => $payload['customer_phone'] ?? ($authUser->phone ?? ''),
                    'email' => $authUser->email ?? ($payload['email'] ?? $guestEmail),
                    'method' => $payment['method'],
                    ...$totals->orderAttributes(),
                    'amount_paid_minor' => 0,
                    'status' => $payment['status'],
                    'fulfillment_status' => 'unprepared',
                    'payment_reference' => trim((string) ($payload['payment_reference'] ?? '')) ?: null,
                    'sender_name' => trim((string) ($payload['sender_name'] ?? '')) !== '' ? trim((string) $payload['sender_name']) : null,
                    'authorized_unpaid' => $payment['authorized_unpaid'],
                    'reservation_expires_at' => ($payment['authorized_unpaid'] || $payment['is_free'])
                        ? null : now()->addMinutes(max(1, (int) config('commerce.reservation_minutes', 15))),
                    'verified_at' => $payment['is_free'] ? now() : null,
                    'secure_ticket_token' => Order::generateSecureTicketToken(),
                    'all_handed_over' => false,
                    'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                    'notes' => trim((string) ($payload['notes'] ?? '')) ?: null,
                    'food_fulfillment_method' => $mode,
                    'delivery_location' => $deliveryLocation,
                    'preorder_for' => $preorderFor,
                    'dietary_requirements' => $this->dietaryRequirements($payload['dietary_requirements'] ?? null),
                ]);

                foreach ($orderItemsToCreate as $itemData) {
                    $itemData['order_id'] = $order->id;
                    (new OrderItem(Arr::except($itemData, ['id'])))->forceFill(['id' => $itemData['id']])->save();
                }

                if ($isGuestCheckout) {
                    AuditLogService::log(
                        action: 'guest_order_placed',
                        targetEntity: 'orders',
                        targetId: (string) $order->id,
                        details: "Guest restaurant order {$order->order_number} placed for restaurant {$profile->id} (guest checkout, no account).",
                        actor: null,
                        organizerId: (string) $order->organizer_id,
                        eventId: null,
                        actorRole: 'guest',
                    );
                }

                DB::afterCommit(function () use ($order, $guestToken): void {
                    if ($guestToken !== null) {
                        $guestOrders = app(GuestOrderService::class);
                        NotificationService::notifyOrder($order, 'restaurant_order_received', [
                            'tracking_url' => $guestOrders->trackingUrl($order, $guestToken),
                        ]);
                    } else {
                        NotificationService::notifyOrder($order, 'restaurant_order_received');
                    }
                });

                return [
                    'success' => true,
                    'order' => $order->fresh(['items', 'restaurantProfile']),
                    'guest_token' => $guestToken,
                ];
            });
        } catch (OrderPlacementException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (UniqueConstraintViolationException $e) {
            if ($idempotencyKey !== '' && ($existing = $this->findByIdempotencyKey($profile, $idempotencyKey))) {
                return $this->idempotentResult($existing, $authUser, $guestEmail, $isGuestCheckout);
            }
            throw $e;
        }
    }

    /**
     * Price one ordered dish: base price plus the extras the customer picked. The dish's
     * `options` list is the menu of allowed extras — anything else is refused.
     *
     * @param  array<string, mixed>  $entry
     * @return array{0: array<string, mixed>, 1: array{kind: string, line_total_minor: int}}
     */
    private function priceLine(RestaurantMenuItem $item, int $quantity, array $entry, string $currency): array
    {
        $allowed = [];
        foreach ((array) ($item->options ?? []) as $option) {
            $name = trim((string) ($option['name'] ?? ''));
            if ($name !== '') {
                $allowed[$name] = (int) ($option['price_minor'] ?? 0);
            }
        }

        $selected = [];
        $optionsExtraMinor = 0;
        foreach ((array) ($entry['options'] ?? []) as $picked) {
            $name = trim((string) $picked);
            if ($name === '') {
                continue;
            }
            // Extras match case-insensitively but freeze with the menu's own spelling.
            $canonical = null;
            foreach ($allowed as $optionName => $price) {
                if (strcasecmp($optionName, $name) === 0) {
                    $canonical = $optionName;
                    break;
                }
            }
            if ($canonical === null) {
                throw new OrderPlacementException("'{$name}' is not an option for '{$item->name}'.");
            }
            if (! in_array($canonical, $selected, true)) {
                $selected[] = $canonical;
                $optionsExtraMinor += $allowed[$canonical];
            }
        }

        $unitMinor = (int) $item->price_minor + $optionsExtraMinor;
        $summary = $selected;
        $instructions = trim((string) ($entry['special_instructions'] ?? ''));

        $line = [
            'id' => (string) Str::uuid(),
            'restaurant_menu_item_id' => $item->id,
            'name' => $item->name,
            'category' => $item->category,
            'pricing_type' => 'fixed',
            'base_price' => Money::ofMinor($unitMinor, $currency)->toDecimalString(),
            'selected_options_summary' => $summary,
            'options_minor' => $optionsExtraMinor,
            'custom_donation_amount' => null,
            'unit_price_minor' => $unitMinor,
            'currency' => $currency,
            'quantity' => $quantity,
            'collected_quantity' => 0,
            'special_instructions' => $instructions !== '' ? $instructions : null,
            'handover_status' => 'pending',
            'line_type' => OrderItem::ITEM,
        ];

        return [$line, ['kind' => 'food', 'line_total_minor' => $unitMinor * $quantity]];
    }

    /** Dietary tags kept to the restaurant menu's own tag list. */
    private function dietaryRequirements(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }
        $valid = RestaurantMenuItem::DIETARY_TAGS;
        $tags = array_values(array_unique(array_filter(array_map(
            fn ($tag) => strtolower(trim((string) $tag)),
            $raw
        ), fn (string $tag) => in_array($tag, $valid, true))));

        return $tags === [] ? null : $tags;
    }

    private function findByIdempotencyKey(RestaurantProfile $profile, string $key): ?Order
    {
        return Order::withoutGlobalScopes()
            ->where('restaurant_profile_id', $profile->id)
            ->where('idempotency_key', $key)
            ->with('items')
            ->first();
    }

    /** @return array{success: bool, order?: Order, error?: string, status_code?: int} */
    private function idempotentResult(Order $order, ?User $user, ?string $guestEmail, bool $isGuestCheckout): array
    {
        $sameBuyer = $user !== null
            ? (int) $order->user_id === (int) $user->id
            : ($isGuestCheckout && $order->is_guest_order
                && strtolower((string) $order->guest_email) === strtolower((string) $guestEmail));

        if (! $sameBuyer) {
            return [
                'success' => false,
                'error' => 'This checkout key was already used. Start a new order.',
                'status_code' => 409,
            ];
        }

        return ['success' => true, 'order' => $order];
    }
}
