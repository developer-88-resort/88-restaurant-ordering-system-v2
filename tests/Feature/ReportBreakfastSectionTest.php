<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Room;
use App\Models\Setting;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Breakfast is tallied on its own: an order with a BREAKFAST item counts in
 * the Breakfast section, whatever table it sat at, and in no other tally.
 */
class ReportBreakfastSectionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Area $area;

    private MenuItem $breakfast;

    private MenuItem $coffee;

    protected function setUp(): void
    {
        parent::setUp();

        // Breakfast is tallied apart from Oct 8 on (ReportController::BREAKFAST_FROM).
        $this->travelTo(\Carbon\Carbon::parse('2026-10-09 10:00:00'));

        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $this->area = Area::create(['name' => 'Resto', 'slug' => 'resto', 'sort_order' => 1, 'is_active' => true]);
        Setting::current()->update(['tax_registration_type' => 'non_vat', 'service_charge_enabled' => false]);

        $this->breakfast = MenuItem::create(['menu_category_id' => MenuCategory::create(['name' => 'BREAKFAST', 'sort_order' => 1, 'is_active' => true])->id, 'name' => 'BREAKFAST MEAL BANGUS', 'price' => '300.00']);
        $this->coffee = MenuItem::create(['menu_category_id' => MenuCategory::create(['name' => 'JUICE / SHAKES / COFFEE', 'sort_order' => 2, 'is_active' => true])->id, 'name' => 'Coffee', 'price' => '100.00']);
    }

    public function test_breakfast_orders_get_their_own_section_and_leave_every_other_tally(): void
    {
        $kr = $this->space('KR', 'KR 1');
        $koldtb = $this->space('Korean-OLDTB', 'KOLD-R 4');

        $this->order($kr, [$this->coffee], [['method' => 'cash', 'amount' => '100.00']]);
        $this->order($kr, [$this->breakfast], [['method' => 'other', 'amount' => '300.00']]);
        $this->order($koldtb, [$this->breakfast, $this->breakfast], [['method' => 'other', 'amount' => '600.00', 'notes' => 'Room 511']]);
        $this->order($koldtb, [$this->coffee], [['method' => 'cash', 'amount' => '100.00']]);

        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $response = $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))->assertOk();

        // Main tables and Korean-OLDTB keep only their coffee.
        $response->assertViewHas('paymentMethodsTotal', 100.0);
        $response->assertViewHas('separateSections', function ($sections) {
            $koldtb = $sections->firstWhere('key', 'korean_oldtb');
            $breakfast = $sections->firstWhere('key', 'breakfast');

            // Complimentary: its own line, not collected, not in the Grand Total.
            return $koldtb['grandTotal'] === 100.0
                && $breakfast['paymentMethodsTotal'] === 0.0
                && ! $breakfast['paymentMethods']->contains('payment_method', 'other')
                && $breakfast['complimentaryTotal'] === 900.0
                && $breakfast['complimentaryCount'] === 2
                && $breakfast['grandTotal'] === 0.0
                && $breakfast['breakfastOrders']->count() === 2;
        });

        $response->assertSee('Orders with a breakfast item')->assertSee('Complimentary (Others)');
        $this->get(route('superadmin.reports.pdf', ['range' => 'today']))->assertOk();
    }

    public function test_regular_menu_added_to_a_breakfast_is_counted_there_and_marked(): void
    {
        $kr = $this->space('KR', 'KR 1');
        $mixed = $this->order($kr, [$this->breakfast, $this->coffee], [['method' => 'other', 'amount' => '400.00']]);

        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $response = $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))->assertOk();

        $response->assertViewHas('paymentMethodsTotal', 0.0);
        $response->assertViewHas('separateSections', function ($sections) use ($mixed) {
            $breakfast = $sections->firstWhere('key', 'breakfast');
            $row = $breakfast['breakfastOrders']->sole();

            return $row->order->is($mixed)
                && $breakfast['complimentaryTotal'] === 400.0
                && $breakfast['breakfastMenuTotal'] === 300.0
                && $breakfast['regularMenuTotal'] === 100.0
                && $row->lines->firstWhere('name', 'Coffee')->breakfast === false
                && $row->lines->firstWhere('name', 'BREAKFAST MEAL BANGUS')->breakfast === true;
        });
        $response->assertSee('Regular menu');
    }

    public function test_days_before_october_8_keep_breakfast_in_its_tables_section(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-10-07 09:00:00'));
        $koldtb = $this->space('Korean-OLDTB', 'KOLD-R 4');
        $this->order($koldtb, [$this->breakfast], [['method' => 'cash', 'amount' => '300.00']]);

        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))
            ->assertOk()
            ->assertViewHas('separateSections', fn ($sections) => $sections->firstWhere('key', 'korean_oldtb')['grandTotal'] === 300.0
                && $sections->firstWhere('key', 'breakfast')['grandTotal'] === 0.0);
    }

    private function space(string $category, string $name): Space
    {
        $cat = SpaceCategory::firstOrCreate(['area_id' => $this->area->id, 'name' => $category], ['slug' => strtolower($category), 'is_active' => true]);

        return Space::create(['area_id' => $this->area->id, 'category_id' => $cat->id, 'name' => $name, 'status' => 'available', 'sort_order' => 1]);
    }

    /**
     * @param  list<MenuItem>  $items
     */
    private function order(Space $space, array $items, array $payments): Order
    {
        static $n = 0;
        $n++;
        $total = collect($items)->sum(fn (MenuItem $item) => (float) $item->price);

        $order = Order::create([
            'order_number' => sprintf('88-BF-%03d', $n), 'order_type' => 'dine_in', 'area_id' => $this->area->id,
            'space_category_id' => $space->category_id, 'space_id' => $space->id,
            'status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => number_format($total, 2, '.', ''),
        ]);
        foreach ($items as $item) {
            OrderItem::create(['order_id' => $order->id, 'menu_item_id' => $item->id, 'item_name' => $item->name, 'unit_price' => $item->price, 'quantity' => 1, 'subtotal' => $item->price]);
        }

        $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", ['payments' => $payments])->assertSessionHasNoErrors();

        return $order;
    }
}
