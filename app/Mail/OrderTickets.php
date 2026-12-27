<?php

namespace App\Mail;

use App\Models\Order;
use App\Services\TicketPdf;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Section 8.1 step 6: the e-tickets by e-mail, in the buyer's language, with the PDF attached.
 * Queued (redis): the payment response never waits for the PDF or the mail server.
 */
class OrderTickets extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public Order $order)
    {
        $this->locale($order->locale ?: config('app.locale'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address((string) config('eventic.support_email'), 'EvenTIC')],
            subject: __('tickets.subject', ['event' => $this->order->event->title($this->locale)]),
        );
    }

    public function content(): Content
    {
        $order = $this->order->loadMissing('event', 'items.ticketCategory', 'payments');
        $start = $order->event->starts_at?->copy()->locale($this->locale);
        $payment = $order->payments->where('status', 'success')->last();

        return new Content(view: 'emails.tickets', with: [
            'order' => $order,
            'title' => $order->event->title($this->locale),
            'date' => $start ? ucfirst($start->translatedFormat('l j F Y')) : '',
            'time' => $start?->format('H:i'),
            'provider' => $payment ? (config('eventic.payment_provider_labels')[$payment->provider] ?? $payment->provider) : null,
            'url' => $order->ticketsUrl(),
            'support' => config('eventic.support_email'),
        ]);
    }

    public function attachments(): array
    {
        $pdf = app(TicketPdf::class);

        return [
            Attachment::fromData(fn () => $pdf->render($this->order), $pdf->filename($this->order))->withMime('application/pdf'),
        ];
    }
}
