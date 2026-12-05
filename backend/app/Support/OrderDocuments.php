<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Ticket;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downloadable PDF versions of an order's invoice and admission passes, for
 * signed-in buyers, split-ticket holders and guests alike. The callers have
 * already authorized the viewer; this only decides what may be printed.
 */
final class OrderDocuments
{
    private const SETTLED = ['paid', 'partially_refunded', 'confirmed'];

    private const VOID = ['refunded', 'cancelled', 'rejected', 'expired'];

    public static function invoiceNumber(Order $order): string
    {
        return 'INV-'.preg_replace('/^ORD-/', '', (string) $order->order_number);
    }

    /** Passes are printable only while the order is settled, not revoked and the event is still ahead. */
    public static function passesArePrintable(Order $order, ?Event $event): bool
    {
        return $order->token_revoked_at === null
            && in_array($order->status, self::SETTLED, true)
            && ! in_array($order->status, self::VOID, true)
            && ! ($event && TicketLifecycle::eventIsOver($event));
    }

    /**
     * The tickets this viewer may print: a split-ticket recipient gets only
     * theirs; the buyer gets every ticket not handed on to someone else.
     *
     * @return Collection<int, Ticket>
     */
    public static function printableTickets(Order $order, bool $recipientOnly, ?int $viewerId): Collection
    {
        return $order->tickets->sortBy('serial')
            ->when($recipientOnly && $viewerId !== null, fn ($tickets) => $tickets->filter(fn ($ticket) => (int) ($ticket->holder_user_id ?? 0) === $viewerId))
            ->reject(fn ($ticket) => ! $recipientOnly && $ticket->holder_user_id !== null && (int) $ticket->holder_user_id !== (int) ($order->user_id ?? 0))
            ->values();
    }

    /**
     * An <img> source for a QR code. dompdf draws SVG images but not inline
     * <svg>, and it sizes an SVG by its viewBox, ignoring width and height, so
     * the modules are drawn in output pixels here rather than one unit each.
     */
    public static function qrDataUri(string $payload, int $pixels = 200): string
    {
        $matrix = (new QRCode(new QROptions([
            'eccLevel' => EccLevel::Q,
            'addQuietzone' => true,
            'quietzoneSize' => 4,
        ])))->addByteSegment($payload)->getQRMatrix();

        $size = $matrix->getSize();
        $module = max(1, intdiv($pixels, $size));
        $side = $size * $module;
        $path = '';
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($matrix->check($x, $y)) {
                    $path .= 'M'.($x * $module).' '.($y * $module).'h'.$module.'v'.$module.'h-'.$module.'z';
                }
            }
        }

        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %1$d" width="%1$d" height="%1$d"><rect width="%1$d" height="%1$d" fill="#FFFFFF"/><path d="%2$s" fill="#07111F"/></svg>',
            $side,
            $path,
        );

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    public static function invoicePdf(Order $order): Response
    {
        $order->loadMissing(['items', 'charges', 'event' => fn ($query) => $query->withoutGlobalScopes()]);
        $event = $order->event;

        return Pdf::loadView('checkout.pdf-invoice', [
            'order' => $order,
            'event' => $event,
            'organizer' => $event?->organizer_id ? Organizer::withoutGlobalScopes()->find($event->organizer_id) : null,
            'invoiceNumber' => self::invoiceNumber($order),
        ])->setPaper('letter')->setOption('isFontSubsettingEnabled', true)->download(self::invoiceNumber($order).'.pdf');
    }

    public static function passesPdf(Order $order, bool $recipientOnly, ?int $viewerId): Response
    {
        $order->loadMissing(['tickets.orderItem', 'tickets.venueSeat', 'event' => fn ($query) => $query->withoutGlobalScopes()]);

        return Pdf::loadView('checkout.pdf-passes', [
            'order' => $order,
            'event' => $order->event,
            'tickets' => self::printableTickets($order, $recipientOnly, $viewerId),
        ])->setPaper('letter')->setOption('isFontSubsettingEnabled', true)->download('tickets-'.$order->ticket_code.'.pdf');
    }
}
