<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reservations, POS sessions, orders, payments, tickets and scans.
 * Chain: event -> ticket category -> order -> ticket -> scan.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A 10-minute hold on tickets during checkout. Redis holds the live lock;
        // this table keeps the record so expired holds can be released and audited.
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->uuid('token')->unique();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // [{category_id, quantity, unit_price}]
            $table->json('items');
            // active | converted | expired | released
            $table->string('status', 20)->default('active')->index();
            $table->dateTime('expires_at')->index();
            $table->timestamps();
        });

        Schema::create('pos_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('device_id')->nullable();
            $table->dateTime('opened_at');
            $table->dateTime('closed_at')->nullable();
            $table->unsignedInteger('opening_float')->default(0);
            $table->unsignedInteger('cash_total')->default(0);
            $table->unsignedInteger('mobile_total')->default(0);
            $table->unsignedInteger('tickets_count')->default(0);
            $table->unsignedInteger('counted_cash')->nullable(); // declared at close
            $table->text('closing_note')->nullable();
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique(); // e.g. EVT-7K2M9Q
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('buyer_id')->nullable()->constrained('users')->nullOnDelete();
            // Guest checkout details (also filled for registered buyers, as a snapshot)
            $table->string('buyer_name');
            $table->string('buyer_email')->nullable();
            $table->string('buyer_phone', 32)->nullable();
            $table->string('locale', 2)->default('fr');
            // online | pos
            $table->string('channel', 10)->default('online')->index();
            $table->foreignId('pos_session_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('subtotal');
            $table->unsignedInteger('service_fee')->default(0);
            $table->unsignedInteger('total');
            $table->decimal('commission_rate', 5, 2);
            $table->unsignedInteger('commission_amount')->default(0);
            // pending | paid | failed | expired | cancelled | refunded
            $table->string('status', 20)->default('pending')->index();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['event_id', 'status']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_category_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->unsignedInteger('unit_price');
            $table->unsignedInteger('line_total');
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 40)->unique(); // our idempotency reference
            // wave | airtel | nita | amana | cash
            $table->string('provider', 20)->index();
            $table->string('method', 20)->default('mobile_money'); // mobile_money | cash
            $table->string('payer_phone', 32)->nullable();
            $table->unsignedInteger('amount');
            $table->string('currency', 3)->default('XOF');
            $table->string('provider_ref')->nullable()->index();
            // pending | success | failed | expired | refunded
            $table->string('status', 20)->default('pending')->index();
            $table->json('raw_payload')->nullable();
            $table->unsignedSmallInteger('poll_attempts')->default(0);
            $table->dateTime('paid_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete(); // cash at POS
            $table->timestamps();
        });

        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_category_id')->constrained()->cascadeOnDelete();
            $table->string('code', 32)->unique();       // human/QR code
            $table->string('qr_signature', 64);         // HMAC-SHA256 hex
            $table->string('holder_name')->nullable();
            $table->string('seat_no', 20)->nullable();
            // valid | used | void
            $table->string('status', 10)->default('valid')->index();
            $table->dateTime('checked_in_at')->nullable();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('pdf_path')->nullable();
            $table->timestamps();
            $table->index(['event_id', 'status']);
        });

        Schema::create('scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('scanned_code', 255);
            // valid | already_used | invalid | void | wrong_event
            $table->string('result', 20)->index();
            $table->string('device_id')->nullable();
            $table->boolean('was_offline')->default(false);
            $table->dateTime('scanned_at')->index();
            $table->dateTime('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scans');
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('pos_sessions');
        Schema::dropIfExists('reservations');
    }
};
