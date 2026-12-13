<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A social media post an organizer prepared for an external channel. Lifecycle:
 * draft → pending_approval → approved → scheduled → published, with failed for a publish attempt
 * that could not complete. Attachments live in social_post_images, decisions in content_approvals
 * and deliveries in publishing_records — a post is only ever "published" when a real integration
 * confirms it.
 */
class SocialPost extends Model
{
    use BelongsToTenant, HasUuids;

    public const STATUSES = [
        'draft' => 'Draft',
        'pending_approval' => 'Pending approval',
        'approved' => 'Approved',
        'scheduled' => 'Scheduled',
        'published' => 'Published',
        'failed' => 'Failed',
    ];

    public const CHANNELS = [
        'instagram' => 'Instagram',
        'facebook' => 'Facebook',
        'x' => 'X (Twitter)',
        'tiktok' => 'TikTok',
        'linkedin' => 'LinkedIn',
        'other' => 'Other channel',
    ];

    protected $fillable = [
        'organizer_id', 'event_id', 'created_by', 'channel', 'caption', 'status',
        'scheduled_at', 'published_at', 'approved_by', 'approved_at', 'review_notes',
        'provider', 'provider_post_id', 'last_error', 'attempt_count',
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'published_at' => 'datetime',
        'approved_at' => 'datetime',
        'attempt_count' => 'integer',
    ];

    /**
     * @return BelongsTo<Organizer, $this>
     */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return HasMany<SocialPostImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(SocialPostImage::class)->orderBy('sort_order');
    }

    /**
     * @return MorphMany<ContentApproval, $this>
     */
    public function approvals(): MorphMany
    {
        return $this->morphMany(ContentApproval::class, 'approvable')->latest('decided_at');
    }

    /**
     * @return MorphMany<PublishingRecord, $this>
     */
    public function publications(): MorphMany
    {
        return $this->morphMany(PublishingRecord::class, 'publishable')->latest('created_at');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst(str_replace('_', ' ', (string) $this->status));
    }

    public function channelLabel(): string
    {
        return self::CHANNELS[$this->channel] ?? ucfirst(str_replace('_', ' ', (string) $this->channel));
    }

    /** Approved or later states may be scheduled/published; drafts and pending posts may not. */
    public function isPublishable(): bool
    {
        return in_array($this->status, ['approved', 'scheduled', 'failed'], true);
    }

    /**
     * Posts ready to publish now: approved (or failed for retry) and due.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeDueForPublish(Builder $query): Builder
    {
        return $query->whereIn('status', ['approved', 'scheduled', 'failed'])
            ->where(fn ($q) => $q->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', now()));
    }

    /**
     * @return Collection<int, ContentApproval>
     */
    public function approvalHistory(): Collection
    {
        return $this->approvals()->get();
    }
}
