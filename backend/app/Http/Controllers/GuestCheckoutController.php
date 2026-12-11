<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\MenuItem;
use App\Payments\PaymentMethods;
use App\Services\Checkout\CheckoutCart;
use App\Services\Checkout\DiscountService;
use App\Services\Checkout\OrderQuoteService;
use App\Services\Checkout\PaymentOptions;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\Events\SeatingService;
use App\Services\OrderPlacementException;
use App\Services\OrderPlacementService;
use App\Services\Payments\StripeConnectService;
use App\Services\PriceCalculationService;
use App\Support\ImageSubjects;
use App\Support\ResponsiveImage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Guest checkout: tickets and simple food orders without an account.
 *
 * The flow mirrors the signed-in checkout (choose → review → place) but keeps its
 * own session keys so it never mixes with an account cart. Guests give a name,
 * email and phone up front; the order gets a private tracking link (hashed token)
 * by email and on the confirmation page. Signed-in users are sent to the normal
 * checkout instead.
 */
class GuestCheckoutController extends Controller
{
    public function __construct(
        private readonly OrderQuoteService $quotes,
        private readonly OrderPlacementService $orders,
    ) {}

    public function show(Request $request, Event $event): View|RedirectResponse
    {
        if ($redirect = $this->guard($request, $event)) {
            return $redirect;
        }

        return view('checkout.guest', [
            'event' => $event,
            'tiers' => TicketTierCatalog::sellable($event),
            'food' => $this->guestFood($event),
            'windows' => $event->pickupWindows(),
            'deliveryOffered' => $event->food_fulfillment === 'pickup_and_delivery',
            'dietaryTags' => MenuItem::DIETARY_TAGS,
            'methods' => PaymentOptions::forEvent($event),
            'guest' => $this->guestDetails($request, $event),
            'cart' => $this->cart($request)->get($event),
            'steps' => $this->steps($event),
        ]);
    }

    /** Validate the whole form, keep the choices in the session cart, continue to review. */
    public function save(Request $request, Event $event): RedirectResponse
    {
        if ($redirect = $this->guard($request, $event)) {
            return $redirect;
        }

        $data = $request->validate([
            'tiers' => ['nullable', 'array'],
            'tiers.*' => ['integer', 'min:0', 'max:100'],
            'items' => ['nullable', 'array'],
            'items.*' => ['integer', 'min:0', 'max:20'],
            'guest_name' => ['required', 'string', 'min:2', 'max:120'],
            'guest_email' => ['required', 'email', 'max:190'],
            'guest_phone' => ['required', 'string', 'min:7', 'max:30'],
            'method' => ['nullable', 'string', 'max:32'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'food.method' => ['nullable', 'in:pickup,delivery'],
            'food.pickup_window' => ['nullable', 'string', 'max:11'],
            'food.delivery_location' => ['nullable', 'string', 'max:160'],
            'food.dietary' => ['nullable', 'array', 'max:20'],
            'food.dietary.*' => ['string', 'max:40'],
        ]);

        // Only sellable tiers and guest-orderable food may enter the cart.
        $sellableIds = collect(TicketTierCatalog::sellable($event))->keyBy('id');
        $chosenTiers = [];
        foreach ($data['tiers'] ?? [] as $tierId => $quantity) {
            if ((int) $quantity > 0 && $sellableIds->has((string) $tierId)) {
                $chosenTiers[(string) $tierId] = (int) $quantity;
            }
        }

        $foodIds = $this->guestFood($event)->keyBy('id');
        $chosenItems = [];
        foreach ($data['items'] ?? [] as $itemId => $quantity) {
            if ((int) $quantity > 0 && $foodIds->has((string) $itemId)) {
                $chosenItems[(string) $itemId] = ['quantity' => (int) $quantity];
            }
        }

        $cart = $this->cart($request);
        $cart->setTiers($event, $chosenTiers);
        $cart->setItems($event, $chosenItems);
        $cart->setPackages($event, []);
        $cart->setDiscountCode($event, null);

        if ($chosenItems !== []) {
            $cart->setFood($event, array_filter([
                'method' => ($data['food']['method'] ?? 'pickup') === 'delivery' ? 'delivery' : 'pickup',
                'pickup_window' => $data['food']['pickup_window'] ?? null,
                'delivery_location' => trim((string) ($data['food']['delivery_location'] ?? '')) ?: null,
                'dietary' => array_values(array_unique(array_filter(array_map(
                    fn ($v) => strtolower(trim((string) $v)), (array) ($data['food']['dietary'] ?? [])
                )))),
            ], fn ($v) => $v !== null && $v !== []));
        } else {
            $cart->setFood($event, []);
        }

        if ($chosenTiers === [] && $chosenItems === []) {
            return back()->withInput()->with('error', 'Choose at least one ticket or food item to continue.');
        }

        // Payment method is validated against what the event actually offers at review time;
        // remember the choice so the review page can preselect it (free carts default to 'free').
        $previewQuote = $this->quotes->quote($event, $cart->get($event), null);
        $methods = array_column(PaymentOptions::forEvent($event), 'value');
        if ((int) $previewQuote['total_minor'] === 0) {
            $method = 'free';
        } else {
            $method = in_array((string) ($data['method'] ?? ''), $methods, true) ? (string) $data['method'] : (count($methods) === 1 ? $methods[0] : null);
        }

        $request->session()->put($this->detailsKey($event), [
            'name' => trim((string) $data['guest_name']),
            'email' => strtolower(trim((string) $data['guest_email'])),
            'phone' => trim((string) $data['guest_phone']),
            'method' => $method,
            'payment_reference' => trim((string) ($data['payment_reference'] ?? '')) ?: null,
            'sender_name' => trim((string) ($data['sender_name'] ?? '')) ?: null,
        ]);

        return redirect()->route('guest.checkout.review', $event);
    }

    public function review(Request $request, Event $event): View|RedirectResponse
    {
        if ($redirect = $this->guard($request, $event)) {
            return $redirect;
        }
        $cart = $this->cart($request);
        if (! $cart->exists($event) || $this->guestDetails($request, $event) === null) {
            return redirect()->route('guest.checkout.show', $event)
                ->with('error', 'Your guest order is empty or expired. Choose your tickets or food again.');
        }
        $contents = $cart->get($event);

        return view('checkout.guest-review', [
            'event' => $event,
            'quote' => $this->quotes->quote($event, $contents, null),
            'guest' => $this->guestDetails($request, $event),
            'methods' => PaymentOptions::forEvent($event),
            'steps' => $this->steps($event),
        ]);
    }

    /** Apply a discount code to the guest cart (re-checked when the order is placed). */
    public function applyCode(Request $request, Event $event): RedirectResponse
    {
        if ($redirect = $this->guard($request, $event)) {
            return $redirect;
        }
        $data = $request->validate(['discount_code' => ['required', 'string', 'max:40']]);
        $cart = $this->cart($request);
        $contents = $cart->get($event);
        $lines = $this->quotes->quote($event, array_diff_key($contents, ['discount_code' => true]), null)['lines'];
        try {
            $discount = DiscountService::find($event, $data['discount_code'], $lines, null);
        } catch (OrderPlacementException $e) {
            return back()->withErrors(['discount_code' => $e->getMessage()]);
        }
        $cart->setDiscountCode($event, $discount->code);

        return back()->with('status', "Code {$discount->code} applied: ".$discount->summary($event->currency ?: 'USD').'.');
    }

    public function removeCode(Request $request, Event $event): RedirectResponse
    {
        if ($redirect = $this->guard($request, $event)) {
            return $redirect;
        }
        $this->cart($request)->setDiscountCode($event, null);

        return back()->with('status', 'Code removed.');
    }

    public function place(Request $request, Event $event): RedirectResponse
    {
        if ($redirect = $this->guard($request, $event)) {
            return $redirect;
        }
        $data = $request->validate([
            'quoted_total_minor' => ['required', 'integer'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'answers' => ['nullable', 'array', 'max:30'],
            'answers.*' => ['nullable', 'string', 'max:2000'],
            'waiver_accepted' => ['nullable'],
        ]);
        $guest = $this->guestDetails($request, $event);
        if ($guest === null) {
            return redirect()->route('guest.checkout.show', $event)
                ->with('error', 'Your guest details expired. Please enter them again.');
        }
        if ($request->has('payment_reference') || $request->has('sender_name')) {
            if ($request->has('payment_reference')) {
                $guest['payment_reference'] = trim((string) $request->input('payment_reference', '')) ?: null;
            }
            if ($request->has('sender_name')) {
                $guest['sender_name'] = trim((string) $request->input('sender_name', '')) ?: null;
            }
            $request->session()->put($this->detailsKey($event), $guest);
        }

        $cart = $this->cart($request);
        if (! $cart->exists($event)) {
            return redirect()->route('guest.checkout.show', $event)
                ->with('error', 'Your order expired before it was placed. Choose your tickets or food again.');
        }
        $contents = $cart->get($event);
        $quote = $this->quotes->quote($event, $contents, null);

        if ($quote['problems'] !== []) {
            return redirect()->route('guest.checkout.show', $event)->with('error', implode(' ', $quote['problems']));
        }
        if ($quote['total_minor'] !== (int) $data['quoted_total_minor']) {
            return redirect()->route('guest.checkout.review', $event)
                ->with('error', 'Prices changed since you reviewed. Check the new total and place the order again.');
        }
        $isFreeOrder = (int) $quote['total_minor'] === 0;
        $methods = array_column(PaymentOptions::forEvent($event), 'value');
        $chosenMethod = $isFreeOrder ? 'free' : (string) ($guest['method'] ?? '');
        if (! $isFreeOrder && ! in_array($chosenMethod, $methods, true)) {
            return redirect()->route('guest.checkout.review', $event)
                ->with('error', 'Choose how you will pay.');
        }

        // Transfer details only mean something for manual methods; ignore them otherwise.
        $manual = ! $isFreeOrder && PaymentMethods::kind($chosenMethod) === PaymentMethods::MANUAL;

        $result = $this->orders->placeOrder($event, [
            'is_guest' => true,
            'guest_email' => $guest['email'],
            'customer_name' => $guest['name'],
            'customer_phone' => $guest['phone'],
            'email' => $guest['email'],
            'method' => $chosenMethod,
            'payment_reference' => $manual ? $guest['payment_reference'] : null,
            'sender_name' => $manual ? $guest['sender_name'] : null,
            'items' => $this->quotes->toOrderItems($contents),
            'food' => (array) ($contents['food'] ?? []),
            'dietary_requirements' => (array) ($contents['food']['dietary'] ?? []),
            'registration_answers' => (array) ($data['answers'] ?? []),
            'waiver_accepted' => $request->boolean('waiver_accepted'),
            'idempotency_key' => $contents['key'],
            'discount_code' => $contents['discount_code'] ?? null,
            'affiliate_id' => $request->session()->get("affiliate.{$event->id}"),
            'attribution' => (array) $request->session()->get('checkout.attribution', []),
        ]);

        if (! $result['success']) {
            return redirect()->route('guest.checkout.review', $event)->with('error', $result['error']);
        }

        $cart->clear($event);
        $request->session()->forget($this->detailsKey($event));

        // Idempotent replay returns the existing order without a fresh raw token;
        // the buyer's confirmation email still has their private link.
        if (empty($result['guest_token'])) {
            return redirect()->route('events.show', $event->id)
                ->with('success', "Order {$result['order']->order_number} was already placed. Check your email for your order and ticket link.");
        }

        // Processor methods continue to the guest card-pay page; Stripe confirms the payment.
        if (! $isFreeOrder && PaymentMethods::isProcessor($chosenMethod)) {
            try {
                app(StripeConnectService::class)
                    ->createPaymentIntent($result['order'], (string) $guest['method']);
            } catch (\Throwable $e) {
                report($e);

                return redirect()->route('guest.orders.show', [
                    'order' => $result['order']->id,
                    'token' => $result['guest_token'],
                ])->with('error', 'Your order was placed but card payment could not be started. Open your order link and try Pay now again.');
            }

            return redirect()->route('guest.orders.pay', [
                'order' => $result['order']->id,
                'token' => $result['guest_token'],
            ]);
        }

        return redirect()->route('guest.orders.show', [
            'order' => $result['order']->id,
            'token' => $result['guest_token'],
        ])->with('success', "Order {$result['order']->order_number} placed. Save your order link — it is how you track and view your ticket.");
    }

    /**
     * Guests cannot check out when: they are signed in (use the account flow), the
     * event can't sell, or the venue requires picking seats (seat selection needs
     * an account so seats stay attached to a holder).
     */
    private function guard(Request $request, Event $event): ?RedirectResponse
    {
        if ($request->user()) {
            return redirect()->route('checkout.tickets', $event);
        }
        if ($event->status !== 'published') {
            abort(404);
        }
        if (! $event->is_ordering_open) {
            return redirect()->route('events.show', $event->id)->with('error', 'The organizer has paused ordering for this event.');
        }
        if (app(SeatingService::class)->seatSelectionOpen($event)) {
            return redirect()->route('login')->with('error', 'This event offers seat selection at checkout, which needs an account. Sign in or create a free account to continue.');
        }
        if (TicketTierCatalog::sellable($event) === [] && $this->guestFood($event)->isEmpty()) {
            return redirect()->route('events.show', $event->id)->with('error', 'Nothing is on sale for this event yet.');
        }

        return null;
    }

    /**
     * Food guests can order: fixed-price items only (choices, packages and custom amounts need the full menu flow).
     *
     * @return Collection<int, array{id: string, name: string, category: string, price_minor: int, currency: string, available_stock: int|null, max_per_order: int, instructions: bool, image: ResponsiveImage|null, fallback_icon: string}>
     */
    private function guestFood(Event $event): Collection
    {
        if ($event->supports_food_ordering === false || ! $event->foodOrderingState()['open']) {
            return collect();
        }
        $currency = (string) ($event->currency ?: 'USD');

        return MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->where('is_active', true)
            ->where('pricing_type', 'fixed')->orderBy('sort_order')->orderBy('name')->get()
            ->filter(fn (MenuItem $item) => ! $item->isPackage() && $item->isAvailableAt())
            ->map(function (MenuItem $item) use ($currency) {
                try {
                    $price = PriceCalculationService::calculateItemPrice($item, $currency);
                    $unitMinor = (int) $price['final_price_minor'];
                } catch (\Throwable) {
                    $unitMinor = null;
                }

                return [
                    'id' => $item->id,
                    'name' => $item->name,
                    'category' => $item->category,
                    'price_minor' => $unitMinor,
                    'currency' => $currency,
                    'available_stock' => $item->available_stock,
                    'max_per_order' => (int) ($item->max_per_order ?? 0),
                    'instructions' => (bool) $item->allow_special_instructions,
                    'image' => $item->responsiveImage(),
                    'fallback_icon' => ImageSubjects::menuFallback($item)['icon'],
                ];
            })
            ->filter(fn (array $row) => $row['price_minor'] !== null)
            ->values();
    }

    /** @return list<array{label: string, route: ?string}> */
    private function steps(Event $event): array
    {
        // The first guest page combines item choice and contact details; label it for what is on sale.
        $first = TicketTierCatalog::sellable($event) !== [] ? 'Tickets'
            : ($this->guestFood($event)->isNotEmpty() ? 'Food' : 'Order');

        return [
            ['label' => $first, 'route' => 'guest.checkout.show'],
            ['label' => 'Checkout', 'route' => 'guest.checkout.review'],
        ];
    }

    private function guestDetails(Request $request, Event $event): ?array
    {
        $details = $request->session()->get($this->detailsKey($event));

        return is_array($details) && isset($details['email'], $details['name'], $details['phone']) ? $details : null;
    }

    private function detailsKey(Event $event): string
    {
        return 'guest_checkout.'.$event->id;
    }

    private function cart(Request $request): CheckoutCart
    {
        return new CheckoutCart($request->session());
    }
}
