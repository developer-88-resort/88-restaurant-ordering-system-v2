<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Split bill: one order slip paid as up to five bills, each with its own
     * discounts, payments and receipt. The slip itself is Bill 1; Bills 2–5
     * are orders of their own (order_number "…-B2"), pointing back to it
     * through split_parent_id, so checkout, receipts and Reports work for
     * each exactly as for any slip.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('split_parent_id')->nullable()->after('merged_into_order_id')->constrained('orders')->nullOnDelete();
            $table->unsignedTinyInteger('bill_number')->nullable()->after('split_parent_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('split_parent_id');
            $table->dropColumn('bill_number');
        });
    }
};
