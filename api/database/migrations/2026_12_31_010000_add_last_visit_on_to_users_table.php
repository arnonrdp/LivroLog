<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('last_visit_on')->nullable();
        });

        // Start from what the access tokens already know, or everyone would look inactive
        DB::table('personal_access_tokens')
            // Tokens older than the morph map carry the class name
            ->whereIn('tokenable_type', ['User', User::class])
            ->whereNotNull('last_used_at')
            ->groupBy('tokenable_id')
            ->selectRaw('tokenable_id, max(last_used_at) as last_used_at')
            ->get()
            ->each(fn (object $token) => DB::table('users')
                ->where('id', $token->tokenable_id)
                ->update(['last_visit_on' => substr($token->last_used_at, 0, 10)]));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_visit_on');
        });
    }
};
