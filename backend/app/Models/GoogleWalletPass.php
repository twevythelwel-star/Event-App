<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Google Wallet object issued for one order's ticket (the "Save to Google Wallet" pass). */
class GoogleWalletPass extends Model
{
    use HasUuids;

    public const ACTIVE = 'active';

    public const VOIDED = 'voided';

    protected $fillable = ['order_id', 'user_id', 'class_id', 'object_id', 'status', 'last_synced_at'];

    protected $casts = ['last_synced_at' => 'datetime'];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
