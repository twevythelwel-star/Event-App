<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsOtpCode extends Model
{
    use HasUuids;

    protected $table = 'sms_otp_codes';

    protected $fillable = [
        'user_id',
        'phone_e164',
        'code_hash',
        'attempts',
        'expires_at',
        'consumed_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'attempts' => 0,
        'consumed_at' => null,
    ];

    protected $casts = [
        'user_id' => 'integer',
        'attempts' => 'integer',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isUsable(): bool
    {
        return $this->consumed_at === null
            && $this->attempts < 5
            && $this->expires_at->isFuture();
    }
}
