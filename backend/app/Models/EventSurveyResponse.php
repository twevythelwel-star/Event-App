<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A buyer's private post-event NPS answer ("How likely are you to recommend…", 0–10). Only the organizer sees it.
 *
 * @property string $id
 * @property string $event_id
 * @property string $order_id
 * @property int $score
 * @property string|null $comment
 */
class EventSurveyResponse extends Model
{
    use HasUuids;

    protected $fillable = ['event_id', 'order_id', 'organizer_id', 'user_id', 'score', 'comment', 'reengagement_discount_code_id'];

    protected $casts = ['score' => 'integer'];

    /**
     * @return BelongsTo<DiscountCode, $this>
     */
    public function reengagementCode(): BelongsTo
    {
        return $this->belongsTo(DiscountCode::class, 'reengagement_discount_code_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withoutGlobalScopes();
    }

    /** promoter (9–10), passive (7–8) or detractor (0–6). */
    public function category(): string
    {
        return $this->score >= 9 ? 'promoter' : ($this->score >= 7 ? 'passive' : 'detractor');
    }
}
