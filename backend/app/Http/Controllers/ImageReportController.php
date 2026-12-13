<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ReportEventImageRequest;
use App\Models\Event;
use App\Services\ImageReportService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;

/**
 * The "report this image" form on a public event page. The report hides the image until an
 * administrator reviews it; guests are sent to sign in first by the auth middleware.
 */
class ImageReportController extends Controller
{
    public function __construct(private readonly ImageReportService $reports) {}

    public function store(ReportEventImageRequest $request, Event $event): RedirectResponse
    {
        $data = $request->validated();

        try {
            $this->reports->report($request->user(), $event, $data['kind'], $data['target_id'] ?? null, $data['reason']);
        } catch (ModelNotFoundException) {
            return back()->with('error', 'That image could not be found on this event.');
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Thanks — your report was received. The image is hidden while an administrator reviews it.');
    }
}
