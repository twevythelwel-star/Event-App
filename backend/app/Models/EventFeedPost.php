<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventFeedPost extends Model
{
    use BelongsToTenant, HasUuids;

    public const KINDS = [
        'general' => 'General update',
        'schedule_change' => 'Schedule change',
        'offer' => 'Special offer',
        'food' => 'Food availability',
        'performer' => 'Performer announcement',
        'parking' => 'Parking & arrival',
        'emergency' => 'Emergency notice',
        'appreciation' => 'Thank-you',
    ];

    protected $fillable = ['organizer_id', 'event_id', 'kind', 'title', 'body', 'is_pinned', 'created_by'];

    protected $casts = ['is_pinned' => 'boolean'];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? ucfirst(str_replace('_', ' ', (string) $this->kind));
    }

    /** @return Collection<int, self> pinned first, then newest; bounded for embedding on public pages */
    public static function forEvent(string $eventId, int $limit = 10): Collection
    {
        return static::where('event_id', $eventId)
            ->orderByDesc('is_pinned')->latest('created_at')->limit($limit)->get();
    }
}
