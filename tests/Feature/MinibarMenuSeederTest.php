<?php

namespace Tests\Feature;

use Database\Seeders\MinibarMenuSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * On deploy the migration moves SOUVENIR into the Minibar first; the
 * Minibar's own menu must still be added after it, and only once.
 */
class MinibarMenuSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_adds_the_menu_beside_the_moved_souvenir_category_and_only_once(): void
    {
        DB::table('menu_categories')->insert(['name' => 'SOUVENIR', 'department' => 'minibar', 'sort_order' => 1, 'is_active' => true]);

        $this->seed(MinibarMenuSeeder::class);

        $names = DB::table('menu_categories')->where('department', 'minibar')->pluck('name');
        $this->assertContains('SOUVENIR', $names);
        $this->assertContains('SNACKS', $names);
        $this->assertContains('BEVERAGES', $names);
        $items = DB::table('menu_items')->where('department', 'minibar')->count();
        $this->assertGreaterThan(0, $items);

        // A second run adds nothing.
        $this->seed(MinibarMenuSeeder::class);
        $this->assertSame($names->count(), DB::table('menu_categories')->where('department', 'minibar')->count());
        $this->assertSame($items, DB::table('menu_items')->where('department', 'minibar')->count());
    }
}
