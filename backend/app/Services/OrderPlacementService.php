<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\EventClosedForPurchasesException;
use App\Models\Event;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Checkout\CheckoutIntake;
use App\Services\Checkout\DiscountService;
use App\Services\Checkout\FoodCollection;
use App\Services\Checkout\FoodLineReserver;
use App\Services\Checkout\InitialPaymentState;
use App\Services\Checkout\OrderAccess;
use App\Services\Checkout\OrderNumbers;
use App\Services\Checkout\TicketInventory;
use App\Services\Checkout\TicketLineReserver;
use App\Services\Checkout\TicketPricing;
use App\Services\Checkout\TicketResaleService;
use App\Services\Checkout\WaitlistService;
use App\Services\Events\EventPurchaseEligibility;
use App\Services\Events\SeatingService;
use App\Services\Notifications\NotificationService;
use App\Services\Pricing\ChargeCalculator;
use App\Services\Pricing\OrderTotals;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Places an order: checks the buyer, then in one transaction (with the event row locked) reserves and prices
 * every ticket and food line, applies discounts, fees and taxes, and saves the order with its lines, tickets,
 * charges, seats and waitlist updates. Each step has its own class (Checkout\*); this one runs them in order.
 * Notifications go out after commit.
 */
class OrderPlacementService
{
    public function __construct(
        private readonly TicketLineReserver $tickets,
        private readonly FoodLineReserver $food,
        private readonly FoodCollection $foodCollection,
        private readonly CheckoutIntake $intake,
        private readonly InitialPaymentState $paymentState,
        private readonly OrderNumbers $numbers,
        private readonly OrderAccess $access,
    ) {}

    /**
     * Atomically place an advance food order with stock protection and historical snapshotting.
     *
     * A walk-up sale ($walkUpStaff set) is rung up by on-site staff for a buyer without an account: the order
     * belongs to no user (never to the staff member), is always cash at the door, and carries no per-buyer holds.
     * It is only reachable through code (the terminal's POS), never from request input.
     *
     * @param  array<string, mixed>  $payload  request input: buyer details, items, payment, food collection, intake answers
     * @return array{success: bool, order?: Order, error?: string, status_code?: int, guest_token?: string|null}
     */
    public function placeOrder(Event $event, array $payload, ?User $user = null, ?User $walkUpStaff = null): array
    {
        $isWalkUp = $walkUpStaff !== null;
        if ($isWalkUp) {
            $payload['method'] = 'cash';
            unset($payload['is_guest'], $payload['_allow_guest_test'], $payload['affiliate_id']);
            $payload['notes'] = trim('Walk-up sale rung up by '.$walkUpStaff->name.'. '.trim((string) ($payload['notes'] ?? '')));
        }
        // Require authenticated user, unless this is an explicit guest checkout or a staff walk-up sale
        $authUser = $isWalkUp ? null : ($user ?? (function_exists('auth') ? auth()->user() : null));
        // Guest checkout: no account, but a valid email is mandatory so the order
        // confirmation and tracking link can reach the buyer.
        $isGuestCheckout = $authUser === null && ! empty($payload['is_guest']) && empty($payload['_allow_guest_test']);
        if (! $authUser && ! $isGuestCheckout && ! $isWalkUp && empty($payload['_allow_guest_test'])) {
            return [
                'success' => false,
                'error' => 'Authentication required: You must be registered and signed in to place an order on EventBite, or check out as a guest.',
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

        // 1. Advance Order Cutoff & Gate Check. A cancelled or finished event never takes another order (decision 0014).
        if (EventPurchaseEligibility::isClosed($event)) {
            return ['success' => false, 'error' => EventPurchaseEligibility::messageFor($event), 'status_code' => 409];
        }
        if (! $event->is_ordering_open) {
            return ['success' => false, 'error' => 'Ordering is currently paused by the organizer.'];
        }

        // When food can be ordered (the preorder deadline, event-day service hours) is checked per food line, and
        // ticket sales windows per ticket line, inside the transaction below.

        // 2. Validate Customer Details
        $customerName = trim($payload['customer_name'] ?? ($authUser->name ?? ''));
        $customerPhone = preg_replace('/\D/', '', $payload['customer_phone'] ?? ($authUser->phone ?? ''));

        if (strlen($customerName) < 2) {
            return ['success' => false, 'error' => 'Customer name is required.'];
        }
        if (strlen($customerPhone) < 7) {
            return ['success' => false, 'error' => 'A valid phone number is required for SMS ticket delivery and pickup alerts.'];
        }

        $itemsPayload = $payload['items'] ?? [];
        if (empty($itemsPayload)) {
            return ['success' => false, 'error' => 'Your order must contain at least one food or beverage item.'];
        }

        // The event's currency is authoritative; a different currency in the request is ignored.
        $currency = PriceCalculationService::lockAuthoritativeCurrency((string) ($event->currency ?: 'USD'), $payload['currency'] ?? null);
        $idempotencyKey = isset($payload['idempotency_key']) ? trim((string) $payload['idempotency_key']) : '';

        // 3. Database Transaction & Atomic Stock Reservation
        // Failures inside the transaction throw so any stock already reserved is rolled back
        try {
            return DB::transaction(function () use ($event, $payload, $customerName, $customerPhone, $itemsPayload, $currency, $authUser, $idempotencyKey, $isGuestCheckout, $guestEmail, $isWalkUp) {
                if ($idempotencyKey !== '' && ($existing = $this->findByIdempotencyKey($event, $idempotencyKey))) {
                    return $this->idempotentResult($existing, $authUser, $guestEmail, $isGuestCheckout, $isWalkUp);
                }

                // Lock the event row: ticket stock lives in its ticket_tiers JSON, so two checkouts
                // must not both read the same remaining count. Re-read state that may have changed
                // since the caller loaded the event (ordering closed, tickets sold).
                $event = Event::withoutGlobalScopes()->where('id', $event->id)->lockForUpdate()->first();
                if ($event !== null) {
                    EventPurchaseEligibility::ensureOpen($event);
                }
                if (! $event || ! $event->is_ordering_open) {
                    throw new OrderPlacementException('Ordering is currently paused by the organizer.');
                }
                // Only a published event sells anything; a draft's link alone never makes it purchasable.
                if ($event->status !== 'published') {
                    throw new OrderPlacementException('This event is not on sale.');
                }
                if ($idempotencyKey !== '' && ($existing = $this->findByIdempotencyKey($event, $idempotencyKey))) {
                    return $this->idempotentResult($existing, $authUser, $guestEmail, $isGuestCheckout, $isWalkUp);
                }
                $orderItemsToCreate = [];
                $ticketTiers = is_array($event->ticket_tiers) ? $event->ticket_tiers : [];
                $ticketTiersModified = false;
                $foodChecked = false;
                $foodGate = function () use ($event, &$foodChecked) {
                    if ($foodChecked) {
                        return;
                    }
                    $foodChecked = true;
                    if ($event->supports_food_ordering === false) {
                        throw new OrderPlacementException('This event is not taking food orders.');
                    }
                    $state = $event->foodOrderingState();
                    if (! $state['open']) {
                        throw new OrderPlacementException($state['reason']);
                    }
                };

                foreach ($itemsPayload as $entry) {
                    $menuItemId = (string) ($entry['menu_item_id'] ?? '');
                    $quantity = (int) ($entry['quantity'] ?? 0);

                    if ($quantity === 0) {
                        continue; // Untouched rows on an order form, not a request.
                    }
                    if ($quantity < 0) {
                        throw new OrderPlacementException("Invalid requested quantity: {$quantity}.");
                    }

                    // Lock menu item row for stock integrity (SELECT ... FOR UPDATE); items must belong to this event
                    $menuItem = MenuItem::where('id', $menuItemId)
                        ->where('event_id', $event->id)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

                    if (! $menuItem && $this->tickets->isTicketTierItemId($menuItemId, $ticketTiers)) {
                        // One line per price (a purchase crossing a price step is priced ticket by ticket), plus
                        // any food a bundle includes, reserved from stock like any other dish.
                        $soldByTier ??= TicketPricing::soldByTier($event);
                        array_push($orderItemsToCreate, ...$this->tickets->reserve(
                            $menuItemId,
                            $quantity,
                            $currency,
                            $ticketTiers,
                            $ticketTiersModified,
                            $event,
                            $authUser?->id,
                            $soldByTier,
                        ));

                        continue;
                    }

                    if (! $menuItem) {
                        throw new OrderPlacementException("Menu item with ID {$menuItemId} not found.");
                    }
                    $foodGate();
                    array_push($orderItemsToCreate, ...$this->food->reserve($menuItem, $quantity, $entry, $event, $authUser, $currency, $orderItemsToCreate));
                }

                if ($orderItemsToCreate === []) {
                    throw new OrderPlacementException('Your order must contain at least one ticket or food item.');
                }
                $food = $foodChecked ? $this->foodCollection->choose($event, (array) ($payload['food'] ?? [])) : [];

                if ($ticketTiersModified) {
                    $event->ticket_tiers = $ticketTiers;
                    $event->save();
                }

                // Totals in exact integer minor units: item subtotal, then the configured discounts, fees and
                // taxes (ChargeCalculator, the same rules the checkout preview showed), then the total.
                // Package components are priced inside their package line, so they are not counted again.
                $pricedLines = array_values(array_map(fn (array $it) => [
                    'kind' => ! empty($it['ticket_tier_id']) ? 'ticket' : 'food',
                    'tier_id' => $it['ticket_tier_id'] ?? null,
                    'quantity' => (int) $it['quantity'],
                    'line_total_minor' => (int) $it['unit_price_minor'] * (int) $it['quantity'],
                ], array_filter($orderItemsToCreate, fn (array $it) => ($it['line_type'] ?? OrderItem::ITEM) !== OrderItem::COMPONENT)));
                // A discount code, checked again with its row locked so a limited code is never over-used.
                $discountCode = null;
                $extraDiscounts = [];
                if (filled($payload['discount_code'] ?? null)) {
                    $discountCode = DiscountService::find($event, (string) $payload['discount_code'], $pricedLines, $authUser?->id, lock: true);
                    $extraDiscounts[] = DiscountService::chargeLine($discountCode, $pricedLines, $currency);
                }
                $totals = OrderTotals::from(
                    $currency,
                    $pricedLines,
                    (new ChargeCalculator)->charges($event, $pricedLines, $currency, $extraDiscounts),
                );

                $paymentRef = trim($payload['payment_reference'] ?? '');
                $senderName = trim($payload['sender_name'] ?? '');
                $payment = $this->paymentState->decide($event, (string) ($payload['method'] ?? 'cash'), $totals->totalMinor(), $currency, $paymentRef, $senderName);
                $method = $payment['method'];
                $isFreeOrder = $payment['is_free'];
                $initialStatus = $payment['status'];
                $authorizedUnpaid = $payment['authorized_unpaid'];

                // Host-defined intake: custom registration questions must be answered
                // (required ones at least), and a waiver text must be accepted. Both
                // are frozen onto the order — later edits to the event never rewrite them.
                [$registrationAnswers, $waiverAcceptedAt] = $this->intake->registrationIntake($event, $payload);

                [$orderNumber, $ticketCode] = $this->numbers->next();
                $secureToken = Order::generateSecureTicketToken();

                // Guest orders get a hashed, expiring tracking token; the raw token is
                // returned once (confirmation redirect + email) and never stored.
                $guestToken = null;
                if ($isGuestCheckout) {
                    $guestToken = 'gtok_'.bin2hex(random_bytes(32));
                }

                $order = Order::create([
                    'organizer_id' => $event->organizer_id,
                    'event_id' => $event->id,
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
                    'method' => $method,
                    ...$totals->orderAttributes(),
                    'amount_paid_minor' => 0, // Never auto-credited without verification
                    'status' => $initialStatus,
                    'fulfillment_status' => 'unprepared',
                    'payment_reference' => $paymentRef ?: null,
                    'sender_name' => $senderName !== '' ? $senderName : null,
                    'authorized_unpaid' => $authorizedUnpaid,
                    // Cash at pickup is paid to staff at the event, so its tickets and food are held until the host
                    // records the cash or cancels the order, not on the short timer for orders awaiting payment.
                    'reservation_expires_at' => ($authorizedUnpaid || $isFreeOrder) ? null : now()->addMinutes(max(1, (int) config('commerce.reservation_minutes', 15))),
                    'verified_at' => $isFreeOrder ? now() : null,
                    'secure_ticket_token' => $secureToken,
                    'all_handed_over' => false,
                    'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                    'notes' => trim((string) ($payload['notes'] ?? '')) ?: null,
                    'dietary_requirements' => $this->intake->dietaryRequirements($payload['dietary_requirements'] ?? null),
                    'registration_answers' => $registrationAnswers,
                    'waiver_accepted_at' => $waiverAcceptedAt,
                    // The promoter whose link brought the buyer (only one of this event's active promoters), or the
                    // promoter a code belongs to; and the code used.
                    'affiliate_id' => $this->intake->affiliateFor($event, $payload['affiliate_id'] ?? null, $discountCode),
                    'discount_code_id' => $discountCode?->id,
                    // Campaign attribution captured on the buyer's first visit (UTM params + external referrer).
                    ...$this->intake->attribution($payload['attribution'] ?? null),
                    ...$food,
                ]);

                foreach ($orderItemsToCreate as $itemData) {
                    $itemData['order_id'] = $order->id;
                    // The line keeps the id it was given, so package components can point at their package line.
                    $line = new OrderItem(Arr::except($itemData, ['id']));
                    $line->id = $itemData['id'];
                    $line->save();
                }

                // Each unit of a ticket line becomes an individual Ticket credential
                // with its own QR token, enabling partial check-in and transfers.
                app(TicketIssuanceService::class)->issueForOrder($order);

                // Each fee, tax and discount line is frozen with the order; later rule changes never alter it.
                foreach ($totals->charges as $charge) {
                    OrderCharge::create($charge + ['order_id' => $order->id]);
                }

                if ($discountCode) {
                    $saving = (int) collect($totals->charges)->where('kind', 'discount')->where('label', "Code {$discountCode->code}")->sum('amount_minor');
                    DiscountService::redeem($discountCode, $order, $saving);
                }
                // The buyer's holds have become this order; waitlist places it fills are done.
                if ($authUser) {
                    $boughtTiers = array_values(array_unique(array_filter(array_map(fn ($it) => $it['ticket_tier_id'] ?? null, $orderItemsToCreate))));
                    TicketInventory::release($event, (int) $authUser->id);
                    app(TicketResaleService::class)->claimForOrder($order, (int) $authUser->id);
                    app(WaitlistService::class)->markPurchased($event, (int) $authUser->id, $boughtTiers);
                }

                // Chosen seats: locked and checked again here, inside the order's transaction, so a seat can never
                // go to two orders. A seat that was taken meanwhile fails the whole order (nothing is reserved).
                $seating = app(SeatingService::class);
                if ($seating->seatSelectionOpen($event)) {
                    $ticketQuantities = [];
                    foreach ($orderItemsToCreate as $itemData) {
                        if (! empty($itemData['ticket_tier_id'])) {
                            $ticketQuantities[(string) $itemData['ticket_tier_id']] = ($ticketQuantities[(string) $itemData['ticket_tier_id']] ?? 0) + (int) $itemData['quantity'];
                        }
                    }
                    $seating->claim($event, $order, $ticketQuantities, array_values((array) ($payload['seats'] ?? [])));
                }

                if ($guestToken !== null) {
                    // Analytics/audit trail: guest checkouts are counted separately from account orders.
                    AuditLogService::log(
                        action: 'guest_order_placed',
                        targetEntity: 'orders',
                        targetId: (string) $order->id,
                        details: "Guest order {$order->order_number} placed for event {$event->id} (guest checkout, no account).",
                        actor: null,
                        organizerId: (string) $order->organizer_id,
                        eventId: $order->event_id ? (string) $order->event_id : null,
                        actorRole: 'guest',
                    );
                }
                // Announced only once the order is committed: a rolled-back order is never announced.
                DB::afterCommit(function () use ($order, $guestToken): void {
                    if ($guestToken !== null) {
                        // Guests get a tracking link instead of "My tickets" (they have no account yet).
                        $guestOrders = app(GuestOrderService::class);
                        NotificationService::notifyOrder($order, 'guest_order_confirmation', [
                            'tracking_url' => $guestOrders->trackingUrl($order, $guestToken),
                            'ticket_url' => $guestOrders->ticketUrl($order, $guestToken),
                        ]);
                    } else {
                        NotificationService::notifyOrder($order, 'order_received');
                    }
                });

                return [
                    'success' => true,
                    'order' => $order->fresh(['items']),
                    'guest_token' => $guestToken,
                ];
            });
        } catch (EventClosedForPurchasesException $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'status_code' => 409];
        } catch (OrderPlacementException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (UniqueConstraintViolationException $e) {
            // A duplicate submission raced past the first lookup; the unique index stopped it.
            if ($idempotencyKey !== '' && ($existing = $this->findByIdempotencyKey($event, $idempotencyKey))) {
                return $this->idempotentResult($existing, $authUser, $guestEmail, $isGuestCheckout, $isWalkUp);
            }
            throw $e;
        }
    }

    private function findByIdempotencyKey(Event $event, string $key): ?Order
    {
        return Order::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('idempotency_key', $key)
            ->with('items')
            ->first();
    }

    /** @return array{success: bool, order?: Order, error?: string, status_code?: int} */
    private function idempotentResult(Order $order, ?User $user, ?string $guestEmail, bool $isGuestCheckout, bool $isWalkUp): array
    {
        $sameBuyer = $user !== null
            ? (int) $order->user_id === (int) $user->id
            : ($isGuestCheckout && $order->is_guest_order
                && strtolower((string) $order->guest_email) === strtolower((string) $guestEmail))
                || ($isWalkUp && $order->user_id === null && ! $order->is_guest_order);

        if (! $sameBuyer) {
            return [
                'success' => false,
                'error' => 'This checkout key was already used. Start a new checkout.',
                'status_code' => 409,
            ];
        }

        return ['success' => true, 'order' => $order];
    }

    /**
     * Ingredient removals the customer asked for on one dish (FoodLineReserver::removedIngredients).
     *
     * @return list<string>
     */
    public static function removedIngredients(MenuItem $item, mixed $raw): array
    {
        return FoodLineReserver::removedIngredients($item, $raw);
    }

    /**
     * Look an order up by its secure token, or by its code with the buyer's phone (OrderAccess::retrieve).
     *
     * @return array{success: bool, order?: Order, error?: string, status_code?: int}
     */
    public function retrieveOrderSecurely(string $identifier, ?string $phoneOrToken = null, ?User $requestingUser = null): array
    {
        return $this->access->retrieveOrderSecurely($identifier, $phoneOrToken, $requestingUser);
    }

    public function isUserAuthorizedForOrder(Order $order, User $user): bool
    {
        return $this->access->isOwnedBy($order, $user);
    }
}
