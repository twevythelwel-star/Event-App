<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One pickup slot for an event's food orders, mirrored from the host's food_pickup_windows
 * configuration by PickupWindowService. Orders keep the "HH:MM-HH:MM" key in orders.pickup_window
 * and link here through orders.pickup_window_id.
 */
class PickupWindow extends Model
{
    use BelongsToTenant, HasFactory, HasUuids;

    protected $fillable = [
        'organizer_id',
        'event_id',
        'key',
        'start_time',
        'end_time',
        'max_orders',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'max_orders' => 'integer',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'pickup_window_id');
    }

    /**
     * Orders already holding this slot. The legacy string key is matched too, so orders placed
     * before pickup_window_id existed still count against capacity.
     */
    public function ordersPlaced(): int
    {
        return Order::withoutGlobalScopes()
            ->where('event_id', $this->event_id)
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->where(function ($q) {
                $q->where('pickup_window_id', $this->id)->orWhere('pickup_window', $this->key);
            })
            ->count();
    }

    public function remainingCapacity(): ?int
    {
        if (! $this->max_orders) {
            return null; // uncapped
        }

        return max(0, $this->max_orders - $this->ordersPlaced());
    }

    public function hasCapacity(): bool
    {
        $remaining = $this->remainingCapacity();

        return $remaining === null || $remaining > 0;
    }

    /** "18:30"–"19:30" style label for messages. */
    public function label(): string
    {
        $fmt = fn (string $t) => Carbon::createFromFormat('H:i', $t)->format('g:i A');

        return $fmt($this->start_time).'–'.$fmt($this->end_time);
    }
}
