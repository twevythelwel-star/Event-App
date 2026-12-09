<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A read-only REST API key for one organizer. Only the SHA-256 of the key is stored; the key itself is shown once.
 *
 * @property string $id
 * @property string $organizer_id
 * @property string $name
 * @property string $prefix
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 */
class OrganizerApiKey extends Model
{
    use HasUuids;

    protected $fillable = ['organizer_id', 'created_by', 'name', 'prefix', 'token_hash', 'last_used_at', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected $casts = ['last_used_at' => 'datetime', 'revoked_at' => 'datetime'];

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }
}
