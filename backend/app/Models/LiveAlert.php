<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LiveAlert extends Model
{
    use HasUuids;

    public const SEVERITIES = ['info', 'warning', 'critical'];

    protected $fillable = [
        'organizer_id',
        'event_id',
        'type',
        'severity',
        'message',
        'context',
        'resolved_at',
    ];

    protected $casts = [
        'context' => 'array',
        'resolved_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }
}
