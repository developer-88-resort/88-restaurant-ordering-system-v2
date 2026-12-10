<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Massage and Minibar get their own POS (App\Enums\Department): the same
 * ordering system on its own subdomain, with its own menu, spaces and
 * orders. This gives every ordering table its department and moves what
 * already belongs to them across:
 *
 * - Services accounts stay with the restaurant, so the restaurant's PIN
 *   sign-in keeps listing everyone it lists today. The Massage and Minibar
 *   POS accounts are given their department in User Management.
 * - Minibar: the MINIBAR space categories (with their spaces, sessions,
 *   orders and quotations), any MINIBAR menu category, and the SOUVENIR
 *   menu category (with their items). An area that also
 *   holds restaurant categories stays with the restaurant; the minibar
 *   categories move into a new MINIBAR area instead.
 * - Massage keeps its own pages and data (massage_services, massage_orders),
 *   now on the Massage POS: nothing of it moves.
 */
return new class extends Migration
{
    private const TABLES = ['menu_categories', 'menu_items', 'areas', 'space_categories', 'spaces', 'space_sessions', 'orders', 'quotations'];

    public function up(): void
    {
        DB::table('users')->where('department', 'services')->update(['department' => 'restaurant']);

        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->string('department', 20)->default('restaurant')->index();
            });
        }

        // Names only need to be unique within one POS: both may have DRINKS.
        Schema::table('menu_categories', function (Blueprint $table) {
            $table->dropUnique('menu_categories_name_unique');
            $table->unique(['department', 'name']);
        });
        Schema::table('areas', function (Blueprint $table) {
            $table->dropUnique('areas_slug_unique');
            $table->unique(['department', 'slug']);
        });

        DB::transaction(function () {
            $this->moveMinibar();
        });
    }

    private function moveMinibar(): void
    {
        $categories = DB::table('space_categories')->whereRaw('UPPER(name) LIKE ?', ['MINIBAR%'])->get();

        foreach ($categories->groupBy('area_id') as $areaId => $minibarCategories) {
            $sharesArea = DB::table('space_categories')
                ->where('area_id', $areaId)
                ->whereNotIn('id', $minibarCategories->pluck('id'))
                ->exists();

            if ($sharesArea) {
                $targetAreaId = $this->minibarArea();
                $spaceIds = DB::table('spaces')->whereIn('category_id', $minibarCategories->pluck('id'))->pluck('id');

                DB::table('space_categories')->whereIn('id', $minibarCategories->pluck('id'))->update(['area_id' => $targetAreaId]);
                DB::table('spaces')->whereIn('id', $spaceIds)->update(['area_id' => $targetAreaId]);
                DB::table('orders')->whereIn('space_id', $spaceIds)->update(['area_id' => $targetAreaId]);
                DB::table('quotations')->whereIn('space_id', $spaceIds)->update(['area_id' => $targetAreaId]);
            } else {
                DB::table('areas')->where('id', $areaId)->update(['department' => 'minibar']);
            }
        }

        $categoryIds = $categories->pluck('id');
        $spaceIds = DB::table('spaces')->whereIn('category_id', $categoryIds)->pluck('id');

        DB::table('space_categories')->whereIn('id', $categoryIds)->update(['department' => 'minibar']);
        DB::table('spaces')->whereIn('id', $spaceIds)->update(['department' => 'minibar']);
        DB::table('space_sessions')->whereIn('space_id', $spaceIds)->update(['department' => 'minibar']);
        DB::table('orders')->whereIn('space_id', $spaceIds)->update(['department' => 'minibar']);
        DB::table('quotations')->whereIn('space_id', $spaceIds)->update(['department' => 'minibar']);

        // The Minibar's own menu: any MINIBAR category, and SOUVENIR, which
        // only the minibar sells.
        $menuCategoryIds = DB::table('menu_categories')
            ->where(fn ($query) => $query->whereRaw('UPPER(name) LIKE ?', ['MINIBAR%'])->orWhereRaw('UPPER(name) = ?', ['SOUVENIR']))
            ->pluck('id');
        DB::table('menu_categories')->whereIn('id', $menuCategoryIds)->update(['department' => 'minibar']);
        DB::table('menu_items')->whereIn('menu_category_id', $menuCategoryIds)->update(['department' => 'minibar']);
    }

    private function minibarArea(): int
    {
        $existing = DB::table('areas')->where('department', 'minibar')->where('slug', 'minibar')->value('id');

        return $existing ?? DB::table('areas')->insertGetId([
            'name' => 'MINIBAR',
            'slug' => 'minibar',
            'department' => 'minibar',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('areas', function (Blueprint $table) {
            $table->dropUnique(['department', 'slug']);
            $table->unique('slug');
        });
        Schema::table('menu_categories', function (Blueprint $table) {
            $table->dropUnique(['department', 'name']);
            $table->unique('name');
        });

        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropIndex(['department']);
                $table->dropColumn('department');
            });
        }

        DB::table('users')->whereIn('department', ['massage', 'minibar'])->update(['department' => 'services']);
    }
};
