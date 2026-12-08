<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only record of an order's payment and fulfillment status at a point in time.
 * Written automatically by Order's model hooks whenever status or fulfillment_status changes.
 */
class OrderStatusHistory extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'status',
        'fulfillment_status',
        'note',
        'changed_by',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id')->withoutGlobalScopes();
    }
}
