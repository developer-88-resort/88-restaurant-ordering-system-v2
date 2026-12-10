<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which thermal printer a job is for (App\Services\Printing\PrinterRouting):
 * every existing job was for the restaurant kitchen printer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('printer_jobs', function (Blueprint $table) {
            $table->string('printer', 20)->default('restaurant')->after('type')->index();
        });
    }

    public function down(): void
    {
        Schema::table('printer_jobs', function (Blueprint $table) {
            $table->dropIndex(['printer']);
            $table->dropColumn('printer');
        });
    }
};
