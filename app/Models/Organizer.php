<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organizer extends Model
{
    protected $fillable = [
        'user_id', 'name', 'slug', 'phone', 'email', 'city', 'description', 'logo_path',
        'status', 'status_note', 'commission_rate', 'payout_method', 'payout_account', 'payout_account_name',
        'verified_at', 'verified_by',
    ];

    protected $hidden = ['payout_account'];

    protected function casts(): array
    {
        return [
            'commission_rate' => 'decimal:2',
            'verified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }

    public function isVerified(): bool
    {
        return $this->status === 'verified';
    }

    /** The organizer's own rate, else the platform default. */
    public function effectiveCommissionRate(): float
    {
        return (float) ($this->commission_rate ?? Setting::get('commission_rate', config('eventic.commission_rate')));
    }

    public function balance(): int
    {
        return (int) ($this->ledgerEntries()->latest('id')->value('balance_after') ?? 0);
    }
}
