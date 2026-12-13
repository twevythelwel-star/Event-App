<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A report filed by a signed-in user against one of an event's images: its flyer, a gallery/cover/venue
 * photo (event_media) or a menu item photo. Filing a report hides the image from the public until an
 * administrator restores it or upholds the report.
 */
class ImageReport extends Model
{
    use HasUuids;

    public const KINDS = ['flyer', 'gallery', 'menu'];

    public const STATUSES = ['pending_review', 'restored', 'upheld'];

    protected $fillable = [
        'reporter_id', 'event_id', 'kind', 'target_id', 'reason',
        'status', 'reviewed_by', 'reviewed_at', 'resolution_note',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending_review';
    }
}
