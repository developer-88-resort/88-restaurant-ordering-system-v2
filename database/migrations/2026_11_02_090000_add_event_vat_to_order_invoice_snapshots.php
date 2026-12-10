<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Event pricing: an event (e.g. a corporate booking quoted VAT-exclusive)
 * pays the bill + 12% VAT. event_vat marks such an invoice; event_vat_amount
 * is what that added to the bill, so Reports can show it on its own line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_invoice_snapshots', function (Blueprint $table) {
            $table->boolean('event_vat')->default(false)->after('vat_exemption_amount');
            $table->decimal('event_vat_amount', 12, 2)->default(0)->after('event_vat');
        });
    }

    public function down(): void
    {
        Schema::table('order_invoice_snapshots', function (Blueprint $table) {
            $table->dropColumn(['event_vat', 'event_vat_amount']);
        });
    }
};
