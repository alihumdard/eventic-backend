<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $fillable = [
        'reference', 'event_id', 'reservation_id', 'buyer_id', 'buyer_name', 'buyer_email', 'buyer_phone', 'locale', 'channel', 'pos_session_id', 'subtotal', 'service_fee', 'total', 'commission_rate', 'commission_amount', 'status', 'paid_at', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'service_fee' => 'integer',
            'total' => 'integer',
            'commission_amount' => 'integer',
            'commission_rate' => 'decimal:2',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function posSession(): BelongsTo
    {
        return $this->belongsTo(PosSession::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    /** The account the order belongs to: the buyer, or a verified account with the same e-mail. */
    public function accountHolder(): ?User
    {
        if ($this->buyer_id) {
            return $this->buyer;
        }

        return $this->buyer_email
            ? User::where('email', $this->buyer_email)->whereNotNull('email_verified_at')->first()
            : null;
    }

    /** Lets a guest read the order back without an account (HMAC of the reference). */
    public function accessKey(): string
    {
        return substr(hash_hmac('sha256', 'order|'.$this->reference, (string) config('app.key')), 0, 32);
    }

    /** The confirmation page with the QR e-tickets (screen 15). */
    public function ticketsUrl(): string
    {
        return rtrim((string) config('eventic.frontend_url'), '/').'/orders/'.$this->reference.'/success?key='.$this->accessKey();
    }

    /** A short, unambiguous public reference, e.g. EVT-7K2M9Q. */
    public static function generateReference(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $ref = 'EVT-';
            for ($i = 0; $i < 6; $i++) {
                $ref .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (static::where('reference', $ref)->exists());

        return $ref;
    }
}
