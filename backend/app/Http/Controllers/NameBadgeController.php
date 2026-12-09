<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Ticket;
use App\Services\EventManagementService;
use App\Services\Events\NameBadgeService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Printable name badges: the host prints a sheet for every paid ticket, and anyone scanning a badge's QR sees a
 * signed "this badge is genuine" card (name, event, ticket type). Badges never admit anyone.
 */
class NameBadgeController extends Controller
{
    public function hostSheet(Request $request, string $event, NameBadgeService $badges): View
    {
        $eventModel = app(EventManagementService::class)->findEvent($request->user(), $event);

        return view('badges.sheet', ['event' => $eventModel, 'badges' => $badges->badges($eventModel)]);
    }

    public function verify(string $ticket): View
    {
        $model = Ticket::withoutGlobalScopes()->with(['order' => fn ($q) => $q->withoutGlobalScopes(), 'holder:id,name'])->findOrFail($ticket);
        $order = $model->order;
        abort_if($order === null || ! in_array($order->status, NameBadgeService::BADGE_STATUSES, true), 404);
        $event = Event::withoutGlobalScopes()->findOrFail($order->event_id);
        $tier = collect(is_array($event->ticket_tiers) ? $event->ticket_tiers : [])
            ->firstWhere('id', $model->ticket_tier_id)['name'] ?? 'Guest';

        return view('badges.verify', [
            'event' => $event,
            'name' => $model->holder?->name ?? $order->customer_name ?? 'Guest',
            'tier' => $tier,
        ]);
    }
}
