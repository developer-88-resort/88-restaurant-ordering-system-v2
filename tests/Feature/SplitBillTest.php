<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SpaceStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\DiscountRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemAdjustment;
use App\Models\Setting;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\SpaceSession;
use App\Models\User;
use Database\Seeders\DiscountRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Split bill: one slip paid as 2–5 bills, each with its own discounts,
 * payments and receipt; one order in Reports.
 */
class SplitBillTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Space $space;

    private Order $order;

    private OrderItem $beer;

    private OrderItem $bibimbab;

    private OrderItem $soup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DiscountRuleSeeder::class);
        Setting::current()->update(['tax_registration_type' => 'non_vat', 'service_charge_enabled' => false]);
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $area = Area::create(['name' => 'KR', 'slug' => 'kr', 'sort_order' => 1, 'is_active' => true]);
        $category = SpaceCategory::create(['area_id' => $area->id, 'name' => 'KR', 'slug' => 'kr', 'is_active' => true]);
        $this->space = Space::create(['area_id' => $area->id, 'category_id' => $category->id, 'name' => 'KR 3', 'status' => SpaceStatus::Occupied, 'sort_order' => 1]);
        $session = SpaceSession::create(['space_id' => $this->space->id, 'category_id' => $category->id, 'status' => 'active']);

        $this->order = Order::create([
            'order_number' => '88-1015-004', 'order_type' => 'dine_in', 'area_id' => $area->id,
            'space_category_id' => $category->id, 'space_id' => $this->space->id, 'space_session_id' => $session->id,
            'status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => '2100.00',
        ]);
        $this->beer = $this->line('San Mig Light', '100.00', 5);
        $this->bibimbab = $this->line('Dolsot Bibimbab', '650.00', 1);
        $this->soup = $this->line('Kimchi Jjigae', '450.00', 2);
        $this->order->recalculateTotal();
    }

    public function test_items_and_part_of_a_quantity_go_to_their_bills(): void
    {
        $this->split(2, [
            $this->beer->id => [1 => 3, 2 => 2],
            $this->bibimbab->id => [2 => 1],
            $this->soup->id => [1 => 2],
        ])->assertSessionHasNoErrors();

        $order = $this->order->fresh();
        $bill2 = $order->splitBills->sole();

        $this->assertSame(1, $order->bill_number);
        $this->assertSame([2, '88-1015-004-B2', $order->id], [$bill2->bill_number, $bill2->order_number, $bill2->split_parent_id]);
        $this->assertSame('1200.00', (string) $order->total_amount, '3 beers + 2 soups');
        $this->assertSame('850.00', (string) $bill2->total_amount, '2 beers + bibimbab');
        $this->assertSame('Bill 1 of 2', $order->billLabel());
        $this->assertSame('Bill 2 of 2', $bill2->billLabel());
        $this->assertSame('Slip #1 · Bill 2', $bill2->slipLabel());
        $this->assertSame(['San Mig Light' => 3, 'Kimchi Jjigae' => 2], $order->items->pluck('quantity', 'item_name')->all());
        $this->assertEqualsCanonicalizing(['San Mig Light' => 2, 'Dolsot Bibimbab' => 1], $bill2->items->pluck('quantity', 'item_name')->all());
    }

    public function test_each_bill_is_paid_on_its_own_with_its_own_discount_and_the_table_stays_open_until_all_are(): void
    {
        [$bill1, $bill2] = $this->splitInTwo();
        $senior = DiscountRule::where('code', 'senior_citizen')->firstOrFail();

        // Bill 2: a senior on the bibimbab.
        $this->actingAs($this->admin)->patch("/orders/{$bill2->id}/mark-as-paid", [
            'discounts' => [['rule_id' => $senior->id, 'qualified_name' => 'Lola Cruz', 'id_number' => 'SC-1', 'item_ids' => [$bill2->items->firstWhere('item_name', 'Dolsot Bibimbab')->id]]],
            'payments' => [['method' => 'cash', 'amount' => '720.00']],
        ])->assertSessionHasNoErrors();

        $bill2->refresh();
        $this->assertSame(PaymentStatus::Paid, $bill2->payment_status);
        $this->assertSame('720.00', (string) $bill2->currentInvoiceSnapshot->total_amount_due, '850 − 20% of 650');
        $this->assertNotSame(SpaceStatus::Available, $this->space->fresh()->status, 'Bill 1 is still open.');

        $this->actingAs($this->admin)->patch("/orders/{$bill1->id}/mark-as-paid", [
            'payments' => [['method' => 'gcash', 'amount' => '1200.00', 'reference' => 'G-77']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(PaymentStatus::Paid, $bill1->fresh()->payment_status);
        $this->assertNotSame($bill1->fresh()->receipt_number, $bill2->receipt_number, 'Each bill has its own receipt.');
        $this->assertSame(SpaceStatus::Available, $this->space->fresh()->status, 'Freed once every bill is paid.');

        // Reports: one order, both bills' money.
        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $response = $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))->assertOk();
        $response->assertViewHas('paidOrderCount', 1);
        $this->assertSame(1920.0, (float) $response->viewData('taxSummary')['netAmountCollected']);

        $this->get(route('orders.receipt', $bill2))->assertOk()->assertSee('88-1015-004-B2');
    }

    public function test_the_split_must_be_complete_and_sensible(): void
    {
        // A beer left unassigned.
        $this->split(2, [$this->beer->id => [1 => 3, 2 => 1], $this->bibimbab->id => [2 => 1], $this->soup->id => [1 => 2]])
            ->assertSessionHasErrors('split');
        // Bill 3 with nothing on it.
        $this->split(3, [$this->beer->id => [1 => 5], $this->bibimbab->id => [2 => 1], $this->soup->id => [1 => 2]])
            ->assertSessionHasErrors('split');
        // Six bills.
        $this->split(6, [$this->beer->id => [1 => 5]])->assertSessionHasErrors('bills');

        $this->assertFalse($this->order->fresh()->isSplit());
        $this->assertSame(1, Order::count());
    }

    public function test_a_line_with_cancelled_quantity_moves_whole(): void
    {
        OrderItemAdjustment::create(['order_item_id' => $this->beer->id, 'order_id' => $this->order->id, 'quantity' => 1, 'unit_price' => '100.00', 'reversed_amount' => '100.00', 'reason_code' => \App\Enums\OrderItemAdjustmentReason::CustomerRequest]);

        $this->split(2, [$this->beer->id => [1 => 2, 2 => 2], $this->bibimbab->id => [2 => 1], $this->soup->id => [1 => 2]])
            ->assertSessionHasErrors('split');

        $this->split(2, [$this->beer->id => [2 => 4], $this->bibimbab->id => [2 => 1], $this->soup->id => [1 => 2]])
            ->assertSessionHasNoErrors();
        $this->assertSame('1050.00', (string) $this->order->fresh()->splitBills->sole()->total_amount, '4 beers (5 − 1 cancelled) + bibimbab');
    }

    public function test_a_paid_slip_cannot_be_split(): void
    {
        $this->actingAs($this->admin)->patch("/orders/{$this->order->id}/mark-as-paid", ['payments' => [['method' => 'cash', 'amount' => '2050.00']]])->assertSessionHasNoErrors();

        $this->split(2, [$this->beer->id => [1 => 5], $this->bibimbab->id => [2 => 1], $this->soup->id => [1 => 2]])
            ->assertSessionHasErrors('split');
    }

    public function test_undo_puts_everything_back_until_a_bill_is_paid(): void
    {
        [$bill1, $bill2] = $this->splitInTwo();

        $this->actingAs($this->admin)->delete(route('orders.split-bill.undo', $bill2))->assertSessionHasNoErrors();

        $order = $this->order->fresh();
        $this->assertFalse($order->isSplit());
        $this->assertSame('2050.00', (string) $order->total_amount);
        $this->assertSame($order->id, $bill2->fresh()->merged_into_order_id, 'Bill 2 is retired like a merged slip.');
        $this->assertSame(OrderStatus::Completed, $bill2->fresh()->status);
        $this->assertSame(['San Mig Light' => 5, 'Dolsot Bibimbab' => 1, 'Kimchi Jjigae' => 2], $order->items()->orderBy('id')->pluck('quantity', 'item_name')->all(), 'Back exactly as it was.');

        // Split again: a new, unique number.
        $this->splitInTwo();
        $this->assertSame('88-1015-004-B2-2', $this->order->fresh()->splitBills->sole()->order_number);

        // Once a bill is paid there's no undo.
        $bill = $this->order->fresh()->splitBills->sole();
        $this->actingAs($this->admin)->patch("/orders/{$bill->id}/mark-as-paid", ['payments' => [['method' => 'cash', 'amount' => '850.00']]])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->delete(route('orders.split-bill.undo', $this->order))->assertSessionHasErrors('split');
    }

    public function test_the_order_page_offers_split_bill_then_lists_the_bills(): void
    {
        $this->actingAs($this->admin)->get(route('orders.show', $this->order))->assertOk()->assertSee('Split bill')->assertSee('Number of bills');

        $this->splitInTwo();

        $this->get(route('orders.show', $this->order))->assertOk()
            ->assertSee('Bill 1 of 2')->assertSee('88-1015-004-B2')->assertSee('Undo split')->assertSee('Slip #1 · Bill 1', false);
    }

    public function test_a_split_slip_cannot_be_moved_to_another_table(): void
    {
        [$bill1] = $this->splitInTwo();
        $other = Space::create(['area_id' => $this->space->area_id, 'category_id' => $this->space->category_id, 'name' => 'KR 4', 'status' => SpaceStatus::Available, 'sort_order' => 2]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \App\Services\OrderSlipTransferrer::transfer($bill1, $other, null, $this->admin);
    }

    /** @return array{0: Order, 1: Order} */
    private function splitInTwo(): array
    {
        $this->split(2, [
            $this->beer->id => [1 => 3, 2 => 2],
            $this->bibimbab->id => [2 => 1],
            $this->soup->id => [1 => 2],
        ])->assertSessionHasNoErrors();
        $order = $this->order->fresh();

        return [$order, $order->splitBills()->with('items')->sole()];
    }

    private function split(int $bills, array $assign)
    {
        return $this->actingAs($this->admin)->post(route('orders.split-bill', $this->order), ['bills' => $bills, 'assign' => $assign]);
    }

    private function line(string $name, string $price, int $qty): OrderItem
    {
        return OrderItem::create(['order_id' => $this->order->id, 'item_name' => $name, 'unit_price' => $price, 'quantity' => $qty, 'subtotal' => bcmul($price, (string) $qty, 2)]);
    }
}
