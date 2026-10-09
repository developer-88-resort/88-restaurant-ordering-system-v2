<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\DiscountRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DiscountRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sales by Area adds up to Net Collected: same invoices, same basis (after
 * discounts, by when the invoice was issued), takeout orders included.
 */
class ReportAreaSalesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DiscountRuleSeeder::class);
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        Setting::current()->update(['tax_registration_type' => 'non_vat', 'service_charge_enabled' => false]);
    }

    public function test_sales_by_area_adds_up_to_net_collected_with_discounts_and_takeout(): void
    {
        $kubo = Area::create(['name' => 'KUBO', 'slug' => 'kubo', 'sort_order' => 1, 'is_active' => true]);
        $kr = Area::create(['name' => 'KR', 'slug' => 'kr', 'sort_order' => 2, 'is_active' => true]);
        $discount = DiscountRule::where('code', 'custom_percent')->firstOrFail();

        $this->pay($this->order($kubo, '1000.00'), [['rule_id' => $discount->id, 'entered_value' => '10', 'reason' => 'Promo']], '900.00');
        $this->pay($this->order($kubo, '500.00'), [], '500.00');
        $this->pay($this->order($kr, '300.00'), [], '300.00');
        $this->pay($this->order(null, '250.00', 'takeout'), [], '250.00');

        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $response = $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))->assertOk();

        $net = (float) $response->viewData('taxSummary')['netAmountCollected'];
        $areas = $response->viewData('areaSales')->keyBy('area_name');

        $this->assertSame(1950.0, $net);
        $this->assertSame($net, (float) $response->viewData('areaSales')->sum('total_revenue'), 'Sales by Area must add up to Net Collected.');
        $this->assertSame([1500.0, 1400.0, 100.0], [$areas['KUBO']->gross_sales, $areas['KUBO']->total_revenue, $areas['KUBO']->less]);
        $this->assertSame(250.0, $areas['Takeout (no table)']->total_revenue);
        $this->assertSame(100.0, round((float) $response->viewData('areaSales')->sum('percent'), 1));

        $response->assertSee('adds up to Net Collected');
        $this->get(route('superadmin.reports.pdf', ['range' => 'today']))->assertOk();
    }

    public function test_where_it_comes_from_ties_the_ihawan_tally_to_sales_by_area(): void
    {
        $table = Area::create(['name' => 'TABLE', 'slug' => 'table', 'sort_order' => 1, 'is_active' => true]);
        $kr = Area::create(['name' => 'KR', 'slug' => 'kr', 'sort_order' => 2, 'is_active' => true]);
        $room = \App\Models\Room::where('room_no', '511')->value('id');

        $this->payWith($this->order($table, '1000.00'), [['method' => 'cash', 'amount' => '615.00'], ['method' => 'room_charge', 'amount' => '385.00', 'room_id' => $room]]);
        $this->payWith($this->order($kr, '500.00'), [['method' => 'gcash', 'amount' => '500.00', 'reference' => 'G1']]);
        $this->payWith($this->order(null, '250.00', 'takeout'), [['method' => 'cash', 'amount' => '250.00']]);

        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $response = $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))->assertOk();

        $breakdown = $response->viewData('mainAreaBreakdown');
        $rows = $breakdown['rows']->keyBy('area_name');
        $areaSales = $response->viewData('areaSales')->keyBy('area_name');

        // Collected adds up to the IHAWAN Grand Total…
        $this->assertSame((float) $response->viewData('paymentMethodsTotal'), $breakdown['collected']);
        $this->assertSame(1365.0, $breakdown['collected']);
        // …and each area's Collected + Charged is its Sales by Area line.
        $this->assertSame([615.0, 385.0, 1000.0], [$rows['TABLE']->collected, $rows['TABLE']->charged, $rows['TABLE']->total]);
        foreach ($rows as $name => $row) {
            $this->assertSame($areaSales[$name]->total_revenue, $row->total, "{$name} must match Sales by Area.");
        }
        $this->assertSame('Takeout (no table)', $breakdown['rows']->last()->area_name);

        $response->assertSee('Where it comes from');
        $this->get(route('superadmin.reports.pdf', ['range' => 'today']))->assertOk();
    }

    private function payWith(Order $order, array $payments): void
    {
        $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", ['payments' => $payments])->assertSessionHasNoErrors();
    }

    private function order(?Area $area, string $total, string $type = 'dine_in'): Order
    {
        static $n = 0;
        $n++;
        $order = Order::create([
            'order_number' => sprintf('88-AR-%03d', $n), 'order_type' => $type, 'area_id' => $area?->id,
            'status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => $total,
        ]);
        OrderItem::create(['order_id' => $order->id, 'item_name' => 'Item', 'unit_price' => $total, 'quantity' => 1, 'subtotal' => $total]);

        return $order;
    }

    private function pay(Order $order, array $discounts, string $amount): void
    {
        $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", [
            'discounts' => $discounts,
            'payments' => [['method' => 'cash', 'amount' => $amount]],
        ])->assertSessionHasNoErrors();
    }
}
