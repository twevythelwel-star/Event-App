<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One holder's credential for a pass product. The raw token renders the QR; only its SHA-256 hash is indexed for lookup. */
class PassPurchase extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['product_id', 'organizer_id', 'user_id', 'order_id', 'token', 'token_hash',
        'status', 'issued_by'];

    protected $hidden = ['token']; // never leak the credential into arrays/JSON

    protected function casts(): array
    {
        // The raw pass token is a bearer credential: encrypted at rest, decrypted
        // transparently for QR rendering and gate verification.
        return ['token' => 'encrypted'];
    }

    /**
     * @return BelongsTo<EventPassProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(EventPassProduct::class, 'product_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<PassRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(PassRedemption::class, 'pass_purchase_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
