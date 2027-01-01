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
        Schema::table('books', function (Blueprint $table) {
            // Only for books loaded in bulk, before any reader asked for them
            $table->string('source', 30)->nullable();
            $table->string('source_id', 64)->nullable(); // of the edition
            $table->string('source_work_id', 64)->nullable(); // the same for every edition of a work
            $table->timestamp('loaded_at')->nullable();
            $table->string('batch', 40)->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->dropIndex(['batch']);
            $table->dropColumn(['source', 'source_id', 'source_work_id', 'loaded_at', 'batch']);
        });
    }
};
