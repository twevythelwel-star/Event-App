<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One faceted discovery search: what was asked, the filters applied and how many events matched. */
class SearchLog extends Model
{
    use HasUuids;

    protected $fillable = ['query', 'filters', 'results_count', 'user_id', 'session_hash'];

    protected $casts = ['filters' => 'array', 'results_count' => 'integer'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
