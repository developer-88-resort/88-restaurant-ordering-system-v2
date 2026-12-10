<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales by Cuisine (Reports): a dish's own cuisine, for one that doesn't
 * belong with the rest of its category (Japchae under NOODLES). Null, the
 * default, follows the menu category's cuisine. Reports only: the menu and
 * its categories stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->string('cuisine', 20)->nullable()->after('menu_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropColumn('cuisine');
        });
    }
};
