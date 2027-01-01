<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A work is what every edition of a book has in common. Books stay as they are, each the edition it was.
     */
    public function up(): void
    {
        Schema::create('works', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });

        Schema::table('books', function (Blueprint $table) {
            $table->foreignId('work_id')->nullable()->constrained()->nullOnDelete();
        });

        // Each one alone; works:join puts together the editions that were checked
        foreach (DB::table('books')->orderBy('id')->pluck('id') as $id) {
            DB::table('books')->where('id', $id)->update(['work_id' => DB::table('works')->insertGetId(['created_at' => now(), 'updated_at' => now()])]);
        }
    }

    public function down(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->dropConstrainedForeignId('work_id');
        });

        Schema::dropIfExists('works');
    }
};
