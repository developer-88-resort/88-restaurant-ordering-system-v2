<?php

namespace Tests\Feature;

use App\Enums\OrderItemAdjustmentReason;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemAdjustment;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\User;
use App\Services\Printing\KitchenSlipPayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The printed order slip says why a line was cancelled, the way the kitchen
 * card does — on the browser Print and on Direct Print (which renders the
 * same slip page, with a plain-text layout as its fallback).
 */
class KitchenSlipCancelReasonTest extends TestCase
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

        $this->order = Order::create([
            'order_number' => '88-SLIP-001', 'order_type' => 'dine_in', 'area_id' => $area->id,
            'space_category_id' => $category->id, 'space_id' => $space->id,
            'status' => OrderStatus::Preparing, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => '300.00',
        ]);
        $item = OrderItem::create(['order_id' => $this->order->id, 'item_name' => 'Halo-halo', 'unit_price' => '150.00', 'quantity' => 2, 'subtotal' => '300.00']);
        OrderItemAdjustment::create([
            'order_item_id' => $item->id, 'order_id' => $this->order->id, 'quantity' => 1, 'unit_price' => '150.00',
            'reversed_amount' => '150.00', 'reason_code' => OrderItemAdjustmentReason::CustomerRequest, 'notes' => 'Changed mind',
        ]);
    }

    public function test_the_browser_print_shows_why_a_line_was_cancelled(): void
    {
        $reason = OrderItemAdjustmentReason::CustomerRequest->label();

        $this->actingAs($this->admin)->get(route('orders.kitchen-slip.print', $this->order))
            ->assertOk()
            ->assertSee('−1 · '.$reason.' — Changed mind');
    }

    public function test_direct_print_carries_the_reason_in_the_slip_and_its_text_fallback(): void
    {
        $reason = OrderItemAdjustmentReason::CustomerRequest->label();
        $payload = KitchenSlipPayloadBuilder::build($this->order->fresh());

        // The page the printer bridge screenshots.
        $this->assertStringContainsString('−1 · '.e($reason).' — Changed mind', $payload['html']);

        // The plain ESC/POS layout used if the screenshot fails: ASCII only.
        $subLines = collect($payload['batches'])->flatMap(fn ($batch) => $batch['items'])->flatMap(fn ($item) => $item['sub_lines'])->all();
        $this->assertContains('-1 | '.$reason.' - Changed mind', $subLines);
    }
}
