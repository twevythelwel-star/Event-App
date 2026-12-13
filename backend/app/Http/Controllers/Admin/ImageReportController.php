<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResolveImageReportRequest;
use App\Models\ImageReport;
use App\Services\AuditLogService;
use App\Services\ImageModerationService;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The queue of images users reported on event pages. A report hides the image until an administrator
 * who may moderate that event restores it or upholds the report; every decision is audited.
 */
class ImageReportController extends Controller
{
    public function index(Request $request): View
    {
        $reports = ImageReport::with(['event:id,title,status,organizer_id', 'reporter:id,name,email'])
            ->where('status', 'pending_review')
            ->latest()
            ->paginate(25);

        return view('admin.image-reports.index', [
            'reports' => $reports,
            'canModerate' => fn (ImageReport $report) => $report->event !== null
                && Gate::forUser($request->user())->allows(Admin::EVENT_MODERATE, $report->event),
        ]);
    }

    public function resolve(ResolveImageReportRequest $request, ImageReport $report, ImageModerationService $moderation): RedirectResponse
    {
        $report->loadMissing('event');
        $event = $report->event;
        abort_if($event === null || ! Gate::forUser($request->user())->allows(Admin::EVENT_MODERATE, $event), 403);
        abort_unless($report->isPending(), 404);

        $data = $request->validated();
        $note = trim((string) ($data['note'] ?? ''));

        if ($data['decision'] === 'restore') {
            try {
                $moderation->decide($request->user(), $event, $report->kind, $report->target_id, 'restore',
                    $note !== '' ? $note : 'Reported image reviewed and restored.');
            } catch (\InvalidArgumentException $e) {
                return back()->with('error', $e->getMessage());
            }
            $status = 'restored';
            $message = 'Image restored — it is visible on the event page again.';
        } else {
            $status = 'upheld';
            AuditLogService::log(
                action: 'image_report_upheld',
                targetEntity: 'image_reports',
                targetId: (string) $report->id,
                details: "Report upheld on '{$event->title}' ({$report->kind}); the image stays hidden."
                    .($note !== '' ? " Note: {$note}" : ''),
                actor: $request->user(),
                eventId: (string) $event->id,
            );
            $message = 'Report upheld — the image stays hidden.';
        }

        $report->forceFill([
            'status' => $status,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'resolution_note' => $note !== '' ? $note : null,
        ])->save();

        return back()->with('success', $message);
    }
}
