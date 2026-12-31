<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $fillable = [
        'order_id', 'reference', 'provider', 'method', 'payer_phone', 'amount', 'currency', 'provider_ref', 'status', 'failure_reason', 'raw_payload', 'poll_attempts', 'checked_at', 'paid_at', 'recorded_by',
    ];

    protected $hidden = ['raw_payload'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'raw_payload' => 'array',
            'paid_at' => 'datetime',
            'checked_at' => 'datetime',
            'poll_attempts' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
