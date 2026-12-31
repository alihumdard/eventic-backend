<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Week 3, payment layer (section 9):
 * - payments: when the provider was last asked (status polling) and why a payment failed;
 * - payment_webhooks: every callback is logged as received, valid or not;
 * - payment_reconciliations: the daily check of our payments against each provider.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dateTime('checked_at')->nullable()->after('poll_attempts');
            $table->string('failure_reason', 190)->nullable()->after('status');
        });

        Schema::create('payment_webhooks', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->index();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('signature_ok')->default(false);
            // processed | ignored | rejected | error
            $table->string('outcome', 20)->nullable();
            $table->string('note', 190)->nullable();
            $table->json('headers')->nullable();
            $table->longText('body')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('payment_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20);
            $table->date('date');
            $table->unsignedInteger('payments_count')->default(0);
            $table->unsignedInteger('success_count')->default(0);
            $table->unsignedBigInteger('success_total')->default(0);
            $table->unsignedInteger('checked_count')->default(0);
            // ok | mismatch | skipped (provider not connected)
            $table->string('status', 20);
            $table->json('mismatches')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliations');
        Schema::dropIfExists('payment_webhooks');
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['checked_at', 'failure_reason']);
        });
    }
};
