<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventEmergencyAnnouncement extends Model
{
    use BelongsToTenant, HasUuids;

    public const UPDATED_AT = null;

    public const SEVERITIES = ['info' => 'Information', 'watch' => 'Heads up', 'warning' => 'Warning', 'critical' => 'Emergency'];

    public const AUDIENCES = ['all' => 'Staff & attendees', 'staff' => 'Staff only', 'attendees' => 'Attendees only'];

    protected $fillable = ['organizer_id', 'event_id', 'severity', 'title', 'message', 'audience', 'created_by'];

    protected $casts = ['created_at' => 'datetime'];

    /**
     * @return HasMany<EventEmergencyAck, $this>
     */
    public function acks(): HasMany
    {
        return $this->hasMany(EventEmergencyAck::class, 'announcement_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return Collection<int, self> announcements still relevant: last 12 hours, newest first */
    public static function activeForEvent(string $eventId, ?string $audience = null): Collection
    {
        return static::where('event_id', $eventId)
            ->where('created_at', '>=', now()->subHours(12))
            ->when($audience, fn ($q) => $q->whereIn('audience', [$audience, 'all']))
            ->latest('created_at')->limit(5)->get();
    }

    public function severityLabel(): string
    {
        return self::SEVERITIES[$this->severity] ?? ucfirst((string) $this->severity);
    }
}
