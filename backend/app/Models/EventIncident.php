<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventIncident extends Model
{
    use BelongsToTenant, HasUuids;

    public const TYPES = [
        'medical' => 'Medical', 'security' => 'Security', 'fire' => 'Fire / hazardous',
        'lost_child' => 'Lost or separated attendee', 'weather' => 'Weather', 'other' => 'Other',
    ];

    public const SEVERITIES = ['info' => 'Information', 'watch' => 'Watch', 'warning' => 'Warning', 'critical' => 'Critical'];

    protected $fillable = [
        'organizer_id', 'event_id', 'type', 'severity', 'location', 'description',
        'reported_by', 'status', 'resolved_by', 'resolved_at',
    ];

    protected $casts = ['resolved_at' => 'datetime'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst(str_replace('_', ' ', (string) $this->type));
    }
}
