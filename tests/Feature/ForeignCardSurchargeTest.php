<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\User;
use Database\Seeders\DiscountRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A foreign card (e.g. Korean) pays a 12% surcharge on top of what it covers
 * of the bill: ₱85,950 → ₱96,264 on the terminal. The bill and sales don't
 * change; Reports count the surcharge as money collected.
 */
class ForeignCardSurchargeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Space $space;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $area = Area::create(['name' => 'KR', 'slug' => 'kr', 'sort_order' => 1, 'is_active' => true]);
        $category = SpaceCategory::create(['area_id' => $area->id, 'name' => 'KR', 'slug' => 'kr', 'is_active' => true]);
        $this->space = Space::create(['area_id' => $area->id, 'category_id' => $category->id, 'name' => 'KR 1', 'status' => 'available', 'sort_order' => 1]);
        Setting::current()->update(['tax_registration_type' => 'non_vat', 'service_charge_enabled' => false]);
    }

    public function test_the_bosses_example_85950_becomes_96264_on_the_terminal(): void
    {
        $order = $this->order('85950.00');

        $this->pay($order, [$this->card('85950.00', true)])->assertSessionHasNoErrors();

        $order->refresh();
        $payment = $order->payments->sole();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertTrue($payment->foreign_card);
        $this->assertSame('12.00', $payment->surcharge_percent);
        $this->assertSame('85950.00', $payment->amount, 'What it covers of the bill.');
        $this->assertSame('10314.00', $payment->surcharge_amount);
        $this->assertSame('85950.00', (string) $order->currentInvoiceSnapshot->total_amount_due, 'The bill itself is unchanged.');
    }

    public function test_only_the_part_paid_by_the_foreign_card_is_surcharged(): void
    {
        $order = $this->order('85950.00');

        $this->pay($order, [
            ['method' => 'cash', 'amount' => '50000.00'],
            $this->card('35950.00', true),
        ])->assertSessionHasNoErrors();

        $payments = $order->fresh()->payments->sortBy('id')->values();
        $this->assertSame(['0.00', '4314.00'], $payments->pluck('surcharge_amount')->all());
    }

    public function test_a_local_card_has_no_surcharge(): void
    {
        $order = $this->order('1000.00');

        $this->pay($order, [$this->card('1000.00', false)])->assertSessionHasNoErrors();

        $payment = $order->fresh()->payments->sole();
        $this->assertFalse($payment->foreign_card);
        $this->assertSame('0.00', $payment->surcharge_amount);
    }

    public function test_the_surcharge_is_on_what_the_card_covers_after_a_discount(): void
    {
        $this->seed(DiscountRuleSeeder::class);
        $rule = \App\Models\DiscountRule::where('code', 'custom_percent')->firstOrFail();
        $order = $this->order('10000.00');

        // 10% off → ₱9,000 due → +12% = ₱1,080 surcharge (₱10,080 on the terminal) —
        // the same as surcharging ₱10,000 then taking 10% off: (10,000 × 1.12) × 0.9.
        $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", [
            'discounts' => [['rule_id' => $rule->id, 'entered_value' => '10', 'reason' => 'Promo']],
            'payments' => [$this->card('9000.00', true)],
        ])->assertSessionHasNoErrors();

        $payment = $order->fresh()->payments->sole();
        $this->assertSame('9000.00', $payment->amount);
        $this->assertSame('1080.00', $payment->surcharge_amount);
        $this->assertSame(bcmul(bcmul('10000', '1.12', 4), '0.9', 2), bcadd($payment->amount, $payment->surcharge_amount, 2));
    }

    public function test_the_checkout_form_offers_the_foreign_card_toggle_and_its_math_matches_the_server(): void
    {
        $order = $this->order('85950.00');
        $html = $this->actingAs($this->admin)->get(route('orders.show', $order))->assertOk()->getContent();
        $this->assertStringContainsString('Foreign card', $html);
        $this->assertStringContainsString('Charge on terminal', $html);

        // The form's own JS: same surcharge and terminal amount as the server.
        $script = "import { orderPayment } from './resources/js/lib/order-payment.js';"
            ."const f = orderPayment({ orderTotal: 85950, rules: [], orderItems: [], methods: [], foreignCardSurchargePercent: 12 });"
            ."const row = f.payments[0]; row.method = 'card'; row.amount = '85950.00'; row.foreignCard = true;"
            ."process.stdout.write(JSON.stringify([f.surchargeFor(row), f.terminalAmount(row)]));";
        $process = new Process(['node', '--input-type=module', '-e', $script], base_path());
        $process->mustRun();
        $this->assertSame([10314, 96264], json_decode($process->getOutput(), true));
    }

    public function test_reports_count_the_surcharge_as_collected_but_not_as_sales(): void
    {
        $this->pay($this->order('85950.00'), [$this->card('85950.00', true)])->assertSessionHasNoErrors();
        $this->pay($this->order('500.00'), [['method' => 'cash', 'amount' => '500.00']])->assertSessionHasNoErrors();

        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $response = $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))->assertOk();

        $rows = $response->viewData('paymentMethods')->keyBy('payment_method');
        $this->assertSame(85950.0, $rows['card']->total_amount);
        $this->assertSame(10314.0, $rows['card_surcharge']->total_amount);
        $this->assertSame(96764.0, $response->viewData('paymentMethodsTotal'), 'Cash 500 + card 85,950 + surcharge 10,314 — what the drawer and the terminal took.');
        $this->assertSame(2, $response->viewData('paymentMethodsCount'), 'Two payments; the surcharge line is not a third.');

        // Sales are unchanged.
        $this->assertSame(86450.0, (float) $response->viewData('taxSummary')['netAmountCollected']);
        $this->assertSame(86450.0, (float) $response->viewData('areaSales')->sum('total_revenue'));

        // Where it comes from: surcharge collected, Total sales still the area's sales.
        $kr = $response->viewData('mainAreaBreakdown')['rows']->firstWhere('area_name', 'KR');
        $this->assertSame([96764.0, 86450.0], [$kr->collected, $kr->total]);

        $response->assertSee('Foreign card surcharge');
        $this->get(route('superadmin.reports.pdf', ['range' => 'today']))->assertOk();
    }

    private function card(string $amount, bool $foreign): array
    {
        return ['method' => 'card', 'amount' => $amount, 'card_brand' => 'Visa', 'reference' => 'REF'.random_int(100, 999), 'approval_code' => 'AP1', 'foreign_card' => $foreign ? '1' : '0'];
    }

    private function pay(Order $order, array $payments)
    {
        return $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", ['payments' => $payments]);
    }

    private function order(string $total): Order
    {
        static $n = 0;
        $n++;
        $order = Order::create([
            'order_number' => sprintf('88-FC-%03d', $n), 'order_type' => 'dine_in', 'area_id' => $this->space->area_id,
            'space_category_id' => $this->space->category_id, 'space_id' => $this->space->id,
            'status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => $total,
        ]);
        OrderItem::create(['order_id' => $order->id, 'item_name' => 'Set', 'unit_price' => $total, 'quantity' => 1, 'subtotal' => $total]);

        return $order;
    }
}
