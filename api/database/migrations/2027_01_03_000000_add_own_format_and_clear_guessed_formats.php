<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users_books', function (Blueprint $table) {
            // What the reader says their copy is; the edition keeps its own format
            $table->string('own_format', 20)->nullable();
        });

        // Google does not tell the format: everything without an e-book was written down as a paperback, and
        // every book that also has an e-book as one. Only the ASIN of a Kindle edition proves it is an e-book
        DB::table('books')->whereNull('batch')->where('format', 'paperback')->update(['format' => null]);
        DB::table('books')->whereNull('batch')->where('format', 'ebook')
            ->where(fn ($query) => $query->whereNull('amazon_asin')->orWhere('amazon_asin', 'not like', 'B%'))
            ->update(['format' => null]);

        // These publishers only make pocket books
        DB::table('books')->where(fn ($query) => $query->where('publisher', 'like', '%de bolso%')->orWhere('publisher', 'like', '%BestBolso%')->orWhere('publisher', 'like', 'L&PM Pocket%'))
            ->where(fn ($query) => $query->whereNull('format')->orWhere('format', 'paperback'))
            ->update(['format' => 'pocket']);
    }

    public function down(): void
    {
        Schema::table('users_books', function (Blueprint $table) {
            $table->dropColumn('own_format');
        });
    }
};
