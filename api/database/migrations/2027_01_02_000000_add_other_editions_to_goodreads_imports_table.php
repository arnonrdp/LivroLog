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
            // Titles that came in although another edition of the work was on the shelf
            $table->json('other_editions')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('goodreads_imports', function (Blueprint $table) {
            $table->dropColumn('other_editions');
        });
    }
};
