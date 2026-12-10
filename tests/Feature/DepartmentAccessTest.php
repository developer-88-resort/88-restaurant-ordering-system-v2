<?php

namespace Tests\Feature;

use App\Enums\Department;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use App\Support\CurrentDepartment;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Three POS on one app (App\Enums\Department): the restaurant on the main
 * domain, Massage and Minibar on the POS subdomain. Each account works only
 * in its own POS and on its own address; Massage and Minibar never see each
 * other's menu or orders. Reports stay combined for every Admin; a
 * Superadmin uses both addresses and switches between Massage and Minibar.
 */
class DepartmentAccessTest extends TestCase
{
    use RefreshDatabase;

    private const MAIN = 'http://main.test';

    private const POS = 'http://pos.test';

    private const ORDERING_PAGES = ['superadmin.dashboard', 'orders.index', 'orders.create', 'kitchen.index', 'menu-items.index', 'spaces.index', 'quotations.index'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.pos_host' => 'pos.test', 'app.main_host' => 'main.test']);
    }

    private function member(UserRole $role, ?Department $department): User
    {
        return User::factory()->create(['role' => $role, 'department' => $department, 'is_active' => true]);
    }

    private function url(string $host, string $route, mixed $parameters = []): string
    {
        return $host.route($route, $parameters, absolute: false);
    }

    /** A menu item and an order owned by $department. */
    private function seedPos(Department $department, string $name): array
    {
        $category = MenuCategory::create(['name' => strtoupper($name), 'department' => $department, 'sort_order' => 1, 'is_active' => true]);
        $item = MenuItem::create(['menu_category_id' => $category->id, 'name' => $name, 'price' => 500]);
        $order = Order::create([
            'department' => $department,
            'order_type' => 'takeout',
            'order_number' => strtoupper(substr($name, 0, 2)).'-'.uniqid(),
            'status' => OrderStatus::Pending,
            'payment_status' => PaymentStatus::Unpaid,
            'total_amount' => '500.00',
        ]);

        return [$item, $order];
    }

    private function navKeys(User $user, string $host): array
    {
        $this->actingAs($user)->get($host.'/profile');

        return collect(Navigation::forUser($user))->flatMap(fn ($group) => array_column($group['items'], 'key'))->all();
    }

    public function test_a_menu_item_takes_its_category_s_department(): void
    {
        [$item] = $this->seedPos(Department::Minibar, 'San Mig Light');

        $this->assertSame(Department::Minibar, $item->fresh()->department);
    }

    public function test_each_pos_staff_opens_the_ordering_pages_on_their_own_address(): void
    {
        $cashier = $this->member(UserRole::Staff, Department::Restaurant);
        $therapist = $this->member(UserRole::Staff, Department::Massage);
        $arlene = $this->member(UserRole::Staff, Department::Minibar);

        foreach (self::ORDERING_PAGES as $route) {
            $this->actingAs($cashier)->get($this->url(self::MAIN, $route))->assertOk();

            // The Minibar does without Quotations; Massage without the
            // Kitchen and Spaces too.
            if ($route !== 'quotations.index') {
                $this->actingAs($arlene)->get($this->url(self::POS, $route))->assertOk();
            }
            if (! in_array($route, ['kitchen.index', 'quotations.index', 'spaces.index'], true)) {
                $this->actingAs($therapist)->get($this->url(self::POS, $route))->assertOk();
            }
        }
    }

    public function test_an_account_on_the_other_system_s_address_is_signed_out_and_sent_to_its_own(): void
    {
        $arlene = $this->member(UserRole::Staff, Department::Minibar);
        $this->actingAs($arlene)->get($this->url(self::MAIN, 'orders.index'))
            ->assertRedirect(self::POS.'/login');
        $this->assertGuest();

        $cashier = $this->member(UserRole::Staff, Department::Restaurant);
        $this->actingAs($cashier)->get($this->url(self::POS, 'orders.index'))
            ->assertRedirect(self::MAIN.'/login');
        $this->assertGuest();
    }

    public function test_minibar_never_sees_massage_orders_or_menu_and_back(): void
    {
        [$massageItem, $massageOrder] = $this->seedPos(Department::Massage, 'Swedish Massage');
        [$minibarItem, $minibarOrder] = $this->seedPos(Department::Minibar, 'San Mig Light');
        $therapist = $this->member(UserRole::Staff, Department::Massage);
        $arlene = $this->member(UserRole::Staff, Department::Minibar);

        $this->actingAs($arlene)->get($this->url(self::POS, 'orders.show', $minibarOrder))->assertOk();
        $this->actingAs($arlene)->get($this->url(self::POS, 'orders.show', $massageOrder))->assertNotFound();
        $this->actingAs($therapist)->get($this->url(self::POS, 'orders.show', $minibarOrder))->assertNotFound();

        $this->actingAs($arlene)->get($this->url(self::POS, 'menu-items.index'))
            ->assertSee('San Mig Light')->assertDontSee('Swedish Massage');
        $this->actingAs($therapist)->get($this->url(self::POS, 'menu-items.index'))
            ->assertSee('Swedish Massage')->assertDontSee('San Mig Light');
    }

    public function test_one_pos_cannot_ring_up_another_s_menu_item(): void
    {
        [$massageItem] = $this->seedPos(Department::Massage, 'Swedish Massage');
        [, $minibarOrder] = $this->seedPos(Department::Minibar, 'San Mig Light');
        $arlene = $this->member(UserRole::Staff, Department::Minibar);

        $this->actingAs($arlene)
            ->post($this->url(self::POS, 'orders.items.store', $minibarOrder), ['menu_item_id' => $massageItem->id, 'quantity' => 1])
            ->assertSessionHasErrors('menu_item_id');

        $this->assertDatabaseMissing('order_items', ['menu_item_id' => $massageItem->id]);
    }

    public function test_orders_taken_on_the_pos_get_its_own_numbers(): void
    {
        CurrentDepartment::set(Department::Minibar);
        $this->assertStringStartsWith('MB-', \App\Services\OrderNumberGenerator::generate());
        $this->assertSame('88HSR-MB-001', \App\Services\InvoiceNumberGenerator::generate('88HSR'));

        CurrentDepartment::set(Department::Restaurant);
        $this->assertStringStartsWith('88-', \App\Services\OrderNumberGenerator::generate());
        $this->assertSame('88HSR-001', \App\Services\InvoiceNumberGenerator::generate('88HSR'));
    }

    public function test_weigh_and_promotions_stay_with_the_restaurant(): void
    {
        $boss = $this->member(UserRole::Superadmin, null);

        $this->actingAs($boss)->get($this->url(self::POS, 'weigh.station'))->assertForbidden();
        $this->actingAs($boss)->get($this->url(self::POS, 'superadmin.promotions.index'))->assertForbidden();
        $this->actingAs($boss)->get($this->url(self::MAIN, 'weigh.station'))->assertOk();

        $keys = $this->navKeys($this->member(UserRole::Admin, Department::Massage), self::POS);
        $this->assertContains('orders', $keys);
        $this->assertContains('reports', $keys);
        $this->assertNotContains('weigh', $keys);
        $this->assertNotContains('promotions', $keys);
    }

    public function test_the_massage_pos_only_renames_two_sidebar_items(): void
    {
        $sidebar = function (User $user, string $host) {
            $this->actingAs($user)->get($host.'/profile');

            return collect(Navigation::forUser($user))->mapWithKeys(fn ($group) => [$group['key'] => array_column($group['items'], 'label', 'key')])->all();
        };

        $restaurant = $sidebar($this->member(UserRole::Admin, Department::Restaurant), self::MAIN);
        $minibar = $sidebar($this->member(UserRole::Admin, Department::Minibar), self::POS);
        $massage = $sidebar($this->member(UserRole::Admin, Department::Massage), self::POS);

        // Same groups and order as the Minibar; two names differ, and
        // Massage has no Spaces or Kitchen.
        $this->assertSame('Massage Orders', $massage['operations']['orders']);
        $this->assertSame('Massage Services', $massage['management']['menu-items']);
        $this->assertSame('Overview', $massage['dashboard']['overview']);
        $this->assertSame(array_keys($minibar), array_keys($massage));
        foreach ($minibar as $group => $items) {
            $this->assertSame(array_values(array_diff(array_keys($items), ['spaces', 'kitchen'])), array_keys($massage[$group]));
        }
        $this->assertSame(['orders'], array_keys($massage['operations']));
        // Neither has the restaurant's Quotations; the Minibar keeps a Kitchen.
        $this->assertSame(['orders', 'kitchen', 'spaces'], array_keys($minibar['operations']));
        $this->assertContains('kitchen', array_keys($restaurant['operations']));
        $this->assertContains('quotations', array_keys($restaurant['operations']));

        $this->assertSame('Order Management', $restaurant['operations']['orders']);
        $this->assertSame('Order Management', $minibar['operations']['orders']);
        $this->assertSame('Menu Management', $minibar['management']['menu-items']);
    }

    public function test_only_the_restaurant_has_quotations_and_only_it_and_the_minibar_a_kitchen(): void
    {
        $cashier = $this->member(UserRole::Admin, Department::Restaurant);

        foreach ([Department::Massage, Department::Minibar, Department::Cosmetics] as $department) {
            $member = $this->member(UserRole::Admin, $department);
            $kitchen = $department === Department::Minibar;

            foreach (['quotations.index', 'quotations.create'] as $route) {
                $this->actingAs($member)->get($this->url(self::POS, $route))->assertNotFound();
            }
            $this->actingAs($member)->get($this->url(self::POS, 'kitchen.index'))->assertStatus($kitchen ? 200 : 404);

            $keys = $this->navKeys($member, self::POS);
            $kitchen ? $this->assertContains('kitchen', $keys) : $this->assertNotContains('kitchen', $keys);
            $this->assertNotContains('quotations', $keys);
            $this->assertContains('orders', $keys);

            CurrentDepartment::set($department);
            $tools = array_column(\App\Services\Assistant\AssistantTools::declarationsFor($member), 'name');
            $kitchen ? $this->assertContains('kitchen_queue', $tools) : $this->assertNotContains('kitchen_queue', $tools);
            $this->assertNotContains('quotations', $tools);
        }

        foreach (['kitchen.index', 'quotations.index'] as $route) {
            $this->actingAs($cashier)->get($this->url(self::MAIN, $route))->assertOk();
        }
        $keys = $this->navKeys($cashier, self::MAIN);
        $this->assertContains('kitchen', $keys);
        $this->assertContains('quotations', $keys);
    }

    public function test_the_superadmin_switches_between_massage_and_minibar(): void
    {
        [, $massageOrder] = $this->seedPos(Department::Massage, 'Swedish Massage');
        [, $minibarOrder] = $this->seedPos(Department::Minibar, 'San Mig Light');
        $boss = $this->member(UserRole::Superadmin, null);

        // Massage until they pick.
        $this->actingAs($boss)->get($this->url(self::POS, 'orders.show', $massageOrder))->assertOk();

        $this->actingAs($boss)->post($this->url(self::POS, 'pos.department.update'), ['department' => 'minibar'])->assertRedirect();
        $this->actingAs($boss)->get($this->url(self::POS, 'orders.show', $minibarOrder))->assertOk();
        $this->actingAs($boss)->get($this->url(self::POS, 'orders.show', $massageOrder))->assertNotFound();

        $this->actingAs($boss)->post($this->url(self::POS, 'pos.department.update'), ['department' => 'restaurant'])->assertSessionHasErrors('department');

        // Staff never get the switch.
        $arlene = $this->member(UserRole::Staff, Department::Minibar);
        $this->actingAs($arlene)->post($this->url(self::POS, 'pos.department.update'), ['department' => 'massage'])->assertForbidden();
    }

    public function test_the_sign_in_list_shows_only_this_address_s_accounts(): void
    {
        $this->member(UserRole::Staff, Department::Restaurant)->update(['name' => 'Resto Rita']);
        $this->member(UserRole::Staff, Department::Minibar)->update(['name' => 'Arlene']);

        $this->get(self::POS.'/login')->assertInertia(fn ($page) => $page
            ->where('posSystem', true)
            ->where('pinUsers', fn ($users) => collect($users)->pluck('name')->all() === ['Arlene']));
        $this->get(self::MAIN.'/login')->assertInertia(fn ($page) => $page
            ->where('posSystem', false)
            ->where('pinUsers', fn ($users) => collect($users)->pluck('name')->all() === ['Resto Rita']));
    }

    public function test_the_minibar_reports_live_on_the_minibar_pos_only(): void
    {
        [, $minibarOrder] = $this->seedPos(Department::Minibar, 'San Mig Light');
        $minibarOrder->update(['payment_status' => PaymentStatus::Paid]);
        $arlene = $this->member(UserRole::Admin, Department::Minibar);
        $resto = $this->member(UserRole::Admin, Department::Restaurant);

        $minibar = $this->actingAs($arlene)->get($this->url(self::POS, 'superadmin.reports.index', ['range' => 'month']))->assertOk()
            ->assertSee('Minibar Reports')->original->getData();
        $this->assertSame(500.0, (float) $minibar['totalRevenue']);

        // The restaurant's Reports: neither Minibar nor Massage is in it.
        $restaurant = $this->actingAs($resto)->get($this->url(self::MAIN, 'superadmin.reports.index', ['range' => 'month']))->assertOk()
            ->original->getData();
        $this->assertSame(0.0, (float) $restaurant['totalRevenue']);
        $this->assertArrayNotHasKey('massage', $restaurant['separateSections']->all());
        $this->assertArrayNotHasKey('minibar', $restaurant['separateSections']->all());
    }

    public function test_the_massage_reports_counts_massage_s_own_orders_on_the_massage_pos(): void
    {
        $massageAdmin = $this->member(UserRole::Admin, Department::Massage);

        // Taken on the Massage Orders page (massage_orders): one paid, one not.
        $paid = \App\Models\MassageOrder::create(['order_number' => 'MS-1024-001', 'room_number' => '204', 'status' => 'paid', 'total_amount' => 800, 'paid_at' => now(), 'created_by' => $massageAdmin->id]);
        \App\Models\MassagePayment::create(['massage_order_id' => $paid->id, 'payment_method' => 'cash', 'status' => 'recorded', 'amount' => 800, 'received_at' => now(), 'received_by' => $massageAdmin->id]);
        \App\Models\MassageOrder::create(['order_number' => 'MS-1024-002', 'room_number' => '205', 'status' => 'pending', 'total_amount' => 1000, 'created_by' => $massageAdmin->id]);

        $response = $this->actingAs($massageAdmin)->get($this->url(self::POS, 'superadmin.reports.index', ['range' => 'month']))->assertOk()
            ->assertSee('Massage Reports')->assertSee('Jump to section')
            // The ordering system's tables are not on it.
            ->assertDontSee(__('Tax & Discount Summary'))->assertDontSee(__('Best-Selling Items'));
        $data = $response->original->getData();

        $this->assertSame(800.0, (float) $data['totalRevenue']);
        $this->assertSame(1, $data['paidOrderCount']);
        $this->assertSame(1, $data['openOrderCount']);
        $this->assertSame(['massage'], $data['separateSections']->keys()->all());
        $this->assertSame(800.0, $data['separateSections']['massage']['grandTotal']);

        // All Time too, though Massage has no rows in `orders` to start it from.
        $paid->update(['created_at' => now()->subMonths(2), 'paid_at' => now()->subMonths(2)]);
        $allTime = $this->actingAs($massageAdmin)->get($this->url(self::POS, 'superadmin.reports.index', ['range' => 'all']))->assertOk()->original->getData();
        $this->assertSame(800.0, (float) $allTime['totalRevenue']);

        // And none of it on the restaurant's.
        $resto = $this->member(UserRole::Admin, Department::Restaurant);
        $restaurant = $this->actingAs($resto)->get($this->url(self::MAIN, 'superadmin.reports.index', ['range' => 'month']))->original->getData();
        $this->assertArrayNotHasKey('massage', $restaurant['separateSections']->all());
    }

    public function test_on_the_main_domain_a_superadmin_s_spaces_show_every_pos(): void
    {
        $area = \App\Models\Area::create(['name' => 'MINIBAR-MN', 'department' => Department::Minibar, 'sort_order' => 1, 'is_active' => true]);
        $category = \App\Models\SpaceCategory::create(['area_id' => $area->id, 'name' => 'MINIBAR-MN', 'is_active' => true]);
        $table = \App\Models\Space::create(['area_id' => $area->id, 'category_id' => $category->id, 'name' => 'MN-T 1', 'status' => 'available', 'sort_order' => 1]);
        [, $minibarOrder] = $this->seedPos(Department::Minibar, 'San Mig Light');
        $boss = $this->member(UserRole::Superadmin, null);
        $resto = $this->member(UserRole::Admin, Department::Restaurant);

        $this->assertSame(Department::Minibar, $table->fresh()->department);

        // The Superadmin sees the Minibar's area, marked, and manages its tables.
        $this->actingAs($boss)->get($this->url(self::MAIN, 'spaces.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('areas', fn ($areas) => collect($areas)->contains(fn ($a) => $a['name'] === 'MINIBAR-MN' && $a['pos_label'] === 'Minibar POS')));
        $this->actingAs($boss)->get($this->url(self::MAIN, 'spaces.edit', $table))->assertOk();
        $this->actingAs($boss)->patch($this->url(self::MAIN, 'spaces.update-status', $table), ['status' => 'maintenance'])->assertSessionHasNoErrors();
        $this->assertSame('maintenance', $table->fresh()->status->value);

        // A table added to the Minibar's area from here still belongs to the Minibar.
        $this->actingAs($boss)->post($this->url(self::MAIN, 'spaces.store'), ['category_id' => $category->id, 'name' => 'MN-T 2'])->assertSessionHasNoErrors();
        $this->assertSame(Department::Minibar, \App\Models\Space::withoutGlobalScope('department')->where('name', 'MN-T 2')->firstOrFail()->department);

        // Only Spaces: the rest of the main domain is still the restaurant's.
        $this->actingAs($boss)->get($this->url(self::MAIN, 'orders.show', $minibarOrder))->assertNotFound();

        // A restaurant admin keeps to the restaurant's spaces.
        $this->actingAs($resto)->get($this->url(self::MAIN, 'spaces.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('areas', fn ($areas) => ! collect($areas)->contains('name', 'MINIBAR-MN')));
        $this->actingAs($resto)->get($this->url(self::MAIN, 'spaces.edit', $table))->assertNotFound();
    }

    public function test_each_overview_s_popular_this_week_counts_only_its_own_pos(): void
    {
        foreach ([[Department::Restaurant, 'Breakfast Meal', 40], [Department::Cosmetics, 'Sunscreen', 2]] as [$department, $name, $quantity]) {
            [$item, $order] = $this->seedPos($department, $name);
            $order->update(['payment_status' => PaymentStatus::Paid]);
            \App\Models\OrderItem::create(['order_id' => $order->id, 'menu_item_id' => $item->id, 'item_name' => $name, 'unit_price' => 500, 'quantity' => $quantity, 'subtotal' => 500 * $quantity]);
        }

        $popular = fn (User $user, string $host) => $this->actingAs($user)->get($host.route('superadmin.dashboard', absolute: false))
            ->assertOk()->viewData('page')['props']['popularThisWeek'];

        $this->assertSame('Sunscreen', $popular($this->member(UserRole::Admin, Department::Cosmetics), self::POS)->item_name);
        $this->assertNull($popular($this->member(UserRole::Admin, Department::Minibar), self::POS));
        $this->assertSame('Breakfast Meal', $popular($this->member(UserRole::Admin, Department::Restaurant), self::MAIN)->item_name);
    }

    public function test_cosmetics_is_its_own_pos_like_the_minibar(): void
    {
        [, $minibarOrder] = $this->seedPos(Department::Minibar, 'San Mig Light');
        [, $cosmeticsOrder] = $this->seedPos(Department::Cosmetics, 'Sunscreen');
        $cosmetics = $this->member(UserRole::Admin, Department::Cosmetics);
        $arlene = $this->member(UserRole::Staff, Department::Minibar);

        // Its Overview and the Minibar's ordering pages, on the POS address
        // only; no Spaces (walk-in sales).
        foreach (['superadmin.dashboard', 'orders.index', 'orders.create', 'menu-items.index', 'superadmin.reports.index'] as $route) {
            $this->actingAs($cosmetics)->get($this->url(self::POS, $route))->assertOk();
        }
        $this->actingAs($cosmetics)->get($this->url(self::POS, 'spaces.index'))->assertNotFound();
        $this->actingAs($cosmetics)->get($this->url(self::POS, 'orders.index'))->assertSee('Cosmetics Orders');
        $this->actingAs($cosmetics)->get($this->url(self::MAIN, 'orders.index'))->assertRedirect(self::POS.'/login');

        // The Minibar's sidebar, two names changed and without Spaces.
        $this->actingAs($cosmetics)->get(self::POS.'/profile');
        $sidebar = collect(Navigation::forUser($cosmetics))->mapWithKeys(fn ($group) => [$group['key'] => array_column($group['items'], 'label', 'key')])->all();
        $this->assertSame(['orders' => 'Cosmetics Orders'], $sidebar['operations']);
        $this->assertSame('Products', $sidebar['management']['menu-items']);
        $this->assertSame('Overview', $sidebar['dashboard']['overview']);

        // Its own menu and orders; never the Minibar's, and back.
        $this->actingAs($cosmetics)->get($this->url(self::POS, 'orders.show', $cosmeticsOrder))->assertOk();
        $this->actingAs($cosmetics)->get($this->url(self::POS, 'orders.show', $minibarOrder))->assertNotFound();
        $this->actingAs($arlene)->get($this->url(self::POS, 'orders.show', $cosmeticsOrder))->assertNotFound();
        $this->actingAs($cosmetics)->get($this->url(self::POS, 'menu-items.index'))
            ->assertSee('Sunscreen')->assertDontSee('San Mig Light');

        // Its own Reports, and its own numbers.
        $this->actingAs($cosmetics)->get($this->url(self::POS, 'superadmin.reports.index'))->assertSee('Cosmetics Reports');
        CurrentDepartment::set(Department::Cosmetics);
        $this->assertStringStartsWith('CS-', \App\Services\OrderNumberGenerator::generate());
        $this->assertSame('88HSR-CS-001', \App\Services\InvoiceNumberGenerator::generate('88HSR'));

        // The Superadmin switches to it like the others.
        $boss = $this->member(UserRole::Superadmin, null);
        $this->actingAs($boss)->post($this->url(self::POS, 'pos.department.update'), ['department' => 'cosmetics'])->assertRedirect();
        $this->actingAs($boss)->get($this->url(self::POS, 'orders.show', $cosmeticsOrder))->assertOk();
    }

    public function test_the_superadmin_picks_one_of_the_three_departments(): void
    {
        $boss = $this->member(UserRole::Superadmin, null);
        $this->actingAs($boss)->withSession(['auth.password_confirmed_at' => time()]);

        $this->get($this->url(self::MAIN, 'superadmin.users.create'))->assertOk()
            ->assertSee(__('Massage'))->assertSee(__('Minibar'));

        $this->post($this->url(self::MAIN, 'superadmin.users.store'), [
            'name' => 'Arlene', 'role' => 'staff', 'department' => 'minibar', 'pin' => '482913', 'pin_confirmation' => '482913',
        ])->assertSessionHasNoErrors();

        $this->assertSame(Department::Minibar, User::where('name', 'Arlene')->firstOrFail()->department);
    }
}
