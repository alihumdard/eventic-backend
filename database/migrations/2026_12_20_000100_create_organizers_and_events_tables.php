<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organizers, events, ticket categories and staff assignments.
 * All money is stored in FCFA (XOF) as unsigned integers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('city')->nullable();
            $table->text('description')->nullable();
            $table->string('logo_path')->nullable();
            // pending | verified | suspended
            $table->string('status', 20)->default('pending')->index();
            // Percentage with 2 decimals, e.g. 3.00. Null means "use platform default".
            $table->decimal('commission_rate', 5, 2)->nullable();
            // wave | airtel | nita | amana | bank
            $table->string('payout_method', 20)->nullable();
            $table->string('payout_account')->nullable();
            $table->string('payout_account_name')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organizer_id')->constrained()->cascadeOnDelete();
            $table->string('slug')->unique();
            $table->string('title_fr');
            $table->string('title_en')->nullable();
            $table->text('description_fr')->nullable();
            $table->text('description_en')->nullable();
            // concert | sport | conference | theatre | festival | other
            $table->string('category', 30)->default('other')->index();
            $table->string('venue_name');
            $table->string('venue_address')->nullable();
            $table->string('city')->default('Niamey')->index();
            $table->dateTime('starts_at')->index();
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('sales_start')->nullable();
            $table->dateTime('sales_end')->nullable();
            $table->string('poster_path')->nullable();
            // draft | published | cancelled | ended
            $table->string('status', 20)->default('draft')->index();
            // public | unlisted | private
            $table->string('visibility', 20)->default('public');
            $table->boolean('is_featured')->default(false)->index();
            $table->unsignedSmallInteger('max_tickets_per_order')->default(10);
            // Stored for a later release (see section 13): refunds, transfers, etc.
            $table->json('settings')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('ticket_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('name');            // Normal, VIP, ...
            $table->string('description')->nullable();
            $table->unsignedInteger('price');  // FCFA
            $table->unsignedInteger('quota');
            $table->unsignedInteger('sold')->default(0);
            $table->string('seat_prefix', 10)->nullable(); // e.g. "VIP-" -> VIP-001
            $table->unsignedInteger('next_seat_no')->default(1);
            $table->dateTime('sales_start')->nullable();
            $table->dateTime('sales_end')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('staff_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            // box_office | gate
            $table->string('type', 20);
            $table->string('device_id')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'event_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_assignments');
        Schema::dropIfExists('ticket_categories');
        Schema::dropIfExists('events');
        Schema::dropIfExists('organizers');
    }
};
