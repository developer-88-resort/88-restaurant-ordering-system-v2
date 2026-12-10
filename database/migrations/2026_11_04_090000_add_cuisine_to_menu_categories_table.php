<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales by Cuisine (Reports): each restaurant menu category counts toward
 * Filipino food, Korean food or Others. The restaurant's current categories
 * start out sorted by name; anything not listed (drinks, desserts, event,
 * and the ones still to be decided) starts as Others and is changed in
 * Menu Management.
 */
return new class extends Migration
{
    private const KOREAN = [
        'BULGOGI RICE BOWLS', 'KOREA SNACK', 'KOREAN APPETIZERS', 'KOREAN CHICKEN MENU',
        'KOREAN CHOCOLATE/SNACK', 'KOREAN FAMILY MEAL SET', 'KOREAN GRILL MEAT MENU',
        'KOREAN NOODLES', 'KOREAN SEAFOOD MENU', 'KOREAN SINGLE MEAL SET', 'KOREAN SPECIAL MENU',
    ];

    private const FILIPINO = [
        'APPETIZER', 'BEEF', 'BILAO SETS & SEAFOODS', 'BREAKFAST', 'CHICKEN',
        'FILIPINO CHICKEN SPECIALS', 'FILIPINO FAMILY MEAL SET', 'FRIED', 'GOAT', 'INIHAW',
        'NOODLES', 'PORK', 'PUSIT', 'RICE MEAL', 'SALADS', 'SANDWICH', 'SAVORY SNACKS',
        'SEAFOOD', 'SIDE DISH', 'SIZZLING', 'SOUPS', 'VEGETABLES',
    ];

    public function up(): void
    {
        Schema::table('menu_categories', function (Blueprint $table) {
            $table->string('cuisine', 20)->default('other')->after('department');
        });

        DB::table('menu_categories')->where('department', 'restaurant')->whereIn('name', self::KOREAN)->update(['cuisine' => 'korean']);
        DB::table('menu_categories')->where('department', 'restaurant')->whereIn('name', self::FILIPINO)->update(['cuisine' => 'filipino']);
    }

    public function down(): void
    {
        Schema::table('menu_categories', function (Blueprint $table) {
            $table->dropColumn('cuisine');
        });
    }
};
