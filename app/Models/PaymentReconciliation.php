<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The daily check of one provider's payments (section 9: daily reconciliation report per provider). */
class PaymentReconciliation extends Model
{
    protected $fillable = ['provider', 'date', 'payments_count', 'success_count', 'success_total', 'checked_count', 'status', 'mismatches'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'success_total' => 'integer',
            'mismatches' => 'array',
        ];
    }
}
