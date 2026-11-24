<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventEmergencyProfile extends Model
{
    use HasUuids;

    protected $fillable = ['event_id', 'organizer_id', 'contacts', 'assembly_points', 'plan', 'updated_by'];

    protected $casts = ['contacts' => 'array', 'assembly_points' => 'array'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
