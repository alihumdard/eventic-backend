<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only earnings ledger and payout requests.
 * Ledger amounts are signed integers in FCFA: sales are positive,
 * commissions and payouts are negative.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organizer_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 20)->unique();
            $table->unsignedInteger('amount');
            $table->string('method', 20);
            $table->string('account');
            // requested | approved | paid | rejected
            $table->string('status', 20)->default('requested')->index();
            $table->text('note')->nullable();
            $table->string('transaction_ref')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organizer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payout_id')->nullable()->constrained()->nullOnDelete();
            // sale | commission | payout | refund | adjustment
            $table->string('type', 20)->index();
            $table->bigInteger('amount');
            $table->bigInteger('balance_after');
            $table->string('description')->nullable();
            // Append-only: no updated_at.
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('payouts');
    }
};
