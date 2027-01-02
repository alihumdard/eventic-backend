<?php

namespace App\Mail;

use App\Models\Payout;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Payout e-mails (screen 30 and N1), queued:
 * - requested: to each super admin, so a request does not wait unseen;
 * - approved / paid / rejected: to the organizer, in their language (rejected carries the reason,
 *   paid carries the transfer reference).
 */
class PayoutUpdate extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const STATUSES = ['requested', 'approved', 'paid', 'rejected'];

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public Payout $payout, public string $status, ?string $locale = null)
    {
        $this->locale($locale ?: config('app.locale'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address((string) config('eventic.support_email'), 'EvenTIC')],
            subject: __("payout_mail.{$this->status}.subject", $this->params()),
        );
    }

    public function content(): Content
    {
        $p = $this->payout->loadMissing('organizer');
        $front = rtrim((string) config('eventic.frontend_url'), '/');
        $admin = $this->status === 'requested';
        $digits = preg_replace('/\D/', '', (string) $p->account);

        return new Content(view: 'emails.payout', with: [
            'status' => $this->status,
            'payout' => $p,
            'params' => $this->params(),
            'method' => config('eventic.payment_provider_labels')[$p->method] ?? $p->method,
            'account' => $digits !== '' ? '•••• '.substr($digits, -4) : null,
            'url' => $front.($admin ? '/admin/payouts' : '/organizer/payouts'),
            'support' => config('eventic.support_email'),
        ]);
    }

    private function params(): array
    {
        return [
            'ref' => $this->payout->reference,
            'amount' => number_format((int) $this->payout->amount, 0, ',', ' ').' FCFA',
            'organizer' => $this->payout->organizer?->name ?? '',
        ];
    }
}
