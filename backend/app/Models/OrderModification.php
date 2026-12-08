<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One customer-initiated change to a placed order (quantities, options, pickup window, dietary
 * notes), with the totals before and after so the price recalculation stays auditable.
 */
class OrderModification extends Model
{
    use BelongsToTenant, HasFactory, HasUuids;

    protected $fillable = [
        'organizer_id',
        'order_id',
        'user_id',
        'kind',
        'reason',
        'changes',
        'subtotal_before_minor',
        'total_before_minor',
        'subtotal_after_minor',
        'total_after_minor',
        'currency',
    ];

    protected $casts = [
        'changes' => 'array',
        'subtotal_before_minor' => 'integer',
        'total_before_minor' => 'integer',
        'subtotal_after_minor' => 'integer',
        'total_after_minor' => 'integer',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
