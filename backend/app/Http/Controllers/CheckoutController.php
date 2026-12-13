<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\EventClosedForPurchasesException;
use App\Models\Event;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Ticket;
use App\Models\WaitlistEntry;
use App\Payments\PaymentMethods;
use App\Services\Checkout\CheckoutCart;
use App\Services\Checkout\CustomerPaymentService;
use App\Services\Checkout\DiscountService;
use App\Services\Checkout\OrderQuoteService;
use App\Services\Checkout\PaymentOptions;
use App\Services\Checkout\QuickOrderService;
use App\Services\Checkout\TicketInventory;
use App\Services\Checkout\TicketResaleService;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\Checkout\WaitlistService;
use App\Services\Events\SeatingService;
use App\Services\OrderModificationService;
use App\Services\OrderOperationsService;
use App\Services\OrderPlacementException;
use App\Services\OrderPlacementService;
use App\Services\Payments\StripeConnectService;
use App\Services\PickupWindowService;
use App\Support\OrderDocuments;
use App\Support\OrderStatusStream;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Customer ordering in Blade: tickets → food → checkout → ticket.
 * The session cart holds choices only; every page re-prices it with OrderQuoteService and the
 * order itself is placed (and re-priced, stock-locked) by OrderPlacementService.
 */
class CheckoutController extends Controller
{
    public function __construct(
        private readonly OrderQuoteService $quotes,
        private readonly OrderPlacementService $orders,
    ) {}

    public function tickets(Request $request, Event $event): View|RedirectResponse
    {
        if ($blocked = $this->blocked($event)) {
            return $blocked;
        }
        $tiers = TicketTierCatalog::sellable($event, $request->user()->id);
        if ($tiers === []) {
            return redirect()->route('checkout.food', $event);
        }
        // Tickets held for this buyer (while checking out, or offered from the waitlist) and their waitlist places.
        $holds = TicketInventory::holdsOf($event, $request->user()->id);
        $waitlist = WaitlistEntry::where('event_id', $event->id)->where('user_id', $request->user()->id)
            ->whereIn('status', ['waiting', 'offered'])->get()->keyBy('ticket_tier_id');

        $seating = app(SeatingService::class);
        $seatSelection = $seating->seatSelectionOpen($event);

        return view('checkout.tickets', [
            'event' => $event,
            'tiers' => $tiers,
            'seatSelection' => $seatSelection,
            'seatMap' => $seatSelection ? $seating->seatMap($event) : collect(),
            'seatedTiers' => $seatSelection ? $seating->seatedTierIds($event) : [],
            'venue' => $seatSelection ? $seating->layout($event) : null,
            'venueAreas' => $seatSelection ? $seating->areas($event) : collect(),
            'cart' => $this->cart($request)->get($event),
            'steps' => $this->steps($event),
            'holds' => $holds,
            'waitlist' => $waitlist,
            'holdMinutes' => TicketInventory::holdMinutes(),
        ]);
    }

    /** Joins the waitlist for a sold-out ticket type. */
    public function joinWaitlist(Request $request, Event $event): RedirectResponse
    {
        $data = $request->validate(['tier_id' => ['required', 'string', 'max:64'], 'quantity' => ['required', 'integer', 'min:1', 'max:20']]);
        try {
            app(WaitlistService::class)->join($request->user(), $event, $data['tier_id'], (int) $data['quantity']);
        } catch (OrderPlacementException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "You're on the waitlist. If tickets come free, they are held for you and you get a notice in EventBite.");
    }

    public function leaveWaitlist(Request $request, Event $event, string $entryId): RedirectResponse
    {
        app(WaitlistService::class)->leave($request->user(), $entryId);

        return back()->with('status', 'You left the waitlist.');
    }

    public function saveTickets(Request $request, Event $event): RedirectResponse
    {
        if ($blocked = $this->blocked($event)) {
            return $blocked;
        }
        $data = $request->validate([
            'tiers' => ['nullable', 'array'],
            'tiers.*' => ['integer', 'min:0', 'max:100'],
            'seats' => ['nullable', 'array', 'max:100'],
            'seats.*' => ['string', 'max:64'],
        ]);

        $sellable = collect(TicketTierCatalog::sellable($event, $request->user()->id))->keyBy('id');
        $chosen = [];
        foreach ($data['tiers'] ?? [] as $tierId => $quantity) {
            if ((int) $quantity > 0 && $sellable->has((string) $tierId)) {
                $chosen[(string) $tierId] = (int) $quantity;
            }
        }
        // Seated ticket types need one free seat per ticket; checked now, and again under a lock when the order is placed.
        $seating = app(SeatingService::class);
        $seats = [];
        if ($seating->seatSelectionOpen($event)) {
            try {
                $seats = array_merge(...array_values($seating->validateChoice($event, $chosen, (array) ($data['seats'] ?? [])))) ?: [];
            } catch (OrderPlacementException $e) {
                return back()->withInput()->withErrors(['seats' => $e->getMessage()]);
            }
        }
        // Hold the chosen tickets for a few minutes so they are not sold to someone else while the buyer finishes.
        try {
            TicketInventory::hold($event, $request->user()->id, $chosen);
        } catch (OrderPlacementException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
        $this->cart($request)->setTiers($event, $chosen);
        $this->cart($request)->setSeats($event, $seats);

        return redirect()->route($this->hasFood($event) ? 'checkout.food' : 'checkout.review', $event);
    }

    public function food(Request $request, Event $event): View|RedirectResponse
    {
        if ($blocked = $this->blocked($event)) {
            return $blocked;
        }
        if (! $this->hasFood($event)) {
            return redirect()->route('checkout.review', $event);
        }

        $menu = $this->menu($event);
        // Food-only events have no tickets step: "Back" must return to the event page, not loop.
        $hasTickets = TicketTierCatalog::sellable($event) !== [];

        return view('checkout.food', [
            'event' => $event,
            'menu' => $menu->reject(fn (MenuItem $item) => $item->isPackage())->values(),
            'packages' => $menu->filter(fn (MenuItem $item) => $item->isPackage())->values(),
            'menuById' => MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')->get()->keyBy('id'),
            'windows' => $event->pickupWindows(),
            'cart' => $this->cart($request)->get($event),
            'currency' => $event->currency ?: 'USD',
            'steps' => $this->steps($event),
            'backRoute' => $hasTickets ? 'checkout.tickets' : 'events.show',
        ]);
    }

    public function saveFood(Request $request, Event $event): RedirectResponse
    {
        if ($blocked = $this->blocked($event)) {
            return $blocked;
        }
        $data = $request->validate([
            'items' => ['nullable', 'array'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:20'],
            'items.*.choices' => ['nullable', 'array'],
            'items.*.choices.*' => ['integer', 'min:0'],
            'items.*.amount' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'items.*.choices.*.*' => ['integer', 'min:0'],
            'items.*.instructions' => ['nullable', 'string', 'max:300'],
            'items.*.removals' => ['nullable', 'array', 'max:30'],
            'items.*.removals.*' => ['string', 'max:60'],
            'packages' => ['nullable', 'array', 'max:30'],
            'packages.*.menu_item_id' => ['required', 'string', 'max:64'],
            'packages.*.quantity' => ['nullable', 'integer', 'min:0', 'max:20'],
            'packages.*.substitutions' => ['nullable', 'array'],
            'packages.*.substitutions.*' => ['nullable', 'string', 'max:64'],
            'packages.*.choices' => ['nullable', 'array'],
            'packages.*.choices.*' => ['nullable', 'array'],
            'packages.*.choices.*.*' => ['nullable', 'string', 'max:64'],
            'packages.*.add_ons' => ['nullable', 'array'],
            'packages.*.add_ons.*' => ['nullable', 'integer', 'min:0', 'max:20'],
            'packages.*.instructions' => ['nullable', 'string', 'max:300'],
            'food.method' => ['nullable', 'in:pickup,delivery'],
            'food.pickup_window' => ['nullable', 'string', 'max:11'],
            'food.delivery_location' => ['nullable', 'string', 'max:160'],
            'food.dietary' => ['nullable', 'array', 'max:20'],
            'food.dietary.*' => ['string', 'max:40'],
        ]);

        $menu = $this->menu($event)->keyBy('id');
        $chosen = [];
        foreach ($data['items'] ?? [] as $itemId => $entry) {
            if ((int) ($entry['quantity'] ?? 0) > 0 && $menu->has((string) $itemId) && ! $menu->get((string) $itemId)->isPackage()) {
                $chosen[(string) $itemId] = array_filter([
                    'quantity' => (int) $entry['quantity'],
                    'choices' => $entry['choices'] ?? null,
                    'instructions' => trim((string) ($entry['instructions'] ?? '')) ?: null,
                    // Kept as the text the customer typed; parsed exactly (never as a float) when priced.
                    'amount' => isset($entry['amount']) && $entry['amount'] !== '' ? trim((string) $entry['amount']) : null,
                    // Ingredients to leave out; validated against the dish's ingredient list at pricing time.
                    'removals' => array_values(array_unique(array_filter(array_map(
                        fn ($v) => trim((string) $v), (array) ($entry['removals'] ?? [])
                    )))),
                ], fn ($v) => $v !== null);
            }
        }
        $this->cart($request)->setItems($event, $chosen);
        // Each package row keeps its own customisation, so two differently built dinners stay two lines.
        $packages = [];
        foreach ($data['packages'] ?? [] as $entry) {
            $package = $menu->get((string) $entry['menu_item_id']);
            if (! $package || ! $package->isPackage() || (int) ($entry['quantity'] ?? 0) <= 0) {
                continue;
            }
            $packages[] = [
                'menu_item_id' => $package->id,
                'quantity' => (int) $entry['quantity'],
                'selection' => [
                    'substitutions' => array_filter((array) ($entry['substitutions'] ?? []), fn ($v) => $v !== null && $v !== ''),
                    'choices' => array_map(fn ($ids) => array_values(array_filter((array) $ids)), (array) ($entry['choices'] ?? [])),
                    'add_ons' => array_filter(array_map('intval', (array) ($entry['add_ons'] ?? [])), fn (int $qty) => $qty > 0),
                ],
                'instructions' => trim((string) ($entry['instructions'] ?? '')) ?: null,
            ];
        }
        $this->cart($request)->setPackages($event, $packages);
        $this->cart($request)->setFood($event, array_filter([
            'method' => $data['food']['method'] ?? 'pickup',
            'pickup_window' => $data['food']['pickup_window'] ?? null,
            'delivery_location' => trim((string) ($data['food']['delivery_location'] ?? '')) ?: null,
            'dietary' => array_values(array_unique(array_filter(array_map(
                fn ($v) => strtolower(trim((string) $v)), (array) ($data['food']['dietary'] ?? [])
            )))),
        ], fn ($v) => $v !== null && $v !== []));

        return redirect()->route('checkout.review', $event);
    }

    public function review(Request $request, Event $event): View|RedirectResponse
    {
        if ($blocked = $this->blocked($event)) {
            return $blocked;
        }
        $cart = $this->cart($request);
        if (! $cart->exists($event)) {
            return redirect()->route('checkout.tickets', $event)
                ->with('error', 'Your order is empty. It may have expired; choose your tickets or food again.');
        }

        return view('checkout.review', [
            'event' => $event,
            'quote' => $this->quotes->quote($event, $cart->get($event), $request->user()->id),
            'holds' => TicketInventory::holdsOf($event, $request->user()->id),
            'methods' => PaymentOptions::forEvent($event),
            'steps' => $this->steps($event),
            'backRoute' => $this->hasFood($event) ? 'checkout.food' : 'checkout.tickets',
        ]);
    }

    /** Applies a discount code to the buyer's order (checked now, and again when the order is placed). */
    public function applyCode(Request $request, Event $event): RedirectResponse
    {
        $data = $request->validate(['discount_code' => ['required', 'string', 'max:40']]);
        $cart = $this->cart($request);
        $contents = $cart->get($event);
        $lines = $this->quotes->quote($event, array_diff_key($contents, ['discount_code' => true]), $request->user()->id)['lines'];
        try {
            $discount = DiscountService::find($event, $data['discount_code'], $lines, $request->user()->id);
        } catch (OrderPlacementException $e) {
            return back()->withErrors(['discount_code' => $e->getMessage()]);
        }
        $cart->setDiscountCode($event, $discount->code);

        return back()->with('status', "Code {$discount->code} applied: ".$discount->summary($event->currency ?: 'USD').'.');
    }

    public function removeCode(Request $request, Event $event): RedirectResponse
    {
        $this->cart($request)->setDiscountCode($event, null);

        return back()->with('status', 'Code removed.');
    }

    public function place(Request $request, Event $event): RedirectResponse
    {
        if ($blocked = $this->blocked($event)) {
            return $blocked;
        }
        $cart = $this->cart($request);
        if (! $cart->exists($event)) {
            return redirect()->route('checkout.tickets', $event)
                ->with('error', 'Your order expired before it was placed. Choose your tickets or food again.');
        }
        $contents = $cart->get($event);
        $quote = $this->quotes->quote($event, $contents, $request->user()->id);
        $isFreeOrder = (int) $quote['total_minor'] === 0;

        $methods = array_column(PaymentOptions::forEvent($event), 'value');
        $data = $request->validate([
            'customer_name' => ['nullable', 'string', 'min:2', 'max:120'],
            'customer_phone' => ['required', 'string', 'min:7', 'max:30'],
            'method' => $isFreeOrder ? ['nullable', 'string', 'max:32'] : ['required', Rule::in($methods)],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'quoted_total_minor' => ['required', 'integer'],
            'answers' => ['nullable', 'array', 'max:30'],
            'answers.*' => ['nullable', 'string', 'max:2000'],
            'waiver_accepted' => ['nullable'],
        ], [
            'method.in' => 'Choose one of the payment methods shown.',
            'method.required' => 'Choose how you will pay.',
        ]);

        if ($quote['problems'] !== []) {
            return back()->withInput()->with('error', implode(' ', $quote['problems']));
        }
        // The customer must agree to the amount they saw; if anything changed, show the new total first.
        if ($quote['total_minor'] !== (int) $data['quoted_total_minor']) {
            return back()->withInput()->with('error', 'Prices changed since you opened this page. Check the new total and place the order again.');
        }

        $chosenMethod = $isFreeOrder ? 'free' : (string) $data['method'];
        // Transfer details only mean something for manual methods; a reference on a card
        // order would wrongly mark it payment_submitted instead of awaiting the processor.
        $manual = ! $isFreeOrder && PaymentMethods::kind($chosenMethod) === PaymentMethods::MANUAL;

        $result = $this->orders->placeOrder($event, [
            'customer_name' => trim((string) ($data['customer_name'] ?? '')) ?: $request->user()->name,
            'customer_phone' => $data['customer_phone'],
            'email' => $request->user()->email,
            'method' => $chosenMethod,
            'payment_reference' => $manual ? ($data['payment_reference'] ?? null) : null,
            'sender_name' => $manual ? ($data['sender_name'] ?? null) : null,
            'items' => $this->quotes->toOrderItems($contents),
            'food' => (array) ($contents['food'] ?? []),
            'dietary_requirements' => (array) ($contents['food']['dietary'] ?? []),
            'registration_answers' => (array) ($data['answers'] ?? []),
            'waiver_accepted' => $request->boolean('waiver_accepted'),
            'idempotency_key' => $contents['key'],
            'seats' => (array) ($contents['seats'] ?? []),
            'discount_code' => $contents['discount_code'] ?? null,
            // The promoter whose link brought the buyer to this event (remembered for this session).
            'affiliate_id' => $request->session()->get("affiliate.{$event->id}"),
            'attribution' => (array) $request->session()->get('checkout.attribution', []),
        ], $request->user());

        if (! $result['success']) {
            return back()->withInput()->with('error', $result['error']);
        }

        $cart->clear($event);

        // Processor methods (card / wallets through Stripe) continue to a secure card page;
        // the payment itself is confirmed by Stripe and our signed webhook, never by this form.
        if (! $isFreeOrder && PaymentMethods::isProcessor($chosenMethod)) {
            try {
                app(StripeConnectService::class)->createPaymentIntent($result['order'], $chosenMethod);

                return redirect()->route('tickets.pay-card', $result['order']);
            } catch (\Throwable $e) {
                report($e);

                return redirect()->route('tickets.show', $result['order'])
                    ->with('error', 'Your order was placed but card payment could not be started. Open the order and try Pay now again.');
            }
        }

        return redirect()->route('tickets.show', $result['order'])
            ->with('success', "Order {$result['order']->order_number} placed.");
    }

    /**
     * Secure card-payment page for a processor order: creates (or reuses) the Stripe
     * PaymentIntent and hands Stripe.js everything it needs. No card data touches us.
     */
    public function payCard(Request $request, Order $order): View|RedirectResponse
    {
        abort_unless($this->orders->isUserAuthorizedForOrder($order, $request->user()), 404);

        if (in_array($order->status, ['paid', 'partially_refunded'], true)) {
            return redirect()->route('tickets.show', $order);
        }
        if (! PaymentMethods::isProcessor((string) $order->method)) {
            return redirect()->route('tickets.show', $order);
        }

        try {
            $intent = app(StripeConnectService::class)
                ->createPaymentIntent($order, (string) $order->method);
        } catch (EventClosedForPurchasesException $e) {
            return redirect()->route('tickets.show', $order)->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('tickets.show', $order)
                ->with('error', 'Card payment is not available right now. You can still pay another way or contact the organizer.');
        }

        $order->loadMissing(['items.menuItem' => fn ($q) => $q->withoutGlobalScopes()]);

        return view('checkout.card-pay', [
            'order' => $order,
            'event' => $order->event()->withoutGlobalScopes()->first(),
            'clientSecret' => $intent['client_secret'],
            'publishableKey' => app(StripeConnectService::class)->publishableKey(),
            'statusUrl' => route('tickets.payment-status', $order),
            'returnUrl' => route('tickets.show', $order),
        ]);
    }

    /** Lightweight JSON poll target for the card-pay page: has the webhook settled the order? */
    public function paymentStatus(Request $request, Order $order): JsonResponse
    {
        abort_unless($this->orders->isUserAuthorizedForOrder($order, $request->user()), 404);
        $order->refresh();

        return response()->json([
            'status' => $order->status,
            'paid' => in_array($order->status, ['paid', 'partially_refunded'], true),
            'amount_paid_minor' => (int) $order->amount_paid_minor,
            'total_minor' => (int) $order->total_minor,
            'currency' => $order->currency,
        ]);
    }

    public function ticket(Request $request, Order $order): View
    {
        $viewer = $request->user();
        $ownsOrder = $this->orders->isUserAuthorizedForOrder($order, $viewer);
        $holdsSplitTicket = ! $ownsOrder && Ticket::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->where('holder_user_id', $viewer->id)
            ->exists();

        // Someone else's order is "not found", not "forbidden": don't confirm it exists.
        abort_unless($ownsOrder || $holdsSplitTicket, 404);

        $order->load([
            'items.menuItem' => fn ($q) => $q->withoutGlobalScopes(),
            'charges',
            'tickets.orderItem',
            'tickets.venueSeat',
            'event' => fn ($q) => $q->withoutGlobalScopes()->with('mediaItems'),
        ]);

        $modificationInfo = $ownsOrder
            ? app(OrderModificationService::class)->modificationInfo($order)
            : ['allowed' => false, 'reason' => null, 'deadline' => null];
        $modifiableFoodItems = $ownsOrder
            ? $order->items->where('line_type', OrderItem::ITEM)->whereNotNull('menu_item_id')->values()
            : collect();
        $availablePickupWindows = ($ownsOrder && $modificationInfo['allowed'] && $order->event)
            ? app(PickupWindowService::class)->forEvent($order->event)
            : collect();

        return view('checkout.ticket', [
            'order' => $order,
            'event' => $order->event,
            'isTicketRecipientOnly' => $holdsSplitTicket,
            'instructions' => $ownsOrder && $order->event ? PaymentOptions::instructionsFor($order->event, (string) $order->method) : null,
            'paymentHandle' => $ownsOrder && $order->event ? PaymentOptions::handleFor($order->event, (string) $order->method) : null,
            'payUrl' => $ownsOrder && PaymentMethods::isProcessor((string) $order->method)
                ? route('tickets.pay-card', $order) : null,
            'statusUrl' => $ownsOrder && PaymentMethods::isProcessor((string) $order->method)
                ? route('tickets.payment-status', $order) : null,
            'invoiceUrl' => $ownsOrder ? route('tickets.invoice', $order) : null,
            'printPassesUrl' => route('tickets.print-passes', $order),
            'joinUrl' => route('tickets.join', $order),
            'streamUrl' => route('tickets.stream', $order),
            'googleWalletUrl' => route('tickets.wallet.google', $order),
            'modificationInfo' => $modificationInfo,
            'modifiableFoodItems' => $modifiableFoodItems,
            'availablePickupWindows' => $availablePickupWindows,
            // Mid-event 1-tap food ordering, offered while the event is on and its kitchen takes orders.
            'quickOrderUrl' => $ownsOrder && $order->event && $order->event->is_ordering_open && $order->event->supports_food_ordering !== false
                && $order->event->starts_at?->isPast() && ! $order->event->ends_at?->isPast()
                && in_array($order->status, QuickOrderService::ATTENDEE_STATUSES, true)
                ? route('events.quick-order', $order->event_id) : null,
            'resale' => $ownsOrder
                ? app(TicketResaleService::class)->summaryFor($order, $request->user())
                : ['enabled' => false, 'eligible' => [], 'listings' => []],
        ]);
    }

    /** Live order status for the ticket page (buyer or holder of a ticket from this order). */
    public function statusStream(Request $request, Order $order): StreamedResponse
    {
        $viewer = $request->user();
        abort_unless($this->orders->isUserAuthorizedForOrder($order, $viewer)
            || Ticket::withoutGlobalScopes()->where('order_id', $order->id)->where('holder_user_id', $viewer->id)->exists(), 404);

        return OrderStatusStream::response($order);
    }

    public function invoice(Request $request, Order $order): View|SymfonyResponse
    {
        abort_unless($this->orders->isUserAuthorizedForOrder($order, $request->user()), 404);
        if ($request->query('format') === 'pdf') {
            return OrderDocuments::invoicePdf($order);
        }
        $order->load(['items', 'charges', 'event' => fn ($q) => $q->withoutGlobalScopes()]);

        return view('checkout.invoice', [
            'order' => $order,
            'event' => $order->event,
            'backUrl' => route('tickets.show', $order),
        ]);
    }

    public function printPasses(Request $request, Order $order): View|SymfonyResponse
    {
        $viewer = $request->user();
        $ownsOrder = $this->orders->isUserAuthorizedForOrder($order, $viewer);
        $holdsSplitTicket = ! $ownsOrder && Ticket::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->where('holder_user_id', $viewer->id)
            ->exists();
        abort_unless($ownsOrder || $holdsSplitTicket, 404);

        $order->load(['tickets.orderItem', 'tickets.venueSeat', 'event' => fn ($q) => $q->withoutGlobalScopes()]);

        if ($request->query('format') === 'pdf' && OrderDocuments::passesArePrintable($order, $order->event)) {
            return OrderDocuments::passesPdf($order, $holdsSplitTicket, (int) $viewer->id);
        }

        return view('checkout.print-passes', [
            'order' => $order,
            'event' => $order->event,
            'isTicketRecipientOnly' => $holdsSplitTicket,
            'backUrl' => route('tickets.show', $order),
        ]);
    }

    public function submitReference(Request $request, Order $order, CustomerPaymentService $payments): RedirectResponse
    {
        abort_unless($this->orders->isUserAuthorizedForOrder($order, $request->user()), 404);
        $data = $request->validate([
            'payment_reference' => ['required', 'string', 'min:3', 'max:100'],
            'sender_name' => ['nullable', 'string', 'max:120'],
        ], ['payment_reference.required' => 'Enter the reference from your bank or app.']);

        try {
            $payments->submitReference($request->user(), $order, $data['payment_reference'], $data['sender_name'] ?? null);
        } catch (OrderPlacementException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Thanks. Your ticket now shows Confirmation submitted until the organizer checks the payment.');
    }

    /**
     * Self-serve Blade order modification before the host's modification cutoff:
     * updates food line quantities/instructions, pickup window and dietary flags.
     */
    public function modifyOrder(Request $request, Order $order, OrderModificationService $modifications): RedirectResponse
    {
        abort_unless($this->orders->isUserAuthorizedForOrder($order, $request->user()), 404);

        $data = $request->validate([
            'items' => ['sometimes', 'array', 'max:60'],
            'items.*.order_item_id' => ['nullable', 'string', 'max:64'],
            'items.*.menu_item_id' => ['nullable', 'string', 'max:64'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:20'],
            'items.*.special_instructions' => ['nullable', 'string', 'max:300'],
            'pickup_window' => ['sometimes', 'nullable', 'string', 'max:11'],
            'dietary_notes' => ['sometimes', 'nullable', 'string', 'max:200'],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        if (array_key_exists('dietary_notes', $data)) {
            // Shoppers type labels ("nut-free", "Gluten free"); the stored tags are snake_case keys (nut_free).
            $rawTags = array_values(array_unique(array_filter(array_map(
                fn (string $tag) => str_replace(['-', ' '], '_', strtolower(trim($tag))),
                explode(',', (string) ($data['dietary_notes'] ?? ''))
            ))));
            $data['dietary_requirements'] = $rawTags;
            unset($data['dietary_notes']);
        }

        try {
            $modifications->modify($request->user(), $order, $data);
        } catch (OrderPlacementException|\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('tickets.show', $order)
            ->with('success', 'Your food order and pickup preferences have been updated.');
    }

    /**
     * Controlled QR replacement / reissue: generates a new 256-bit token + SHA-256 hash and invalidates the old QR.
     */
    public function reissueTicket(Request $request, Order $order): RedirectResponse
    {
        $user = $request->user();
        $canManage = app(OrderOperationsService::class)->capabilities($user, $order)['verify'];
        abort_unless($this->orders->isUserAuthorizedForOrder($order, $user) || $canManage, 404);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $order->reissueTicketToken($user, trim((string) ($data['reason'] ?? '')) ?: 'Ticket holder requested QR replacement');
        } catch (OrderPlacementException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Your ticket QR code has been replaced. Any previous screenshots or copies of the old QR code are now permanently deactivated.');
    }

    /**
     * Immediate server-side ticket QR revocation by the event host or system administrator.
     */
    public function revokeTicket(Request $request, Order $order): RedirectResponse
    {
        $user = $request->user();
        $canManage = app(OrderOperationsService::class)->capabilities($user, $order)['verify'];
        abort_unless($canManage, 403);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        $order->revokeTicketToken($user, trim((string) ($data['reason'] ?? '')) ?: 'Revoked by event organizer');

        return back()->with('success', 'Ticket QR authorization has been revoked on the server.');
    }

    /** Stop the flow for events that can't take orders, with the reason. */
    private function blocked(Event $event): ?RedirectResponse
    {
        if ($event->status !== 'published') {
            abort(404);
        }
        if (! $event->is_ordering_open) {
            return redirect()->route('events.show', $event->id)->with('error', 'The organizer has paused ordering for this event.');
        }
        // Food closing (its preorder deadline or service hours) leaves tickets on sale, and the other way round.
        if (TicketTierCatalog::sellable($event) !== [] && ! $this->hasFood($event)
            && ! collect(TicketTierCatalog::sellable($event))->contains(fn ($tier) => $tier['on_sale'])
            && $this->menu($event)->isNotEmpty()) {
            return redirect()->route('events.show', $event->id)->with('error', $event->foodOrderingState()['reason'] ?? 'Nothing can be ordered for this event right now.');
        }
        if (TicketTierCatalog::sellable($event) === [] && ! $this->hasFood($event)) {
            return redirect()->route('events.show', $event->id)->with('error', 'Nothing is on sale for this event yet.');
        }

        return null;
    }

    /** Food can be ordered now: the host takes food orders, the food plan is open, and something is available. */
    private function hasFood(Event $event): bool
    {
        return $event->supports_food_ordering !== false
            && $event->foodOrderingState()['open']
            && $this->menu($event)->isNotEmpty();
    }

    /** @return Collection<int, MenuItem> active menu items and packages inside their availability window, featured first */
    private function menu(Event $event): Collection
    {
        return MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->where('is_active', true)
            ->orderByDesc('is_featured')->orderBy('sort_order')->orderBy('name')->get()
            ->filter(fn (MenuItem $item) => $item->isAvailableAt())->values();
    }

    /** @return list<array{label: string, route: ?string}> */
    private function steps(Event $event): array
    {
        $steps = [];
        if (TicketTierCatalog::sellable($event) !== []) {
            $steps[] = ['label' => 'Tickets', 'route' => 'checkout.tickets'];
        }
        if ($this->hasFood($event)) {
            $steps[] = ['label' => 'Food', 'route' => 'checkout.food'];
        }
        $steps[] = ['label' => 'Checkout', 'route' => 'checkout.review'];

        return $steps;
    }

    private function cart(Request $request): CheckoutCart
    {
        return new CheckoutCart($request->session());
    }
}
