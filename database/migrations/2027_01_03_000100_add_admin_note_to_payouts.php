<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// N1: the super admin's reason when a payout is rejected, or a note on the transfer.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->text('admin_note')->nullable()->after('note');
        });
        Schema::table('organizers', function (Blueprint $table) {
            $table->text('status_note')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('payouts', fn (Blueprint $table) => $table->dropColumn('admin_note'));
        Schema::table('organizers', fn (Blueprint $table) => $table->dropColumn('status_note'));
    }
};
