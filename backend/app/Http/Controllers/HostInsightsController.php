<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Services\EventManagementService;
use App\Services\Insights\EventInsightsService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Event Insights: explains what is happening in plain language using only
 * real records. Confirmed figures come from the database; estimates are
 * labelled as such with their calculation shown.
 */
class HostInsightsController extends Controller
{
    public function index(Request $request, string $event): View
    {
        $eventModel = app(EventManagementService::class)->findEvent($request->user(), $event);

        $insights = collect(app(EventInsightsService::class)->forEvent($eventModel))
            ->except('generated_at')->all();

        return view('host.event-insights', [
            'event' => $eventModel,
            'insights' => $insights,
        ]);
    }
}
