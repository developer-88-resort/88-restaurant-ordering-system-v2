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
        Schema::table('messages', function (Blueprint $table) {
            // Set when the sender unsends the message: its text and file are
            // wiped and everyone sees "This message was unsent" in its place.
            $table->timestamp('unsent_at')->nullable()->after('edited_at');
            $table->timestamp('pinned_at')->nullable()->after('unsent_at');
            $table->foreignId('pinned_by')->nullable()->after('pinned_at')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pinned_by');
            $table->dropColumn(['unsent_at', 'pinned_at']);
        });
    }
};
