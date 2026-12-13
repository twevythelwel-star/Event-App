<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Organizer;
use App\Models\RestaurantReview;
use App\Support\DirectoryListing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Customer reviews of a restaurant's public profile. Signed-in customers only — one review
 * per customer per restaurant, editable by resubmitting. A paid order at the restaurant
 * marks the review a verified purchase.
 */
class RestaurantReviewController extends Controller
{
    public function store(Request $request, string $slug): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $organizer = Organizer::where('slug', $slug)->where('slug', '!=', DirectoryListing::ORGANIZER_SLUG)
            ->where('status', 'active')->firstOrFail();
        $profile = $organizer->restaurantProfile;
        abort_unless($profile?->is_published, 404);

        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['nullable', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:5000'],
        ]);

        $verifiedOrder = RestaurantReview::verifiedOrderFor($profile, $user);

        RestaurantReview::updateOrCreate(
            ['restaurant_profile_id' => $profile->id, 'user_id' => $user->id],
            [
                'organizer_id' => $organizer->id,
                'order_id' => $verifiedOrder?->id,
                'rating' => (int) $data['rating'],
                'title' => trim((string) ($data['title'] ?? '')) ?: null,
                'body' => trim((string) ($data['body'] ?? '')) ?: null,
                'customer_name' => $user->name,
                'is_verified_purchase' => $verifiedOrder !== null,
            ]
        );

        return back()->with('status', 'Thanks — your review was posted.');
    }
}
