<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Scan extends Model
{
    protected $fillable = [
        'ticket_id', 'event_id', 'user_id', 'scanned_code', 'result', 'device_id', 'was_offline', 'scanned_at', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'was_offline' => 'boolean',
            'scanned_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
