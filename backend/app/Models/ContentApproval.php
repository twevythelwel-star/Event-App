<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One content-approval decision. `approvable` points at the content under review (a social post
 * today); the decision, reviewer and timestamp are recorded once and never rewritten.
 */
class ContentApproval extends Model
{
    use BelongsToTenant, HasUuids;

    public const DECISIONS = ['approved' => 'Approved', 'rejected' => 'Rejected', 'changes_requested' => 'Changes requested'];

    protected $fillable = ['approvable_type', 'approvable_id', 'requested_by', 'reviewed_by', 'decision', 'notes', 'decided_at'];

    protected $casts = ['decided_at' => 'datetime'];

    /**
     * @return MorphTo<Model, $this>
     */
    public function approvable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function decisionLabel(): string
    {
        return self::DECISIONS[$this->decision] ?? ucfirst(str_replace('_', ' ', (string) $this->decision));
    }
}
