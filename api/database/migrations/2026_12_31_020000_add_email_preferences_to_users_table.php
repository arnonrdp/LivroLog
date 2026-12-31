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
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('emails_unsubscribed_at')->nullable();
            $table->timestamp('shelf_reminder_sent_at')->nullable();
            $table->timestamp('monthly_digest_sent_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['emails_unsubscribed_at', 'shelf_reminder_sent_at', 'monthly_digest_sent_at']);
        });
    }
};
