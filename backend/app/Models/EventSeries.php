<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A recurring event: one schedule definition that generates a draft event per occurrence.
 * Occurrence events keep their own lifecycle (draft → published) and link back via events.event_series_id.
 */
class EventSeries extends Model
{
    use BelongsToTenant, HasFactory, HasUuids;

    public const FREQUENCIES = [
        'weekly' => 'Every week',
        'biweekly' => 'Every two weeks',
        'monthly' => 'Every month',
    ];

    public const STATUSES = ['active', 'paused', 'cancelled'];

    /** Never generate more occurrences than this in one run, whatever the host enters. */
    public const MAX_OCCURRENCES = 52;

    protected $fillable = [
        'organizer_id',
        'template_event_id',
        'title',
        'frequency',
        'timezone',
        'first_occurrence_date',
        'end_date',
        'occurrences_count',
        'status',
    ];

    protected $casts = [
        'first_occurrence_date' => 'date',
        'end_date' => 'date',
        'occurrences_count' => 'integer',
    ];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function templateEvent(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'template_event_id');
    }

    /**
     * The events generated from this series (drafts, published, cancelled — all of them).
     *
     * @return HasMany<Event, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class, 'event_series_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function frequencyLabel(): string
    {
        return self::FREQUENCIES[$this->frequency] ?? $this->frequency;
    }
}
