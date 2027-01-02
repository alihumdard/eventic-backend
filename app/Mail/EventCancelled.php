<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Tells a buyer that the event of their order was cancelled (App\Services\EventCancellation), in their language. */
class EventCancelled extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public Order $order, public string $reason)
    {
        $this->locale($order->locale ?: config('app.locale'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address((string) config('eventic.support_email'), 'EvenTIC')],
            subject: __('event_cancel.mail.subject', ['event' => $this->order->event->title($this->locale)]),
        );
    }

    public function content(): Content
    {
        $order = $this->order->loadMissing('event', 'items.ticketCategory');
        $start = $order->event->starts_at?->copy()->locale($this->locale);

        return new Content(view: 'emails.event-cancelled', with: [
            'order' => $order,
            'title' => $order->event->title($this->locale),
            'date' => $start ? ucfirst($start->translatedFormat('l j F Y')).' · '.$start->format('H:i') : '',
            'reason' => $this->reason,
            'amount' => number_format((int) $order->total, 0, ',', ' ').' FCFA',
            'support' => config('eventic.support_email'),
        ]);
    }
}
