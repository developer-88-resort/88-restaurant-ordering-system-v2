<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A breakfast order is complimentary as a whole — regular menu added to it
 * included: Others is its only payment method, and Others is for nothing else.
 */
class BreakfastComplimentaryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Space $space;

    private MenuItem $egg;

    private MenuItem $bibimbab;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(\Carbon\Carbon::parse('2026-10-12 08:00:00'));
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $area = Area::create(['name' => 'Korean-OLDTB', 'slug' => 'koldtb', 'sort_order' => 1, 'is_active' => true]);
        $category = SpaceCategory::create(['area_id' => $area->id, 'name' => 'Korean-OLDTB', 'slug' => 'koldtb', 'is_active' => true]);
        $this->space = Space::create(['area_id' => $area->id, 'category_id' => $category->id, 'name' => 'KOLD-R 7', 'status' => 'available', 'sort_order' => 1]);
        Setting::current()->update(['tax_registration_type' => 'non_vat', 'service_charge_enabled' => false]);

        $this->egg = MenuItem::create(['menu_category_id' => MenuCategory::create(['name' => 'BREAKFAST', 'sort_order' => 1, 'is_active' => true])->id, 'name' => 'ADD FRIED EGG', 'price' => '40.00']);
        $this->bibimbab = MenuItem::create(['menu_category_id' => MenuCategory::create(['name' => 'KOREAN SINGLE MEAL SET', 'sort_order' => 2, 'is_active' => true])->id, 'name' => 'DOLSOT BIBIMBAB', 'price' => '650.00']);
    }

    public function test_a_breakfast_order_offers_only_others_marked_complimentary(): void
    {
        $order = $this->order([[$this->egg, 2], [$this->bibimbab, 1]]);

        $html = $this->actingAs($this->admin)->get(route('orders.show', $order))->assertOk()->getContent();

        $this->assertStringContainsString('Complimentary', $html);
        $this->assertStringContainsString('Infos to input (optional)', $html);
        $config = $this->checkoutConfig($html);
        $this->assertTrue($config['complimentary']);
        $this->assertSame(['other'], array_column($config['methods'], 'value'));
    }

    public function test_an_ordinary_order_does_not_offer_others(): void
    {
        $order = $this->order([[$this->bibimbab, 1]]);

        $config = $this->checkoutConfig($this->actingAs($this->admin)->get(route('orders.show', $order))->getContent());

        $this->assertFalse($config['complimentary']);
        $this->assertNotContains('other', array_column($config['methods'], 'value'));
    }

    public function test_the_whole_breakfast_order_is_settled_with_others_and_an_optional_note(): void
    {
        $order = $this->order([[$this->egg, 2], [$this->bibimbab, 1]]);

        $this->pay($order, [['method' => 'other', 'amount' => '730.00', 'notes' => 'Room 511 — 2 pax breakfast']])->assertSessionHasNoErrors();

        $payment = $order->fresh()->payments->sole();
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(PaymentMethod::Other, $payment->payment_method);
        $this->assertSame('730.00', $payment->amount);
        $this->assertSame('Room 511 — 2 pax breakfast', $payment->notes);
        $this->assertSame('Others — Complimentary', $payment->displayLabel());

        $this->get(route('orders.receipt', $order))->assertOk()->assertSee('Others — Complimentary')->assertSee('Room 511 — 2 pax breakfast');
    }

    public function test_a_breakfast_order_refuses_any_other_method(): void
    {
        foreach (['cash', 'gcash'] as $method) {
            $order = $this->order([[$this->egg, 1], [$this->bibimbab, 1]]);
            $this->pay($order, [['method' => $method, 'amount' => '690.00', 'reference' => 'X1']])->assertSessionHasErrors('payments');
            $this->assertSame(PaymentStatus::Unpaid, $order->fresh()->payment_status, $method);
        }
    }

    public function test_others_is_refused_for_an_ordinary_order(): void
    {
        $order = $this->order([[$this->bibimbab, 1]]);

        $this->pay($order, [['method' => 'other', 'amount' => '650.00']])->assertSessionHasErrors('payments');
        $this->assertSame(PaymentStatus::Unpaid, $order->fresh()->payment_status);
    }

    private function checkoutConfig(string $html): array
    {
        preg_match("/orderPayment\(JSON\.parse\('(.+?)'\)\)/s", $html, $m);

        return json_decode(json_decode('"'.html_entity_decode($m[1], ENT_QUOTES).'"'), true);
    }

    private function pay(Order $order, array $payments)
    {
        return $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", ['payments' => $payments]);
    }

    /**
     * @param  list<array{0: MenuItem, 1: int}>  $lines
     */
    private function order(array $lines): Order
    {
        static $n = 0;
        $n++;
        $total = array_sum(array_map(fn ($line) => (float) $line[0]->price * $line[1], $lines));
        $order = Order::create([
            'order_number' => sprintf('88-BFC-%03d', $n), 'order_type' => 'dine_in', 'area_id' => $this->space->area_id,
            'space_category_id' => $this->space->category_id, 'space_id' => $this->space->id,
            'status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => number_format($total, 2, '.', ''),
        ]);
        foreach ($lines as [$item, $qty]) {
            OrderItem::create(['order_id' => $order->id, 'menu_item_id' => $item->id, 'item_name' => $item->name, 'unit_price' => $item->price, 'quantity' => $qty, 'subtotal' => number_format((float) $item->price * $qty, 2, '.', '')]);
        }

        return $order->fresh(['items']);
    }
}
