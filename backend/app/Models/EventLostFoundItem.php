<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A lost-and-found item logged during an event: stored until claimed or disposed. */
class EventLostFoundItem extends Model
{
    use HasUuids;

    public const STATUSES = ['stored' => 'In storage', 'claimed' => 'Claimed', 'disposed' => 'Disposed of'];

    protected $fillable = ['event_id', 'description', 'found_location', 'found_by_name', 'status',
        'claimant_name', 'claimant_contact', 'notes', 'reported_by', 'resolved_at'];

    protected $casts = ['resolved_at' => 'datetime'];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }
}
