<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The Minibar POS's own menu, as on its printed menu (Snacks, Beverages,
 * Korean Ice Cream, Refreshers; given by the user 2026-10-21). It is NOT a
 * copy of the restaurant's menu.
 *
 * Only adds, and only once: when the Minibar already has one of these
 * categories this does nothing, so it never touches what staff change
 * afterwards. Other Minibar categories (SOUVENIR, moved over by the
 * split_massage_and_minibar migration) don't stop it.
 * Flavors at the same price (Coke Regular/Zero, French Fries flavors…) are
 * variants of one item.
 *
 *   php artisan db:seed --class=MinibarMenuSeeder
 */
class MinibarMenuSeeder extends Seeder
{
    /** category => [[name, price, description, [variant names]], …] */
    private const MENU = [
        'SNACKS' => [
            ['KIM BAP (김밥)', 500, '2 pcs. Korean rice roll'],
            ['RAMYEON (라면)', 350, 'Korean spicy noodle'],
            ['JJAPAGETTI (짜장라면)', 350, 'Black bean instant noodle'],
            ['RAKBOKKI (라볶이)', 500, 'Spicy rice cake & ramyeon in gochujang sauce'],
            ['TTEOKBOKKI (떡볶이)', 450, 'Stir-fried rice cake'],
            ['JJAJANGMYEON (짜장면)', 400, 'Korean black noodles'],
            ['ODENTANG (오뎅탕)', 400, 'Fish cake soup (5 pcs.)'],
        ],
        'DUMPLINGS' => [
            ['MAN DOO (만두)', 360, 'Steamed Korean dumplings'],
            ['GUNMANDU (군만두)', 300, 'Pan-fried dumplings'],
        ],
        'SANDWICHES & FRIES' => [
            ['BURGER W/ FRIES AND ICED TEA (버거세트)', 300, null],
            ['FRENCH FRIES (감자 튀김)', 230, null, ['Sour Cream', 'Cheese', 'Barbecue', 'Salt', 'Plain']],
            ['CLUBHOUSE SANDWICH (클럽하우스 샌드위치)', 520, null],
            ['HOTDOG SANDWICH (핫도그 샌드위치)', 200, 'Per piece'],
            ['HOTDOG SANDWICH WITH FRIES & ICED TEA (핫도그 샌드위치와 감자튀김)', 300, null],
            ['SAUSAGE (소세지)', 170, 'Per piece', ['Spicy Sausage', 'Plain Sausage']],
        ],
        'BEVERAGES' => [
            ['COKE IN CAN', 85, null, ['Regular', 'Zero']],
            ['ROYAL IN CAN', 85, null],
            ['SPRITE IN CAN', 85, null],
            ['1.5 L COKE', 220, null, ['Regular', 'Zero']],
            ['1.5 L ROYAL', 220, null],
            ['1.5 L SPRITE', 220, null],
            ['BOTTLED WATER', 75, null],
            ['ICED TEA PITCHER', 300, null],
        ],
        'SOJU, WINE & BEER' => [
            ['SOJU', 350, null],
            ['RICE WINE', 390, null],
            ['SAN MIG PILSEN', 110, 'Canned / bottled'],
            ['SAN MIG LIGHT', 120, 'Canned / bottled'],
            ['SAN MIG APPLE', 120, 'Canned / bottled'],
        ],
        'KOREAN ICE CREAM' => [
            ['MELONA ICE CREAM', 70, null],
            ['SAMANCO', 110, null, ['Strawberry', 'Choco', 'Red Bean']],
            ['ENCHO BAR', 70, null],
            ['PANGTOA', 120, null, ['Chocolate', 'Cookies & Cream']],
            ['BRAVO CONE', 120, null, ['Chocolate', 'Vanilla']],
        ],
        'REFRESHERS' => [
            ['HALO HALO', 230, null],
            ['MANGO GRAHAM', 230, null],
            ['BUKO JUICE', 150, null],
        ],
        'HOT / ICED DRINKS' => [
            ['HOT MOCHA', 210, null],
            ['HOT COFFEE', 120, null],
            ['HOT CHOCO', 210, null],
            ['ICED MOCHA', 210, null],
            ['ICED COFFEE', 150, null],
            ['ICED CHOCO', 210, null],
        ],
        'LEMONADE' => [
            ['HOT LEMONADE', 170, null],
            ['ICED LEMON', 170, null],
            ['ORANGE JUICE', 170, null],
        ],
        'SHAKES' => [
            ['WATERMELON SHAKE', 200, null],
            ['PINEAPPLE SHAKE', 210, null],
            ['YELLOW MANGO SHAKE', 210, null],
            ['GREEN MANGO SHAKE', 210, null],
            ['STRAWBERRY SHAKE', 220, null],
        ],
    ];

    public function run(): void
    {
        if (DB::table('menu_categories')->where('department', 'minibar')->whereIn('name', array_keys(self::MENU))->exists()) {
            $this->command?->warn('The Minibar already has a menu; nothing was added.');

            return;
        }

        $now = now();
        $categories = 0;
        $items = 0;

        DB::transaction(function () use ($now, &$categories, &$items) {
            $categorySort = 0;
            foreach (self::MENU as $categoryName => $rows) {
                $categoryId = DB::table('menu_categories')->insertGetId([
                    'name' => $categoryName,
                    'department' => 'minibar',
                    'sort_order' => ++$categorySort,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $categories++;

                foreach ($rows as $itemSort => $row) {
                    [$name, $price, $description] = $row;
                    $itemId = DB::table('menu_items')->insertGetId([
                        'menu_category_id' => $categoryId,
                        'department' => 'minibar',
                        'name' => $name,
                        'description' => $description,
                        'price' => $price,
                        'pricing_type' => 'fixed',
                        'sort_order' => $itemSort + 1,
                        'availability_status' => 'available',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $items++;

                    foreach ($row[3] ?? [] as $variantSort => $variant) {
                        DB::table('menu_item_variants')->insert([
                            'menu_item_id' => $itemId,
                            'name' => $variant,
                            'price' => $price,
                            'sort_order' => $variantSort,
                            'is_default' => $variantSort === 0,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            }
        });

        $this->command?->info("Minibar menu added: {$categories} categories, {$items} items.");
    }
}
