<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One publish attempt of content to an external channel. `publishable` points at the content
 * (a social post today). `provider` and `provider_reference` are only set when a real integration
 * confirms publication — a queued or failed attempt never claims success.
 */
class PublishingRecord extends Model
{
    use HasUuids;

    public const STATUSES = ['queued' => 'Queued', 'publishing' => 'Publishing', 'published' => 'Published', 'failed' => 'Failed'];

    protected $fillable = [
        'publishable_type', 'publishable_id', 'channel', 'status', 'provider',
        'provider_reference', 'response', 'error', 'queued_at', 'attempted_at', 'completed_at',
    ];

    protected $casts = [
        'response' => 'array',
        'queued_at' => 'datetime',
        'attempted_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /**
     * @return MorphTo<Model, $this>
     */
    public function publishable(): MorphTo
    {
        return $this->morphTo();
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }
}
