<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Testimonials on the home page show stars and a role in both languages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('testimonials', function (Blueprint $table) {
            $table->string('author_role_en')->nullable()->after('author_role');
            $table->unsignedTinyInteger('rating')->default(5)->after('quote_en'); // 1–5
        });
    }

    public function down(): void
    {
        Schema::table('testimonials', function (Blueprint $table) {
            $table->dropColumn(['author_role_en', 'rating']);
        });
    }
};
