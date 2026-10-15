<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Area;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Staff can order a large quantity of one menu item on one line — an event's
 * 200+ breakfasts — instead of hitting "Some order details need your
 * attention" with nothing saying why (the old limit was 99 per line).
 */
class LargeQuantityOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Space $space;

    private MenuItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $area = Area::create(['name' => 'Korean-OLDTB', 'slug' => 'koldtb', 'sort_order' => 1, 'is_active' => true]);
        $category = SpaceCategory::create(['area_id' => $area->id, 'name' => 'Korean-OLDTB', 'slug' => 'koldtb', 'is_active' => true]);
        $this->space = Space::create(['area_id' => $area->id, 'category_id' => $category->id, 'name' => 'KOLD-R 20', 'status' => 'available', 'sort_order' => 1]);
        $this->item = MenuItem::create(['menu_category_id' => MenuCategory::create(['name' => 'EVENT', 'sort_order' => 1, 'is_active' => true])->id, 'name' => 'EVENT SET', 'price' => '300.00']);
    }

    public function test_a_staff_order_of_250_of_one_item_is_placed(): void
    {
        $this->place(250)->assertSessionHasNoErrors();

        $order = Order::sole();
        $this->assertSame(250, $order->items->sole()->quantity);
        $this->assertSame('75000.00', (string) $order->fresh()->total_amount);
    }

    public function test_more_than_the_limit_says_exactly_what_is_wrong(): void
    {
        $response = $this->place(1000)->assertSessionHasErrors('items.0.quantity');

        $message = session('errors')->first('items.0.quantity');
        $this->assertStringContainsString('EVENT SET', $message);
        $this->assertStringContainsString('999', $message);

        // The banner on the order page lists it, not just "need your attention".
        $response->assertRedirect(route('orders.create'));
        $this->withSession(['errors' => session('errors')])->get(route('orders.create'))->assertOk()->assertSee('EVENT SET: up to 999 per line', false);
    }

    private function place(int $quantity)
    {
        return $this->actingAs($this->admin)->from(route('orders.create'))->post(route('orders.store'), [
            'order_type' => 'dine_in',
            'area_id' => $this->space->area_id,
            'space_category_id' => $this->space->category_id,
            'space_id' => $this->space->id,
            'cart_owner_id' => $this->admin->id,
            'items' => [['menu_item_id' => $this->item->id, 'quantity' => $quantity]],
        ]);
    }
}
