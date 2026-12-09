<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use App\Services\Events\NameBadgeService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Self check-in kiosk: a full-screen page on a tablet or a desk with a USB scanner. Guests scan their ticket QR,
 * it is checked in through the same gate endpoint staff use (worker.scan), and their name badge prints.
 * Needs the scan_qr_tickets staff permission, like the gate.
 */
class WorkerKioskController extends Controller
{
    public function show(Request $request, Event $event): View
    {
        return view('worker.kiosk', ['event' => $event]);
    }

    /** The badge(s) of the order a guest just checked in with, sized for a badge printer. */
    public function badge(Request $request, Event $event, string $orderNumber, NameBadgeService $badges): View
    {
        $order = Order::withoutGlobalScopes()->whereNull('deleted_at')->where('event_id', $event->id)
            ->where('order_number', $orderNumber)
            // Only after a check-in: the whole order, or one of its tickets, was admitted.
            ->where(fn ($q) => $q->whereNotNull('checked_in_at')
                ->orWhereIn('id', Ticket::withoutGlobalScopes()->select('order_id')->whereNotNull('checked_in_at')))
            ->firstOrFail();

        return view('badges.sheet', ['event' => $event, 'badges' => $badges->badges($event, $order), 'autoPrint' => true]);
    }
}
