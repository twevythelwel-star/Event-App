<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's shareable referral code. Codes are generated once per user and are
 * case-insensitive on lookup (stored uppercase).
 */
class ReferralCode extends Model
{
    use HasUuids;

    // Unambiguous alphabet: no 0/O, 1/I/L.
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    protected $fillable = [
        'user_id',
        'code',
        'uses_count',
        'rewards_given',
        'is_active',
    ];

    protected $casts = [
        'uses_count' => 'integer',
        'rewards_given' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Generate a new unique referral code of the configured length.
     */
    public static function generateCode(): string
    {
        $length = max(4, (int) config('rewards.referral_code_length', 8));

        do {
            $code = '';
            $alphabet = self::ALPHABET;
            $max = strlen($alphabet) - 1;
            for ($i = 0; $i < $length; $i++) {
                $code .= $alphabet[random_int(0, $max)];
            }
        } while (self::where('code', $code)->exists());

        return $code;
    }

    /**
     * Find an active referral code by its (case-insensitive) code string.
     */
    public static function findActive(string $code): ?self
    {
        $normalized = strtoupper(trim($code));
        if ($normalized === '') {
            return null;
        }

        return self::where('code', $normalized)->where('is_active', true)->first();
    }

    /**
     * Increment the signup counter for this code.
     */
    public function recordUse(): void
    {
        $this->increment('uses_count');
    }

    /**
     * Increment the rewarded-conversion counter for this code.
     */
    public function recordReward(): void
    {
        $this->increment('rewards_given');
    }
}
