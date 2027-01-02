<?php

namespace App\Mail;

use App\Models\Event;
use App\Notifications\InAppNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Sales milestone e-mail to the organizer (see App\Services\SalesAlerts), in their language. */
class SalesAlert extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public Event $event, public string $key, public array $params, ?string $locale = null)
    {
        $this->locale($locale ?: config('app.locale'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address((string) config('eventic.support_email'), 'EvenTIC')],
            subject: $this->rendered()['title'].' · '.$this->event->title($this->locale),
        );
    }

    public function content(): Content
    {
        $front = rtrim((string) config('eventic.frontend_url'), '/');

        return new Content(view: 'emails.sales-alert', with: [
            'text' => $this->rendered(),
            'eventTitle' => $this->event->title($this->locale),
            'url' => $front.'/organizer/events',
            'prefsUrl' => $front.'/organizer/notifications',
        ]);
    }

    /** Same title and body as the in-app notice. */
    private function rendered(): array
    {
        return InAppNotice::render(['key' => $this->key, 'params' => $this->params]);
    }
}
