<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PasskeyCredential extends Model
{
    use HasUuids;

    protected $table = 'passkey_credentials';

    protected $fillable = [
        'user_id',
        'credential_id',
        'name',
        'public_key_pem',
        'algorithm',
        'sign_count',
        'transports',
        'last_used_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'algorithm' => -7,
        'sign_count' => 0,
        'transports' => null,
        'last_used_at' => null,
    ];

    protected $casts = [
        'user_id' => 'integer',
        'algorithm' => 'integer',
        'sign_count' => 'integer',
        'transports' => 'array',
        'last_used_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
