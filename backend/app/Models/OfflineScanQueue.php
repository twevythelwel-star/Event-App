<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A provisional offline gate scan awaiting (or having completed) server reconciliation.
 *
 * Lifecycle: pending → applied | replayed | conflict | rejected | error.
 * Conflicts are never auto-resolved silently; they carry a resolution code that
 * surfaces in audit logs and the offline status endpoint for supervisor review.
 */
class OfflineScanQueue extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_REPLAYED = 'replayed';

    public const STATUS_CONFLICT = 'conflict';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_ERROR = 'error';

    protected $table = 'offline_scan_queue';

    protected $fillable = [
        'client_scan_id',
        'event_id',
        'order_id',
        'user_id',
        'device_id',
        'manifest_version',
        'token_hash',
        'client_scanned_at',
        'synced_at',
        'status',
        'resolution',
        'rejection_reason',
        'sync_attempts',
        'next_retry_at',
        'last_error',
    ];

    protected $casts = [
        'client_scanned_at' => 'datetime',
        'synced_at' => 'datetime',
        'next_retry_at' => 'datetime',
        'sync_attempts' => 'integer',
    ];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING || $this->status === self::STATUS_ERROR;
    }
}
