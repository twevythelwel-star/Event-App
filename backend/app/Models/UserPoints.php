<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A user's loyalty point balance. One row per user.
 */
class UserPoints extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'points_balance',
        'lifetime_points',
        'points_expire_at',
    ];

    protected $casts = [
        'points_balance' => 'integer',
        'lifetime_points' => 'integer',
        'points_expire_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<RewardTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(RewardTransaction::class, 'user_id', 'user_id');
    }
}
