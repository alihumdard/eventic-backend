<?php

namespace App\Mail;

use App\Models\ContactMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A contact form message, sent to each super admin (reply goes straight to the sender). */
class ContactReceived extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public ContactMessage $contact, ?string $locale = null)
    {
        $this->locale($locale ?: config('app.locale'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address($this->contact->email, $this->contact->name)],
            subject: __('admin.content.mail_subject', ['name' => $this->contact->name, 'subject' => $this->contact->subject ?: '—']),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.contact', with: [
            'm' => $this->contact,
            'url' => rtrim((string) config('eventic.frontend_url'), '/').'/admin/content?tab=messages',
        ]);
    }
}
