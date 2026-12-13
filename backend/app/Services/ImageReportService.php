<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Event;
use App\Models\EventMedia;
use App\Models\ImageReport;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * User reports against an event's images: the flyer, a host photo (event_media) or a menu photo.
 * Filing a report hides the image from everyone (the same hidden state an administrator's moderation sets)
 * until an administrator restores it or upholds the report. The report row keeps who reported what, why,
 * and the review decision; every step is audited.
 */
class ImageReportService
{
    /**
     * Files a report and hides the image pending administrator review.
     *
     * @throws \InvalidArgumentException when the image does not exist on the event or was already reported
     * @throws ModelNotFoundException when the target id does not belong to this event
     */
    public function report(User $reporter, Event $event, string $kind, ?string $targetId, string $reason): ImageReport
    {
        $reason = trim($reason);
        $this->resolveTarget($event, $kind, $targetId);

        $duplicate = ImageReport::where('reporter_id', $reporter->id)
            ->where('event_id', $event->id)
            ->where('kind', $kind)
            ->where('target_id', $targetId)
            ->where('status', 'pending_review')
            ->exists();
        if ($duplicate) {
            throw new \InvalidArgumentException('You have already reported this image. An administrator will review it.');
        }

        $report = ImageReport::create([
            'reporter_id' => $reporter->id,
            'event_id' => $event->id,
            'kind' => $kind,
            'target_id' => $targetId,
            'reason' => $reason,
            'status' => 'pending_review',
        ]);

        $this->hide($event, $kind, $targetId);

        AuditLogService::log(
            action: 'image_report_filed',
            targetEntity: 'image_reports',
            targetId: (string) $report->id,
            details: "Image report on '{$event->title}' ({$kind}). Reason: {$reason}",
            actor: $reporter,
            eventId: (string) $event->id,
        );

        return $report;
    }

    /** Confirms the reported image exists on the event and can be reported. */
    private function resolveTarget(Event $event, string $kind, ?string $targetId): void
    {
        if ($kind === 'flyer') {
            if (! MediaStorageService::isStoredPath($event->flyer_path)) {
                throw new \InvalidArgumentException('This event has no uploaded image to report.');
            }

            return;
        }

        if ($kind === 'gallery') {
            EventMedia::where('event_id', $event->id)->whereKey((string) $targetId)->firstOrFail();

            return;
        }

        if ($kind === 'menu') {
            $item = MenuItem::withoutGlobalScopes()
                ->where('event_id', $event->id)->whereNull('deleted_at')->whereKey((string) $targetId)->firstOrFail();
            if (! MediaStorageService::isStoredPath($item->image_path)) {
                throw new \InvalidArgumentException('That item has no uploaded photo to report.');
            }

            return;
        }

        throw new \InvalidArgumentException('Unknown image type.');
    }

    /** Hides the reported image exactly as administrator moderation would; nothing is deleted. */
    private function hide(Event $event, string $kind, ?string $targetId): void
    {
        match ($kind) {
            'flyer' => $event->forceFill(['flyer_moderation_status' => 'hidden'])->save(),
            'gallery' => EventMedia::where('event_id', $event->id)->whereKey((string) $targetId)
                ->update([
                    'moderation_status' => 'hidden',
                    'moderated_by' => null,
                    'moderated_at' => now(),
                    'moderation_note' => 'Reported by a user — pending administrator review',
                ]),
            'menu' => MenuItem::withoutGlobalScopes()
                ->where('event_id', $event->id)->whereKey((string) $targetId)
                ->update(['image_moderation_status' => 'hidden']),
            default => null,
        };
    }
}
