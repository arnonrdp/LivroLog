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
            // When the queries of Google Books that ran out in the middle of the import are back
            $table->timestamp('resumes_at')->nullable();
            // An import may now end days later, in another browser, so the browser cannot be who remembers these two
            $table->string('reading_status', 20)->nullable(); // of a pasted list
            $table->timestamp('seen_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('goodreads_imports', function (Blueprint $table) {
            $table->dropColumn(['resumes_at', 'reading_status', 'seen_at']);
        });
    }
};
