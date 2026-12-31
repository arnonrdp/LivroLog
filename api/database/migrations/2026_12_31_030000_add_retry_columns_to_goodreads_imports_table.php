<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('goodreads_imports', function (Blueprint $table) {
            // Positions in `rows` of the books to look for again, because an API did not answer
            $table->json('postponed')->nullable();
            $table->json('failed_titles')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('goodreads_imports', function (Blueprint $table) {
            $table->dropColumn(['postponed', 'failed_titles']);
        });
    }
};
