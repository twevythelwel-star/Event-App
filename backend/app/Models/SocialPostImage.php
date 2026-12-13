<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One image attached to a social post. `imageable` references the stored image record — an event
 * media row, a library photo, or an event (its flyer) — never a copied file.
 */
class SocialPostImage extends Model
{
    public const ROLES = ['primary' => 'Primary image', 'supporting' => 'Supporting image'];

    protected $fillable = ['social_post_id', 'imageable_type', 'imageable_id', 'role', 'sort_order'];

    protected $casts = ['sort_order' => 'integer'];

    /**
     * @return BelongsTo<SocialPost, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(SocialPost::class, 'social_post_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function imageable(): MorphTo
    {
        return $this->morphTo();
    }
}
