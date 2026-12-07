<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One tracked widget interaction (impression, click, calendar add) on an embedded widget. */
class WidgetEvent extends Model
{
    use HasUuids;

    protected $fillable = ['event_id', 'widget_id', 'type', 'referrer', 'visitor_hash'];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<EventWidget, $this>
     */
    public function widget(): BelongsTo
    {
        return $this->belongsTo(EventWidget::class, 'widget_id');
    }
}
