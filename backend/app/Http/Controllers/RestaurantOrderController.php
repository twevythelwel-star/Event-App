<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Organizer;
use App\Models\RestaurantMenuItem;
use App\Models\RestaurantProfile;
use App\Payments\PaymentMethods;
use App\Services\RestaurantOrderingService;
use App\Support\DirectoryListing;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Public restaurant ordering: browse the standing menu, choose pickup/delivery/preorder,
 * pay through the organizer's configured methods. Guests check out with just an email —
 * they get the same private tracking link as event guest orders.
 */
class RestaurantOrderController extends Controller
{
    public function __construct(private readonly RestaurantOrderingService $ordering) {}

    public function create(Request $request, string $slug): View
    {
        [$organizer, $profile] = $this->restaurantFor($slug);

        $currency = (string) ($organizer->default_currency ?: 'USD');

        return view('organizers.order', [
            'organizer' => $organizer,
            'profile' => $profile,
            'menu' => $organizer->restaurantMenuItems()
                ->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()
                ->groupBy(fn (RestaurantMenuItem $item) => $item->category ?: 'Mains'),
            'paymentMethods' => PaymentMethods::availableForOrganizer((string) $organizer->id, $currency),
            'currency' => $currency,
            'idempotencyKey' => (string) Str::uuid(),
            'user' => $request->user(),
        ]);
    }

    public function place(Request $request, string $slug): RedirectResponse
    {
        [$organizer, $profile] = $this->restaurantFor($slug);

        $data = $request->validate([
            'fulfillment_method' => ['required', 'string', 'max:20'],
            'preorder_for' => ['nullable', 'date'],
            'delivery_location' => ['nullable', 'string', 'max:200'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:190'],
            'guest_email' => ['nullable', 'email', 'max:190'],
            'is_guest' => ['nullable', 'boolean'],
            'method' => ['required', 'string', 'max:40'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'dietary_requirements' => ['nullable', 'array'],
            'dietary_requirements.*' => ['string', 'max:40'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.restaurant_menu_item_id' => ['nullable', 'string', 'max:60'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:50'],
            'items.*.options' => ['nullable', 'array', 'max:20'],
            'items.*.options.*' => ['string', 'max:80'],
            'items.*.special_instructions' => ['nullable', 'string', 'max:300'],
        ]);

        // Re-index items so untouched quantity-0 rows are dropped by the service anyway.
        $result = $this->ordering->placeOrder($profile, $data, $request->user());

        if (! ($result['success'] ?? false)) {
            return back()->withInput()->withErrors(['order' => $result['error'] ?? 'Your order could not be placed.']);
        }

        /** @var Order $order */
        $order = $result['order'];

        if (! empty($result['guest_token'])) {
            return redirect()->route('guest.orders.show', [
                'order' => $order->id,
                'token' => $result['guest_token'],
            ])->with('success', 'Order received — track it with your private link.');
        }

        return redirect()->route('tickets.show', $order)->with('success', 'Order received — the restaurant will start preparing it.');
    }

    /**
     * The published, order-taking restaurant profile for a storefront slug, or 404.
     *
     * @return array{0: Organizer, 1: RestaurantProfile}
     */
    private function restaurantFor(string $slug): array
    {
        $organizer = Organizer::where('slug', $slug)->where('slug', '!=', DirectoryListing::ORGANIZER_SLUG)
            ->where('status', 'active')->firstOrFail();

        $profile = $organizer->restaurantProfile;
        abort_unless($profile?->is_published && $profile->orderingModes() !== [], 404);

        return [$organizer, $profile];
    }
}
