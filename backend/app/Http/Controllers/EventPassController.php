<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\PassPurchase;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Customer-facing pass credential page: QR for the gate plus coverage and usage. */
class EventPassController extends Controller
{
    public function show(Request $request, string $purchase): View
    {
        $pass = PassPurchase::where('user_id', $request->user()->id)
            ->with(['product', 'redemptions.event:id,title,event_date_iso'])
            ->findOrFail($purchase);

        // Events the pass currently covers (same organizer, inside the window).
        $covered = Event::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('organizer_id', $pass->product->organizer_id)
            ->where('status', 'published')
            ->whereNotNull('event_date_iso')
            ->whereDate('event_date_iso', '>=', $pass->product->valid_from)
            ->whereDate('event_date_iso', '<=', $pass->product->valid_until)
            ->orderBy('event_date_iso')->get(['id', 'title', 'event_date_iso', 'city']);

        $redeemedEventIds = $pass->redemptions->pluck('event_id')->all();

        return view('passes.show', [
            'pass' => $pass,
            'product' => $pass->product,
            'covered' => $covered,
            'redeemedEventIds' => $redeemedEventIds,
        ]);
    }
}
