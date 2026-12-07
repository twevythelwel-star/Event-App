<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventEmergencyProfile extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['event_id', 'organizer_id', 'contacts', 'assembly_points', 'plan', 'updated_by'];

    protected $casts = ['contacts' => 'array', 'assembly_points' => 'array'];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
