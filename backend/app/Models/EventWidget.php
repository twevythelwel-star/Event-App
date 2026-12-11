<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An embeddable event widget: the host picks a type and theme once, then pastes the
 * generated snippet into any website. widget_events records impressions/clicks.
 */
class EventWidget extends Model
{
    use HasUuids;

    public const TYPES = ['event_card', 'ticket_button', 'banner'];

    protected $fillable = ['event_id', 'type', 'config', 'is_active'];

    protected $casts = ['config' => 'array', 'is_active' => 'boolean'];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return HasMany<WidgetEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(WidgetEvent::class, 'widget_id');
    }
}
