<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\MediaStorageService;
use App\Support\ResponsiveImage;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A food or venue photo on a restaurant's public gallery. */
class RestaurantPhoto extends Model
{
    use HasUuids;

    public const KINDS = ['gallery' => 'Food & venue photo', 'dish' => 'Dish photo', 'story' => 'Story photo'];

    protected $fillable = [
        'organizer_id', 'path', 'variants', 'width', 'height', 'mime_type', 'caption', 'kind',
        'is_active', 'sort_order',
    ];

    protected $casts = [
        'variants' => 'array',
        'width' => 'integer',
        'height' => 'integer',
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

    public function hasFile(): bool
    {
        return MediaStorageService::isStoredPath($this->path);
    }

    public function responsiveImage(): ?ResponsiveImage
    {
        if (! $this->hasFile()) {
            return null;
        }

        return ResponsiveImage::forRestaurantPhoto($this);
    }
}
