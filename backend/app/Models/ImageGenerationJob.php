<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One requested promotional-image generation. Status moves queued → processing → completed or
 * failed; `active_key` stays set only while the job is queued/processing so the same event+kind
 * cannot be queued twice at once.
 */
class ImageGenerationJob extends Model
{
    use BelongsToTenant, HasUuids;

    public const KINDS = ['flyer' => 'Event flyer', 'gallery' => 'Gallery photo', 'cover' => 'Cover photo'];

    public const STATUSES = ['queued' => 'Queued', 'processing' => 'Processing', 'completed' => 'Completed', 'failed' => 'Failed'];

    protected $fillable = [
        'organizer_id', 'event_id', 'kind', 'status', 'active_key', 'batch_id',
        'prompt', 'negative_prompt', 'model', 'params', 'result_type', 'result_id',
        'output_path', 'attempts', 'last_error', 'started_at', 'completed_at', 'failed_at', 'requested_by',
    ];

    protected $casts = [
        'params' => 'array',
        'attempts' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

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
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['queued', 'processing'], true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', ['queued', 'processing']);
    }
}
