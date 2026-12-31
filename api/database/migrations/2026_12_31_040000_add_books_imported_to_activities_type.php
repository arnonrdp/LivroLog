<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TYPES = ['book_added', 'book_started', 'book_read', 'review_written', 'user_followed'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('activities', fn (Blueprint $table) => $table->enum('type', [...self::TYPES, 'books_imported'])->change());
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('activities')->where('type', 'books_imported')->delete();
        Schema::table('activities', fn (Blueprint $table) => $table->enum('type', self::TYPES)->change());
    }
};
