<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventCertificate;
use App\Models\Order;
use App\Support\EventListing;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Certificates of attendance: a settled order whose holder checked in at the
 * gate (or whose event has ended) can claim one printable certificate per
 * order. Verification is public by unguessable code — it reveals only the
 * attendee name, event title and date.
 */
class CertificateController extends Controller
{
    private const SETTLED = ['paid', 'partially_paid', 'partially_refunded', 'confirmed', 'completed'];

    public function show(Request $request, string $eventId): View
    {
        $event = Event::withoutGlobalScopes()->findOrFail($eventId);
        abort_unless(in_array($event->status, ['published'], true) || $event->status === 'completed', 404);

        $order = Order::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('user_id', $request->user()->id)
            ->whereIn('status', self::SETTLED)
            ->latest('created_at')
            ->get()
            ->first(fn (Order $o) => $this->eligible($o, $event));

        abort_if($order === null, 404);

        $certificate = EventCertificate::firstOrCreate(
            ['order_id' => $order->id],
            [
                'event_id' => $event->id,
                'user_id' => $request->user()->id,
                'attendee_name' => $order->customer_name,
                'code' => $this->newCode(),
                'issued_at' => now(),
            ]
        );

        return view('certificates.show', compact('certificate', 'event', 'order'));
    }

    /** Public verification page — the code itself is the credential. */
    public function verify(string $code): View
    {
        $certificate = EventCertificate::where('code', $code)->with('event')->first();

        return view('certificates.verify', ['certificate' => $certificate]);
    }

    private function eligible(Order $order, Event $event): bool
    {
        if ($order->checked_in_at !== null) {
            return true;
        }

        // Events that ended without gate check-in still honour paid attendance.
        return EventListing::hasEnded($event);
    }

    private function newCode(): string
    {
        do {
            $code = 'CERT-'.Str::upper(Str::random(10));
        } while (EventCertificate::where('code', $code)->exists());

        return $code;
    }
}
