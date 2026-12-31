<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A provider callback as received (section 9: all payloads logged). */
class PaymentWebhook extends Model
{
    public $timestamps = false;

    protected $fillable = ['provider', 'payment_id', 'signature_ok', 'outcome', 'note', 'headers', 'body', 'ip'];

    protected function casts(): array
    {
        return [
            'signature_ok' => 'boolean',
            'headers' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
