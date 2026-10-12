<?php

namespace Tests\Feature;

use App\Enums\Department;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\MassageOrder;
use App\Models\MassageService;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Other" is no longer a payment method a cashier can pick — every payment
 * names its real method. Payments already recorded as Other keep reading
 * and reporting as they were.
 */
class OtherPaymentMethodRetiredTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $area = Area::create(['name' => 'Resto', 'slug' => 'resto', 'sort_order' => 1, 'is_active' => true]);
        $category = SpaceCategory::create(['area_id' => $area->id, 'name' => 'KR', 'slug' => 'kr', 'is_active' => true]);
        $space = Space::create(['area_id' => $area->id, 'category_id' => $category->id, 'name' => 'KR 1', 'status' => 'available', 'sort_order' => 1]);
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        Setting::current()->update(['tax_registration_type' => 'non_vat', 'service_charge_enabled' => false]);

        $this->order = Order::create([
            'order_number' => '88-OTHER-001', 'order_type' => 'dine_in', 'area_id' => $area->id,
            'space_category_id' => $category->id, 'space_id' => $space->id,
            'status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => '500.00',
        ]);
        OrderItem::create(['order_id' => $this->order->id, 'item_name' => 'Item', 'unit_price' => '500.00', 'quantity' => 1, 'subtotal' => '500.00']);
    }

    public function test_other_is_not_offered_at_checkout(): void
    {
        $this->assertNotContains(PaymentMethod::Other, PaymentMethod::selectable());

        $html = $this->actingAs($this->admin)->get(route('orders.show', $this->order))->assertOk()->getContent();
        // The form config is @js()-encoded (quotes come out as \u0022); look
        // at its payment-method list alone — the legacy "paid through" list
        // beside it still names Other for older room charges.
        $start = strpos($html, 'u0022methods');
        $this->assertNotFalse($start);
        $methods = [1 => substr($html, $start, strpos($html, ']', $start) - $start)];
        $this->assertStringContainsString('\u0022value\u0022:\u0022cash\u0022', $methods[1]);
        $this->assertStringContainsString('\u0022value\u0022:\u0022room_charge\u0022', $methods[1]);
        $this->assertStringNotContainsString('\u0022value\u0022:\u0022other\u0022', $methods[1]);
    }

    public function test_a_new_payment_as_other_is_refused_on_an_ordinary_bill(): void
    {
        // Others came back only for breakfast (BreakfastComplimentaryTest).
        $this->actingAs($this->admin)->patch("/orders/{$this->order->id}/mark-as-paid", [
            'payments' => [['method' => 'other', 'amount' => '500.00', 'reference' => 'X-1']],
        ])->assertSessionHasErrors('payments');

        $this->assertSame(PaymentStatus::Unpaid, $this->order->fresh()->payment_status);
    }

    public function test_massage_refuses_other_too(): void
    {
        $therapist = User::factory()->create(['role' => UserRole::Staff, 'department' => Department::Services, 'is_active' => true]);
        $service = MassageService::create(['name' => 'M-SWEDDISH', 'price' => '800.00', 'duration_minutes' => 60]);
        $this->actingAs($therapist)->post(route('massage.orders.store'), [
            'room_number' => '204', 'items' => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $massage = MassageOrder::latest('id')->firstOrFail();

        $this->post(route('massage.orders.pay', $massage), ['payments' => [['method' => 'other', 'amount' => '800.00', 'reference' => 'X-1']]])
            ->assertSessionHasErrors('payments.0.method');
    }

    public function test_the_report_shows_other_only_for_older_payments_recorded_that_way(): void
    {
        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);

        $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))
            ->assertViewHas('paymentMethods', fn ($rows) => ! collect($rows)->contains('payment_method', 'other'));

        // An older payment recorded as Other still counts.
        $this->actingAs($this->admin)->patch("/orders/{$this->order->id}/mark-as-paid", [
            'payments' => [['method' => 'cash', 'amount' => '500.00']],
        ])->assertSessionHasNoErrors();
        $this->order->payments()->update(['payment_method' => PaymentMethod::Other->value]);

        $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))
            ->assertViewHas('paymentMethods', fn ($rows) => collect($rows)->firstWhere('payment_method', 'other')?->total_amount === 500.0);
    }
}
