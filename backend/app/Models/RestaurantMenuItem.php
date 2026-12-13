<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\MediaStorageService;
use App\Support\Money;
use App\Support\ResponsiveImage;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dish on a restaurant's standing menu — separate from event MenuItems, which belong to a
 * single event. The photo is stored through MediaStorageService and served by the media route.
 */
class RestaurantMenuItem extends Model
{
    use HasUuids;

    public const DIETARY_TAGS = ['vegetarian', 'vegan', 'gluten_free', 'halal', 'spicy', 'local_favourite'];

    protected $fillable = [
        'organizer_id', 'name', 'description', 'price_minor', 'currency', 'category',
        'portion_size', 'dietary_tags', 'options', 'photo_path', 'photo_variants', 'photo_width',
        'photo_height', 'photo_alt_text', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'price_minor' => 'integer',
        'dietary_tags' => 'array',
        'options' => 'array',
        'photo_variants' => 'array',
        'photo_width' => 'integer',
        'photo_height' => 'integer',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * @return BelongsTo<Organizer, $this>
     */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    public function formattedPrice(): string
    {
        return Money::formatMinor($this->price_minor, $this->currency ?: 'USD');
    }

    public function hasPhoto(): bool
    {
        return MediaStorageService::isStoredPath($this->photo_path);
    }

    public function responsiveImage(): ?ResponsiveImage
    {
        if (! $this->hasPhoto()) {
            return null;
        }

        return ResponsiveImage::forRestaurantMenuItem($this);
    }
}
