<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** A membership / season / multi-event pass product an organizer sells or issues. */
class EventPassProduct extends Model
{
    use HasUuids;

    protected $fillable = ['organizer_id', 'name', 'description', 'price_minor', 'currency',
        'valid_from', 'valid_until', 'max_redemptions', 'is_active'];

    protected $casts = [
        'price_minor' => 'integer',
        'valid_from' => 'date',
        'valid_until' => 'date',
        'max_redemptions' => 'integer',
        'is_active' => 'boolean',
    ];

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(PassPurchase::class, 'product_id');
    }

    /** Events this pass covers: same organizer, dated inside the validity window. */
    public function coversEvent(Event $event): bool
    {
        if ((string) $event->organizer_id !== (string) $this->organizer_id) {
            return false;
        }
        if (! $event->event_date_iso) {
            return false;
        }
        $day = Carbon::parse($event->event_date_iso)->toDateString();

        return $day >= $this->valid_from->toDateString() && $day <= $this->valid_until->toDateString();
    }
}
