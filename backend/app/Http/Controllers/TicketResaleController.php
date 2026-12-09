<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Ticket;
use App\Models\TicketResaleListing;
use App\Services\Checkout\TicketResaleService;
use App\Services\Checkout\WaitlistService;
use App\Services\OrderPlacementException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Official face-value resale for the ticket holder: list one ticket for the event's waitlist, or take it back.
 * The service checks ownership and every rule; nothing here trusts the form beyond the ticket id.
 */
class TicketResaleController extends Controller
{
    public function store(Request $request, string $ticket, TicketResaleService $resale, WaitlistService $waitlist): RedirectResponse
    {
        $model = Ticket::withoutGlobalScopes()->findOrFail($ticket);

        try {
            $listing = $resale->list($request->user(), $model);
        } catch (OrderPlacementException $e) {
            return back()->with('error', $e->getMessage());
        }

        // Someone may already be waiting: offer it straight away.
        $event = Event::withoutGlobalScopes()->find($listing->event_id);
        if ($event) {
            $waitlist->offerFreedTickets($event);
        }

        return back()->with('success', 'Your ticket is listed for official resale at face value. It is void for entry while listed; once a waitlist buyer pays, we request your refund.');
    }

    public function destroy(Request $request, TicketResaleListing $listing, TicketResaleService $resale): RedirectResponse
    {
        try {
            $resale->cancel($request->user(), $listing);
        } catch (OrderPlacementException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Your ticket is off the resale list and valid for entry again.');
    }
}
