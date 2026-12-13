<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** A special, discount or deal a restaurant promotes on its public profile. */
class RestaurantPromotion extends Model
{
    use HasUuids;

    public const WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    protected $fillable = [
        'organizer_id', 'title', 'description', 'promo_label', 'starts_on', 'ends_on',
        'days_of_week', 'is_active',
    ];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
        'days_of_week' => 'array',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<Organizer, $this>
     */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    /**
     * Active, inside its optional start/end window (inclusive, by date), and — when it names
     * weekdays — running today. "Every Friday" specials stay live all week but only count on Fridays.
     */
    public function isCurrent(?Carbon $on = null): bool
    {
        if (! $this->is_active) {
            return false;
        }
        $on ??= now();
        $today = $on->toDateString();
        if (($this->starts_on !== null && $this->starts_on->toDateString() > $today)
            || ($this->ends_on !== null && $this->ends_on->toDateString() < $today)) {
            return false;
        }
        $days = array_values(array_intersect(self::WEEKDAYS, (array) ($this->days_of_week ?? [])));
        // format('D') gives 'Mon'..'Sun'; lowercased it is the same key as WEEKDAYS.
        if ($days !== [] && ! in_array(strtolower($on->format('D')), $days, true)) {
            return false;
        }

        return true;
    }

    /** Short label for the recurring days, e.g. "Fridays" or "Fri & Sat". */
    public function daysLabel(): ?string
    {
        $days = array_values(array_intersect(self::WEEKDAYS, (array) ($this->days_of_week ?? [])));
        if ($days === []) {
            return null;
        }
        $names = ['mon' => 'Mondays', 'tue' => 'Tuesdays', 'wed' => 'Wednesdays', 'thu' => 'Thursdays', 'fri' => 'Fridays', 'sat' => 'Saturdays', 'sun' => 'Sundays'];

        return implode(' & ', array_map(fn ($d) => $names[$d] ?? $d, $days));
    }
}
