<?php

namespace Tests\Feature;

use App\Enums\Department;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\DiscountRule;
use App\Models\MassageOrder;
use App\Models\MassagePayment;
use App\Models\MassageService;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Setting;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\User;
use App\Support\RoomChargePicker;
use Database\Seeders\DiscountRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Locker Charge (lockers 1–50) and Kubo Charge (kubos 1–20) work like a Room
 * Charge: one numbered locker or kubo per row, an optional guest name and OS
 * no., nothing collected at the outlet, a signed authorization on the
 * receipt, and their own place in the reports.
 */
class LockerKuboChargeTest extends TestCase
{
    use RefreshDatabase;

    private Area $area;

    private Space $space;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->area = Area::create(['name' => 'Resto', 'slug' => 'resto', 'sort_order' => 1, 'is_active' => true]);
        $this->space = $this->space('KR', 'KR 1');
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);

        Setting::current()->update(['tax_registration_type' => 'non_vat', 'service_charge_enabled' => false]);
    }

    public function test_a_locker_charge_records_the_locker_guest_and_os(): void
    {
        $order = $this->makeOrder('450.00');

        $this->pay($order, [['method' => 'locker_charge', 'amount' => '450.00', 'spot_no' => 12, 'guest_name' => 'Juan', 'guest_ref' => 'OS 5521']])
            ->assertSessionHasNoErrors();

        $payment = $order->fresh()->payments->sole();
        $this->assertSame(PaymentMethod::LockerCharge, $payment->payment_method);
        $this->assertSame(12, $payment->spot_no);
        $this->assertSame('Locker 12', $payment->spotLabel());
        $this->assertSame('Juan', $payment->guest_name);
        $this->assertSame('OS 5521', $payment->guest_ref);
        $this->assertSame('LOCKER 12 — Juan', $payment->charged_to);
        $this->assertNull($payment->room_id);
        $this->assertSame('Locker Charge — Locker 12', $payment->displayLabel());
    }

    public function test_a_kubo_charge_needs_no_guest_and_no_reference(): void
    {
        $order = $this->makeOrder('300.00');

        $this->pay($order, [['method' => 'kubo_charge', 'amount' => '300.00', 'spot_no' => 20]])->assertSessionHasNoErrors();

        $payment = $order->fresh()->payments->sole();
        $this->assertSame('KUBO 20', $payment->charged_to);
        $this->assertSame('Kubo 20', $payment->spotLabel());
    }

    public function test_the_number_must_be_one_of_the_lockers_or_kubos(): void
    {
        foreach ([['locker_charge', null], ['locker_charge', 51], ['kubo_charge', 21], ['kubo_charge', 0]] as [$method, $no]) {
            $order = $this->makeOrder('100.00');
            $this->pay($order, [['method' => $method, 'amount' => '100.00', 'spot_no' => $no]])->assertSessionHasErrors();
            $this->assertSame(PaymentStatus::Unpaid, $order->fresh()->payment_status, "{$method} #{$no}");
        }

        $this->assertSame(0, OrderPayment::count());
    }

    public function test_a_charge_can_be_split_with_cash(): void
    {
        $order = $this->makeOrder('1000.00');

        $this->pay($order, [
            ['method' => 'locker_charge', 'amount' => '400.00', 'spot_no' => 3],
            ['method' => 'kubo_charge', 'amount' => '350.00', 'spot_no' => 7],
            ['method' => 'cash', 'amount' => '250.00'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame([3, 7, null], $order->fresh()->payments->sortBy('id')->pluck('spot_no')->all());
    }

    public function test_the_checkout_form_offers_locker_and_kubo_with_an_os_field(): void
    {
        $order = $this->makeOrder('500.00');

        $this->actingAs($this->admin)->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Locker Charge')
            ->assertSee('Kubo Charge')
            ->assertSee('OS (optional)')
            ->assertDontSee('Guest ID / Reg No');
    }

    public function test_the_picker_lists_lockers_1_to_50_and_kubos_1_to_20_in_tens(): void
    {
        $this->pay($this->makeOrder('200.00'), [['method' => 'locker_charge', 'amount' => '200.00', 'spot_no' => 8, 'guest_name' => 'Maria']]);

        $spots = RoomChargePicker::config()['spots'];

        $this->assertSame(['1–10', '11–20', '21–30', '31–40', '41–50'], array_column($spots['locker_charge']['groups'], 'label'));
        $this->assertSame(range(1, 50), array_merge(...array_column($spots['locker_charge']['groups'], 'nos')));
        $this->assertSame(['1–10', '11–20'], array_column($spots['kubo_charge']['groups'], 'label'));
        $this->assertSame(1, $spots['locker_charge']['chargedToday']->{8});
        $this->assertSame('Maria', $spots['locker_charge']['lastGuest']->{8});
        $this->assertEquals((object) [], $spots['kubo_charge']['chargedToday'], 'Locker 8 is not Kubo 8.');
    }

    public function test_the_receipt_prints_a_signed_authorization_for_the_locker(): void
    {
        $order = $this->makeOrder('450.00');
        $this->pay($order, [['method' => 'locker_charge', 'amount' => '450.00', 'spot_no' => 12, 'guest_ref' => 'OS 77']])->assertSessionHasNoErrors();
        $order->refresh();

        $html = $this->actingAs($this->admin)->get(route('orders.receipt', $order))->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'LOCKER CHARGE AUTHORIZATION'));
        $this->assertStringContainsString('LOCKER 12', $html);
        $this->assertStringContainsString('OS: OS 77', $html);
        $this->assertStringContainsString($order->orderNumber(), $html);
        $this->assertStringNotContainsString('ROOM CHARGE AUTHORIZATION', $html);
    }

    public function test_a_late_discount_keeps_the_kubo(): void
    {
        $this->seed(DiscountRuleSeeder::class);
        $order = $this->makeOrder('1000.00');
        $this->pay($order, [['method' => 'kubo_charge', 'amount' => '1000.00', 'spot_no' => 5, 'guest_name' => 'Ana', 'guest_ref' => 'OS 1']])->assertSessionHasNoErrors();

        $rule = DiscountRule::where('code', 'custom_percent')->firstOrFail();
        $this->actingAs($this->admin)->post(route('orders.late-discount', $order), [
            'discounts' => [['rule_id' => $rule->id, 'entered_value' => '10', 'reason' => 'Late promo']],
        ])->assertSessionHasNoErrors();

        $new = $order->fresh()->payments->firstWhere('status', OrderPaymentStatus::Recorded);
        $this->assertSame([PaymentMethod::KuboCharge, 5, 'Ana', 'OS 1', 'KUBO 5 — Ana', '900.00'],
            [$new->payment_method, $new->spot_no, $new->guest_name, $new->guest_ref, $new->charged_to, $new->amount]);
    }

    public function test_massage_takes_a_locker_charge_too(): void
    {
        $this->massageSpotCharge('locker_charge', 44, '800.00');

        $payment = MassagePayment::sole();
        $this->assertSame(44, $payment->spot_no);
        $this->assertSame('LOCKER 44', $payment->charged_to);
    }

    public function test_reports_keep_them_out_of_collected_and_list_them_per_locker_and_kubo(): void
    {
        $minibar = $this->space('MINIBAR-MN', 'MINIBAR-MN 1');

        $this->pay($this->makeOrder('400.00'), [['method' => 'locker_charge', 'amount' => '400.00', 'spot_no' => 12]]);
        $this->pay($this->makeOrder('100.00', $minibar), [['method' => 'locker_charge', 'amount' => '100.00', 'spot_no' => 12]]);
        $this->pay($this->makeOrder('300.00'), [['method' => 'kubo_charge', 'amount' => '300.00', 'spot_no' => 2]]);
        $this->pay($this->makeOrder('50.00'), [['method' => 'cash', 'amount' => '50.00']]);
        $this->massageSpotCharge('kubo_charge', 2, '200.00');

        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $response = $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))->assertOk();

        // Not money in the drawer: only the ₱50 cash is collected.
        $response->assertViewHas('paymentMethodsTotal', 50.0);
        $response->assertViewHas('paymentMethods', fn ($rows) => ! $rows->contains(fn ($row) => in_array($row->payment_method, ['locker_charge', 'kubo_charge'], true)));

        // Laid out like All Room Charges: one block per method, per outlet,
        // then one subtotal per number across outlets.
        $response->assertViewHas('allSpotCharges', function (array $all) {
            $lockers = $all['locker_charge'];
            $kubos = $all['kubo_charge'];

            return $lockers['total'] === 500.0 && $lockers['count'] === 2
                && $lockers['byOutlet']->pluck('total', 'label')->all() === ['Main tables (IHAWAN)' => 400.0, 'MINIBAR-MN' => 100.0, 'Breakfast' => 0.0, 'Massage' => 0.0]
                && $lockers['bySpot']->pluck('label')->all() === ['Locker 12']
                && $kubos['total'] === 500.0 && $kubos['count'] === 2
                && $kubos['byOutlet']->pluck('total', 'label')->all() === ['Main tables (IHAWAN)' => 300.0, 'MINIBAR-MN' => 0.0, 'Breakfast' => 0.0, 'Massage' => 200.0]
                && $kubos['bySpot']->pluck('total', 'label')->all() === ['Kubo 2' => 500.0];
        });

        // The main tables' own, like "Room Charges — Main tables (IHAWAN)".
        $response->assertViewHas('mainSpotCharges', fn (array $main) => $main['locker_charge']['total'] === 400.0 && $main['kubo_charge']['total'] === 300.0);

        // A separately tallied outlet counts its own in its Grand Total.
        $response->assertViewHas('separateSections', function ($sections) {
            $minibar = $sections->firstWhere('label', 'MINIBAR-MN');
            $massage = $sections->firstWhere('label', 'Massage');

            return $minibar['grandTotal'] === 100.0 && $massage['grandTotal'] === 200.0;
        });

        $response->assertSee('All Locker Charges')->assertSee('All Kubo Charges')
            ->assertSee('Locker Charges — Main tables (IHAWAN)')->assertSee('Locker 12 subtotal');

        $this->get(route('superadmin.reports.pdf', ['range' => 'today']))->assertOk();
    }

    private function massageSpotCharge(string $method, int $no, string $amount): void
    {
        $therapist = User::factory()->create(['role' => UserRole::Staff, 'department' => Department::Services, 'is_active' => true]);
        $service = MassageService::create(['name' => 'M-'.$method.$no, 'price' => $amount]);
        $this->actingAs($therapist)->post(route('massage.orders.store'), [
            'room_number' => '511', 'items' => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();

        $this->post(route('massage.orders.pay', MassageOrder::latest('id')->firstOrFail()), [
            'payments' => [['method' => $method, 'amount' => $amount, 'spot_no' => $no]],
        ])->assertSessionHasNoErrors();
    }

    private function space(string $category, string $name): Space
    {
        $cat = SpaceCategory::create(['area_id' => $this->area->id, 'name' => $category, 'slug' => strtolower($category), 'is_active' => true]);

        return Space::create(['area_id' => $this->area->id, 'category_id' => $cat->id, 'name' => $name, 'status' => 'available', 'sort_order' => 1]);
    }

    private function pay(Order $order, array $payments)
    {
        return $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", ['payments' => $payments]);
    }

    private function makeOrder(string $totalAmount, ?Space $space = null): Order
    {
        static $counter = 0;
        $counter++;
        $space ??= $this->space;

        $order = Order::create([
            'order_number' => sprintf('88-LK-%03d', $counter),
            'order_type' => 'dine_in',
            'area_id' => $this->area->id,
            'space_category_id' => $space->category_id,
            'space_id' => $space->id,
            'status' => OrderStatus::Served,
            'payment_status' => PaymentStatus::Unpaid,
            'total_amount' => $totalAmount,
        ]);

        OrderItem::create(['order_id' => $order->id, 'item_name' => 'Test Item', 'unit_price' => $totalAmount, 'quantity' => 1, 'subtotal' => $totalAmount]);

        return $order->fresh(['items']);
    }
}
