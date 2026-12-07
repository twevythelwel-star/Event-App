<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Translated event content for one declared language (events.languages entries are locale codes like "es" or "ht"). */
class EventTranslation extends Model
{
    use HasUuids;

    protected $fillable = ['event_id', 'locale', 'title', 'summary', 'description', 'venue_instructions'];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScopes();
    }
}
