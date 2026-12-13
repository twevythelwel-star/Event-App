<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A food business's dedicated public profile, one per organizer. Hours are stored as
 * {"mon":{"open":"09:00","close":"17:00"},"tue":{"closed":true},...}; ordering_modes is a subset
 * of pickup/delivery/preorder. show_address=false keeps the street address private — always the
 * default for home-based businesses.
 */
class RestaurantProfile extends Model
{
    use HasUuids;

    public const ORDERING_MODES = ['pickup', 'delivery', 'preorder'];

    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    protected $fillable = [
        'organizer_id', 'tagline', 'story', 'cuisine_focus', 'year_established', 'hours',
        'street_address', 'address_line2', 'city', 'region', 'postal_code', 'country_code',
        'show_address', 'ordering_modes', 'pickup_instructions', 'delivery_notes', 'preorder_note',
        'food_permit_reference', 'is_published',
    ];

    protected $casts = [
        'hours' => 'array',
        'ordering_modes' => 'array',
        'year_established' => 'integer',
        'show_address' => 'boolean',
        'is_published' => 'boolean',
    ];

    /**
     * @return BelongsTo<Organizer, $this>
     */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    public function isHomeBased(): bool
    {
        return $this->organizer?->businessType()?->isHomeBased() ?? false;
    }

    /** The street address is public only when the business opted in and it is not hidden. */
    public function publicStreetAddress(): ?string
    {
        if (! $this->show_address) {
            return null;
        }

        return trim(implode(', ', array_filter([$this->street_address, $this->address_line2])));
    }

    /** City/region is the public location when the street address stays private. */
    public function publicLocality(): string
    {
        return trim(implode(', ', array_filter([$this->city, $this->region, $this->postal_code])));
    }

    /** Ordering modes the business accepts, in display order. */
    public function orderingModes(): array
    {
        $modes = array_values(array_intersect(self::ORDERING_MODES, (array) ($this->ordering_modes ?? [])));

        return array_values(array_intersect(self::ORDERING_MODES, $modes));
    }

    /** Whether ordering mode $mode (pickup|delivery|preorder) is offered. */
    public function offersOrdering(string $mode): bool
    {
        return in_array($mode, $this->orderingModes(), true);
    }

    /**
     * Opening hours for a day key, or null when the day has no usable hours.
     *
     * @return array{open: string, close: string}|null
     */
    public function hoursFor(string $day): ?array
    {
        $entry = (array) ($this->hours[$day] ?? []);
        $open = $entry['open'] ?? null;
        $close = $entry['close'] ?? null;

        return is_string($open) && is_string($close) && $open !== '' && $close !== ''
            ? ['open' => $open, 'close' => $close]
            : null;
    }
}
