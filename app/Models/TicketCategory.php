<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketCategory extends Model
{
    protected $fillable = [
        'event_id', 'name', 'description', 'price', 'quota', 'sold', 'seat_prefix',
        'next_seat_no', 'sales_start', 'sales_end', 'sort_order', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'quota' => 'integer',
            'sold' => 'integer',
            'sales_start' => 'datetime',
            'sales_end' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** Seats still for sale; $held = what active checkout reservations keep. */
    public function remaining(int $held = 0): int
    {
        return max(0, $this->quota - $this->sold - $held);
    }
}
