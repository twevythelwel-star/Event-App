<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An organizer's outbound webhook endpoint (see OrganizerWebhookService).
 *
 * @property string $id
 * @property string $organizer_id
 * @property string $url
 * @property string $secret
 * @property list<string> $events
 * @property bool $is_active
 * @property int $consecutive_failures
 * @property Carbon|null $last_delivered_at
 * @property Carbon|null $disabled_at
 */
class OrganizerWebhook extends Model
{
    use HasUuids;

    protected $fillable = ['organizer_id', 'created_by', 'url', 'secret', 'events', 'is_active', 'consecutive_failures',
        'last_delivered_at', 'disabled_at'];

    protected $hidden = ['secret'];

    protected $casts = [
        'secret' => 'encrypted',
        'events' => 'array',
        'is_active' => 'boolean',
        'consecutive_failures' => 'integer',
        'last_delivered_at' => 'datetime',
        'disabled_at' => 'datetime',
    ];

    /**
     * @return HasMany<OrganizerWebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(OrganizerWebhookDelivery::class, 'webhook_id');
    }

    public function wants(string $eventType): bool
    {
        return in_array($eventType, (array) $this->events, true);
    }
}
