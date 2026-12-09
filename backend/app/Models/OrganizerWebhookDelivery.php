<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt-tracked delivery of a webhook event. Its id is sent as X-EventBite-Delivery so receivers can dedupe.
 *
 * @property string $id
 * @property string $webhook_id
 * @property string $event_type
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property int|null $response_status
 * @property string|null $error
 */
class OrganizerWebhookDelivery extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    protected $fillable = ['webhook_id', 'event_type', 'payload', 'status', 'attempts', 'response_status', 'error', 'delivered_at'];

    protected $casts = ['payload' => 'array', 'attempts' => 'integer', 'response_status' => 'integer', 'delivered_at' => 'datetime'];

    /**
     * @return BelongsTo<OrganizerWebhook, $this>
     */
    public function webhook(): BelongsTo
    {
        return $this->belongsTo(OrganizerWebhook::class, 'webhook_id');
    }
}
