<?php

namespace Tests\Feature;

use App\Enums\InvoiceSnapshotStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\DiscountRule;
use App\Models\Order;
use App\Models\OrderInvoiceSnapshot;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\User;
use Database\Seeders\DiscountRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Discounts and the Senior / PWD VAT exemption read the same everywhere: the
 * Tax & Discount cards, Sales by Area and the receipts. On 2026-10-18 Sales by
 * Area showed ₱1,703.42 "Less discounts" against ₱1,695.92 on the cards — it
 * took gross − due, which also holds the PWD's ₱7.50 VAT exemption.
 */
class ReportDiscountReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Space $space;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DiscountRuleSeeder::class);
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        Setting::current()->update(['tax_registration_type' => 'vat', 'tax_rate' => 12, 'prices_include_vat' => true, 'service_charge_enabled' => false]);
        $area = Area::create(['name' => 'KR', 'slug' => 'kr', 'sort_order' => 1, 'is_active' => true]);
        $category = SpaceCategory::create(['area_id' => $area->id, 'name' => 'KR', 'slug' => 'kr', 'is_active' => true]);
        $this->space = Space::create(['area_id' => $area->id, 'category_id' => $category->id, 'name' => 'KR 1', 'status' => 'available', 'sort_order' => 1]);
    }

    public function test_cards_sales_by_area_and_receipts_agree_on_discounts_and_the_vat_exemption(): void
    {
        $pwd = DiscountRule::where('code', 'pwd')->firstOrFail();
        $senior = DiscountRule::where('code', 'senior_citizen')->firstOrFail();
        $amount = DiscountRule::where('code', 'custom_amount')->firstOrFail();

        // The 2026-10-18 case: a PWD on a ₱70 drink of a ₱1,700 bill.
        [$order1, $drink] = $this->order([['Drink', '70.00'], ['Set', '1630.00']]);
        $this->pay($order1, [['rule_id' => $pwd->id, 'qualified_name' => 'J. Cruz', 'id_number' => 'PWD-1', 'item_ids' => [$drink->id]]], '1680.00');

        // A custom amount off.
        [$order2] = $this->order([['Platter', '680.00']]);
        $this->pay($order2, [['rule_id' => $amount->id, 'entered_value' => '136', 'reason' => 'Promo']], '544.00');

        // A senior on everything.
        [$order3, $soup] = $this->order([['Soup', '450.00']]);
        $due3 = $this->pay($order3, [['rule_id' => $senior->id, 'qualified_name' => 'L. Santos', 'id_number' => 'SC-1', 'item_ids' => [$soup->id]]]);

        // A discounted invoice that was voided — counted nowhere.
        [$order4] = $this->order([['Beer', '1000.00']]);
        $this->pay($order4, [['rule_id' => $amount->id, 'entered_value' => '100', 'reason' => 'Wrong']], '900.00');
        $this->actingAs($this->admin)->patch(route('orders.void-payment', $order4), ['void_reason' => 'Rang up twice'])->assertSessionHasNoErrors();
        $this->assertSame(InvoiceSnapshotStatus::Voided, OrderInvoiceSnapshot::where('order_id', $order4->id)->sole()->status);

        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $response = $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))->assertOk();
        $tax = $response->viewData('taxSummary');
        $area = $response->viewData('areaSales');

        // What the receipts print: the active invoices.
        $active = OrderInvoiceSnapshot::where('status', InvoiceSnapshotStatus::Active)->get();
        $receiptDiscounts = round((float) $active->sum('discount_amount'), 2);
        $receiptExemption = round((float) $active->sum('vat_exemption_amount'), 2);
        $this->assertSame(7.50, (float) OrderInvoiceSnapshot::where('order_id', $order1->id)->where('status', 'active')->value('vat_exemption_amount'));

        // Discounts: cards == Sales by Area == receipts (the voided ₱100 nowhere).
        $this->assertSame($receiptDiscounts, round((float) $tax['totalDiscounts'], 2));
        $this->assertSame($receiptDiscounts, round((float) $area->sum('discounts'), 2));
        // VAT exemption: its own line, the same three ways, not in the discounts.
        $this->assertSame($receiptExemption, round((float) $tax['vatExemptionAmount'], 2));
        $this->assertSame($receiptExemption, round((float) $area->sum('vat_exemption'), 2));
        $this->assertGreaterThan(7.49, $receiptExemption);
        // And the whole thing ties out.
        $gross = round((float) $area->sum('gross_sales'), 2);
        $this->assertSame(round((float) $tax['netAmountCollected'], 2), round($gross - $receiptDiscounts - $receiptExemption, 2));
        $this->assertSame(round((float) $tax['netAmountCollected'], 2), round((float) $area->sum('total_revenue'), 2));
        $this->assertSame(round(1680 + 544 + $due3, 2), round((float) $tax['netAmountCollected'], 2));

        $response->assertSee('SC/PWD VAT Exemption')->assertSee('Less SC/PWD VAT exemption');
        $this->get(route('superadmin.reports.pdf', ['range' => 'today']))->assertOk();

        // The PWD receipt shows the same two figures.
        $this->get(route('orders.receipt', $order1))->assertOk()->assertSee('12.50')->assertSee('7.50');
    }

    /** @return array{0: Order, 1: OrderItem} */
    private function order(array $lines): array
    {
        static $n = 0;
        $n++;
        $total = array_sum(array_map(fn ($line) => (float) $line[1], $lines));
        $order = Order::create([
            'order_number' => sprintf('88-RC-%03d', $n), 'order_type' => 'dine_in', 'area_id' => $this->space->area_id,
            'space_category_id' => $this->space->category_id, 'space_id' => $this->space->id,
            'status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => number_format($total, 2, '.', ''),
        ]);
        $first = null;
        foreach ($lines as [$name, $price]) {
            $item = OrderItem::create(['order_id' => $order->id, 'item_name' => $name, 'unit_price' => $price, 'quantity' => 1, 'subtotal' => $price]);
            $first ??= $item;
        }

        return [$order, $first];
    }

    /** Pays the bill in cash for exactly what's due; returns what was due. */
    private function pay(Order $order, array $discounts, ?string $amount = null): float
    {
        $amount ??= '1000000.00'; // cash: the server applies only what's due
        $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", [
            'discounts' => $discounts,
            'payments' => [['method' => 'cash', 'amount' => $amount, 'tendered_amount' => $amount]],
        ])->assertSessionHasNoErrors();

        return (float) $order->fresh()->currentInvoiceSnapshot->total_amount_due;
    }
}
