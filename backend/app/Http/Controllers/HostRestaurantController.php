<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Organizer;
use App\Models\RestaurantMenuItem;
use App\Models\RestaurantPhoto;
use App\Models\RestaurantProfile;
use App\Models\RestaurantPromotion;
use App\Models\RestaurantReview;
use App\Models\SocialPost;
use App\Models\SocialPostImage;
use App\Models\User;
use App\Services\EventManagementService;
use App\Services\OrderOperationsService;
use App\Services\RestaurantProfileService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The restaurant profile manager: a food-business organizer's own public identity — story, hours,
 * location (with home-based privacy), ordering modes, standing menu, promotions and food photos.
 * Every organizer-scoped record is resolved through manageableOrganizerIds, so a host only ever
 * touches organizers they manage; anything else is a plain 404.
 */
class HostRestaurantController extends Controller
{
    public function __construct(private readonly RestaurantProfileService $restaurants) {}

    public function index(Request $request, string $organizer): View
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $profile = $this->restaurants->profileFor($organizer);
        $operations = app(OrderOperationsService::class);

        // Restaurant orders placed against this profile's standing menu, newest first.
        $orders = Order::withoutGlobalScopes()
            ->where('restaurant_profile_id', $profile->id)
            ->with('items')
            ->latest()
            ->limit(50)
            ->get()
            ->map(function (Order $order) use ($request, $operations) {
                $order->setAttribute('host_capabilities', $operations->capabilitiesFor($request->user(), (string) $order->organizer_id, null));

                return $order;
            });

        return view('host.restaurant', [
            'organizer' => $organizer,
            'profile' => $profile,
            'orders' => $orders,
            'fulfillmentStatuses' => OrderOperationsService::FULFILLMENT_STATUSES,
            'paymentStatuses' => OrderOperationsService::MANUAL_PAYMENT_STATUSES,
            'reviews' => RestaurantReview::where('restaurant_profile_id', $profile->id)
                ->with('user:id,name')->latest()->limit(50)->get(),
            'socialPosts' => SocialPost::where('organizer_id', $organizer->id)->whereNull('event_id')
                ->with('images.imageable')->latest()->limit(20)->get(),
            'socialChannels' => SocialPost::CHANNELS,
            'menuItems' => $organizer->restaurantMenuItems()->orderBy('sort_order')->orderBy('name')->get(),
            'promotions' => $organizer->restaurantPromotions()->orderByDesc('created_at')->get(),
            'photos' => $organizer->restaurantPhotos()->orderBy('sort_order')->get(),
            'days' => RestaurantProfile::DAYS,
            'orderingModes' => RestaurantProfile::ORDERING_MODES,
            'dietaryTags' => RestaurantMenuItem::DIETARY_TAGS,
            'photoKinds' => RestaurantPhoto::KINDS,
            'businessType' => $organizer->businessType(),
            'publicUrl' => route('organizers.show', $organizer->slug),
        ]);
    }

    public function updateProfile(Request $request, string $organizer): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $data = $request->validate($this->profileRules());
        $this->restaurants->updateProfile($organizer, $data);

        return back()->with('status', 'Restaurant profile saved.');
    }

    public function storeMenuItem(Request $request, string $organizer): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $data = $request->validate($this->menuItemRules());
        $this->restaurants->saveMenuItem($organizer, null, $data + ['options' => $this->optionsFromText($data['options_text'] ?? null)], $request->file('photo'));

        return back()->with('status', 'Menu item added.');
    }

    public function updateMenuItem(Request $request, string $organizer, string $item): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $menuItem = $this->menuItem($organizer, $item);
        $data = $request->validate($this->menuItemRules());
        $this->restaurants->saveMenuItem($organizer, $menuItem, $data + ['options' => $this->optionsFromText($data['options_text'] ?? null)], $request->file('photo'));

        return back()->with('status', 'Menu item updated.');
    }

    public function destroyMenuItem(Request $request, string $organizer, string $item): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $this->restaurants->deleteMenuItem($this->menuItem($organizer, $item));

        return back()->with('status', 'Menu item removed.');
    }

    public function storePromotion(Request $request, string $organizer): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $data = $request->validate($this->promotionRules());
        $this->restaurants->savePromotion($organizer, null, $data);

        return back()->with('status', 'Promotion added.');
    }

    public function updatePromotion(Request $request, string $organizer, string $promotion): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $model = $this->promotion($organizer, $promotion);
        $data = $request->validate($this->promotionRules());
        $this->restaurants->savePromotion($organizer, $model, $data);

        return back()->with('status', 'Promotion updated.');
    }

    public function destroyPromotion(Request $request, string $organizer, string $promotion): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $this->restaurants->deletePromotion($this->promotion($organizer, $promotion));

        return back()->with('status', 'Promotion removed.');
    }

    public function storePhoto(Request $request, string $organizer): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $data = $request->validate([
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'caption' => ['nullable', 'string', 'max:190'],
            'kind' => ['nullable', 'string', 'in:'.implode(',', array_keys(RestaurantPhoto::KINDS))],
        ]);
        $this->restaurants->storePhoto($organizer, $request->file('photo'), $data['caption'] ?? null, $data['kind'] ?? 'gallery');

        return back()->with('status', 'Photo added to the gallery.');
    }

    public function updateOrderPayment(Request $request, string $organizer, string $order): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $orderModel = $this->restaurantOrder($organizer, $order);
        $data = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', OrderOperationsService::MANUAL_PAYMENT_STATUSES)],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'rejection_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            app(OrderOperationsService::class)->updatePaymentStatus($request->user(), $orderModel, $data);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }

        return back()->with('status', 'Payment status updated for order '.$orderModel->order_number.'.');
    }

    public function updateOrderFulfillment(Request $request, string $organizer, string $order): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $orderModel = $this->restaurantOrder($organizer, $order);
        $data = $request->validate([
            'fulfillment_status' => ['required', 'string', 'in:'.implode(',', OrderOperationsService::FULFILLMENT_STATUSES)],
        ]);

        try {
            app(OrderOperationsService::class)->updateFulfillmentStatus($request->user(), $orderModel, $data['fulfillment_status']);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }

        return back()->with('status', 'Order '.$orderModel->order_number.' updated.');
    }

    public function toggleReview(Request $request, string $organizer, string $review): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $profile = $this->restaurants->profileFor($organizer);
        $reviewModel = RestaurantReview::where('restaurant_profile_id', $profile->id)->findOrFail($review);
        $reviewModel->forceFill([
            'is_visible' => ! $reviewModel->is_visible,
            'moderated_at' => now(),
            'moderated_by' => $request->user()->id,
        ])->save();

        return back()->with('status', $reviewModel->is_visible ? 'Review is visible again.' : 'Review hidden from your public page.');
    }

    public function respondReview(Request $request, string $organizer, string $review): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $profile = $this->restaurants->profileFor($organizer);
        $reviewModel = RestaurantReview::where('restaurant_profile_id', $profile->id)->findOrFail($review);
        $data = $request->validate(['host_response' => ['required', 'string', 'min:2', 'max:2000']]);
        $reviewModel->forceFill([
            'host_response' => trim($data['host_response']),
            'responded_at' => now(),
            'responded_by' => $request->user()->id,
        ])->save();

        return back()->with('status', 'Response posted.');
    }

    public function storeSocialPost(Request $request, string $organizer): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $data = $request->validate([
            'channel' => ['required', 'string', 'in:'.implode(',', array_keys(SocialPost::CHANNELS))],
            'caption' => ['required', 'string', 'min:2', 'max:2200'],
            'photo_ids' => ['nullable', 'array', 'max:10'],
            'photo_ids.*' => ['string', 'max:60'],
        ]);

        $photos = RestaurantPhoto::where('organizer_id', $organizer->id)
            ->whereIn('id', (array) ($data['photo_ids'] ?? []))->get()->keyBy('id');

        $post = SocialPost::create([
            'organizer_id' => $organizer->id,
            'event_id' => null,
            'created_by' => $request->user()->id,
            'channel' => $data['channel'],
            'caption' => trim($data['caption']),
            'status' => 'draft',
        ]);

        foreach ($photos->values() as $i => $photo) {
            SocialPostImage::create([
                'social_post_id' => $post->id,
                'imageable_type' => $photo->getMorphClass(),
                'imageable_id' => $photo->id,
                'role' => $i === 0 ? 'primary' : 'supporting',
                'sort_order' => $i,
            ]);
        }

        return back()->with('status', 'Post saved as a draft.');
    }

    public function submitSocialPost(Request $request, string $organizer, string $post): RedirectResponse
    {
        $postModel = $this->socialPost($request, $organizer, $post);
        abort_unless($postModel->status === 'draft', 422);
        $postModel->forceFill(['status' => 'pending_approval'])->save();

        return back()->with('status', 'Post submitted for approval.');
    }

    public function scheduleSocialPost(Request $request, string $organizer, string $post): RedirectResponse
    {
        $postModel = $this->socialPost($request, $organizer, $post);
        abort_unless($postModel->isPublishable(), 422);
        $data = $request->validate(['scheduled_at' => ['required', 'date', 'after:now']]);
        $postModel->forceFill([
            'status' => 'scheduled',
            'scheduled_at' => $data['scheduled_at'],
        ])->save();

        return back()->with('status', 'Post scheduled.');
    }

    public function destroySocialPost(Request $request, string $organizer, string $post): RedirectResponse
    {
        $postModel = $this->socialPost($request, $organizer, $post);
        abort_unless(in_array($postModel->status, ['draft', 'pending_approval'], true), 422);
        $postModel->delete();

        return back()->with('status', 'Post deleted.');
    }

    /** A restaurant marketing post (event_id null) belonging to a manageable organizer, or 404. */
    private function socialPost(Request $request, string $organizerId, string $postId): SocialPost
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizerId);

        return SocialPost::where('organizer_id', $organizer->id)->whereNull('event_id')->findOrFail($postId);
    }

    public function destroyPhoto(Request $request, string $organizer, string $photo): RedirectResponse
    {
        $organizer = $this->manageableOrganizer($request->user(), $organizer);
        $model = RestaurantPhoto::where('organizer_id', $organizer->id)->findOrFail($photo);
        $this->restaurants->deletePhoto($model);

        return back()->with('status', 'Photo removed.');
    }

    /** The organizer this host may manage, or 404 — never confirm a record exists outside their scope. */
    private function manageableOrganizer(User $user, string $organizerId): Organizer
    {
        $ids = app(EventManagementService::class)->manageableOrganizerIds($user);
        $organizer = $ids === null
            ? Organizer::find($organizerId)
            : Organizer::whereIn('id', $ids)->find($organizerId);
        abort_unless($organizer !== null && $organizer->isFoodBusiness(), 404);

        return $organizer;
    }

    private function menuItem(Organizer $organizer, string $itemId): RestaurantMenuItem
    {
        return RestaurantMenuItem::where('organizer_id', $organizer->id)->findOrFail($itemId);
    }

    private function promotion(Organizer $organizer, string $promotionId): RestaurantPromotion
    {
        return RestaurantPromotion::where('organizer_id', $organizer->id)->findOrFail($promotionId);
    }

    /** A restaurant order belonging to this organizer's profile, or 404. */
    private function restaurantOrder(Organizer $organizer, string $orderId): Order
    {
        $profile = $this->restaurants->profileFor($organizer);

        return Order::withoutGlobalScopes()
            ->where('restaurant_profile_id', $profile->id)
            ->findOrFail($orderId);
    }

    /** @return array<string, mixed> */
    private function profileRules(): array
    {
        $time = ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];

        return [
            'tagline' => ['nullable', 'string', 'max:160'],
            'story' => ['nullable', 'string', 'max:5000'],
            'cuisine_focus' => ['nullable', 'string', 'max:120'],
            'year_established' => ['nullable', 'integer', 'min:1900', 'max:'.((int) now()->addYear()->format('Y') + 1)],
            'hours' => ['nullable', 'array'],
            'hours.*.open' => $time,
            'hours.*.close' => $time,
            'hours.*.closed' => ['nullable', 'boolean'],
            'street_address' => ['nullable', 'string', 'max:190'],
            'address_line2' => ['nullable', 'string', 'max:190'],
            'city' => ['nullable', 'string', 'max:80'],
            'region' => ['nullable', 'string', 'max:80'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'show_address' => ['nullable', 'boolean'],
            'ordering_modes' => ['nullable', 'array'],
            'ordering_modes.*' => ['string', 'in:'.implode(',', RestaurantProfile::ORDERING_MODES)],
            'pickup_instructions' => ['nullable', 'string', 'max:2000'],
            'delivery_notes' => ['nullable', 'string', 'max:2000'],
            'preorder_note' => ['nullable', 'string', 'max:2000'],
            'food_permit_reference' => ['nullable', 'string', 'max:120'],
            'is_published' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function menuItemRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['required', 'numeric', 'min:0', 'max:100000'],
            'category' => ['nullable', 'string', 'max:60'],
            'portion_size' => ['nullable', 'string', 'max:80'],
            'dietary_tags' => ['nullable', 'array'],
            'dietary_tags.*' => ['string', 'in:'.implode(',', RestaurantMenuItem::DIETARY_TAGS)],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'photo_alt_text' => ['nullable', 'string', 'max:190'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            // Extras customers can add: one per line, "Name | price" (e.g. "Extra jerk sauce | 1.50").
            'options_text' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /**
     * Parse the extras textarea into the options array saveMenuItem expects.
     *
     * @return list<array{name: string, price: string}>
     */
    private function optionsFromText(?string $text): array
    {
        $options = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line, 2));
            $name = $parts[0] ?? '';
            $price = $parts[1] ?? '0';
            if ($name !== '') {
                $options[] = ['name' => $name, 'price' => $price];
            }
        }

        return $options;
    }

    /** @return array<string, mixed> */
    private function promotionRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'promo_label' => ['nullable', 'string', 'max:80'],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'days_of_week' => ['nullable', 'array'],
            'days_of_week.*' => ['string', 'in:'.implode(',', RestaurantPromotion::WEEKDAYS)],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
