<?php

namespace App\Services;

use App\Models\Order;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Traits\Localizable;

/**
 * The PDF e-ticket (layout N4): one card per ticket with its QR code, in the order's language.
 * Built on demand (download, e-mail attachment), never stored: the QR payload is the proof.
 */
class TicketPdf
{
    use Localizable;

    public function __construct(private Ticketing $ticketing) {}

    /** 80 mm thermal roll: 226.77 x 496.06 pt (80 x 175 mm), one ticket per page. */
    private const THERMAL_PAPER = [0, 0, 226.77, 496.06];

    /** @param  'a4'|'thermal'  $format  A4 e-ticket (e-mail, download) or the box office thermal ticket. */
    public function render(Order $order, string $format = 'a4'): string
    {
        $locale = $order->locale ?: config('app.locale');

        return $this->withLocale($locale, function () use ($order, $locale, $format) {
            $order->loadMissing('event.organizer', 'tickets.category', 'items');
            $prices = $order->items->pluck('unit_price', 'ticket_category_id');
            $event = $order->event;
            $start = $event->starts_at?->copy()->locale($locale);

            $tickets = $order->tickets->values()->map(fn ($t) => [
                'code' => $t->code,
                'category' => $t->category?->name,
                'seat' => $t->seat_no,
                'holder' => $t->holder_name,
                'price' => (int) ($prices[$t->ticket_category_id] ?? 0),
                'qr' => $this->qr($this->ticketing->qrPayload($t)),
            ]);

            $thermal = $format === 'thermal';

            return Pdf::loadView($thermal ? 'pdf.thermal' : 'pdf.tickets', [
                'order' => $order,
                'event' => $event,
                'title' => $event->title($locale),
                'date' => $start ? ucfirst($start->translatedFormat($thermal ? 'D j M Y' : 'l j F Y')) : '',
                'time' => $start?->format('H:i'),
                'tickets' => $tickets,
                'sold' => ($order->paid_at ?? $order->created_at)->format('d/m/Y H:i'),
                'site' => parse_url((string) config('eventic.frontend_url'), PHP_URL_HOST) ?: 'EvenTIC',
            ])->setPaper($thermal ? self::THERMAL_PAPER : 'a4')->setOption(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true])->output();
        });
    }

    public function filename(Order $order, string $format = 'a4'): string
    {
        return 'EvenTIC-'.$order->reference.($format === 'thermal' ? '-80mm' : '').'.pdf';
    }

    /** PNG data URI (dompdf draws PNG reliably; SVG support is partial). */
    private function qr(string $payload): string
    {
        return (new QRCode(new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'eccLevel' => EccLevel::M,
            'scale' => 8,
            'quietzoneSize' => 2,
            'outputBase64' => true,
        ])))->render($payload);
    }
}
