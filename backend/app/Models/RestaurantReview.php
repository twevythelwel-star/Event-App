<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer's review of a restaurant. Signed-in customers only; when the reviewer has a
 * paid order at this restaurant the review is marked a verified purchase and links to it.
 * Hosts moderate visibility from their restaurant page.
 */
class RestaurantReview extends Model
{
    use HasUuids;

    protected $fillable = [
        'restaurant_profile_id', 'organizer_id', 'user_id', 'order_id',
        'rating', 'title', 'body', 'customer_name',
        'is_verified_purchase', 'is_visible', 'host_response', 'responded_at', 'responded_by',
        'moderated_at', 'moderated_by',
    ];

    protected $casts = [
        'rating' => 'integer',
        'is_verified_purchase' => 'boolean',
        'is_visible' => 'boolean',
        'responded_at' => 'datetime',
        'moderated_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<RestaurantProfile, $this>
     */
    public function restaurantProfile(): BelongsTo
    {
        return $this->belongsTo(RestaurantProfile::class);
    }

    /**
     * @return BelongsTo<Organizer, $this>
     */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Whether the reviewer has a paid restaurant order here (verified purchase). */
    public static function verifiedOrderFor(RestaurantProfile $profile, User $user): ?Order
    {
        return Order::withoutGlobalScopes()
            ->where('restaurant_profile_id', $profile->id)
            ->where('user_id', $user->id)
            ->whereIn('status', ['paid', 'partially_refunded'])
            ->latest()
            ->first();
    }
}
