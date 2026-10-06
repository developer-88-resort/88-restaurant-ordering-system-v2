<?php

namespace Tests\Feature;

use App\Enums\Department;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\MassageOrder;
use App\Models\MassageService;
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
 * "All Room Charges" puts every room charge of the period in one place —
 * main tables, separately tallied outlets and Massage — since front desk
 * posts them all to the guests' folios and that one total is what tallies.
 */
class ReportAllRoomChargesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $this->area = Area::create(['name' => 'Resto', 'slug' => 'resto', 'sort_order' => 1, 'is_active' => true]);
        Setting::current()->update(['tax_registration_type' => 'non_vat', 'service_charge_enabled' => false]);
    }

    public function test_every_outlets_room_charges_add_up_in_one_place_per_room(): void
    {
        $kr = $this->space('KR', 'KR 1');
        $minibar = $this->space('MINIBAR-MN', 'MINIBAR-MN 1');

        $this->roomCharge($kr, '511', '700.00');
        $this->roomCharge($minibar, '511', '300.00');
        $this->roomCharge($minibar, '101', '150.00');
        $this->massageRoomCharge('511', '800.00');

        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $response = $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))->assertOk();

        $response->assertViewHas('allRoomCharges', function (array $all) {
            $byOutlet = $all['byOutlet']->pluck('total', 'label');

            return $all['total'] === 1950.0
                && $all['count'] === 4
                && $byOutlet['Main tables (IHAWAN)'] === 700.0
                && $byOutlet['MINIBAR-MN'] === 450.0
                && $byOutlet['Massage'] === 800.0
                // Room 511's charges from three outlets, one subtotal; VR before PH.
                && $all['byRoom']->pluck('label')->all() === ['101 VR', '511 PH']
                && $all['byRoom']->firstWhere('label', '511 PH')->total === 1800.0
                && $all['byRoom']->firstWhere('label', '511 PH')->count === 3;
        });

        // It only regroups: the main section keeps its own room charges.
        $response->assertViewHas('roomChargesTotal', 700.0);
        $response->assertSee('All Room Charges')->assertSee('Room 511 PH subtotal');

        $this->get(route('superadmin.reports.pdf', ['range' => 'today']))->assertOk();
    }

    private function space(string $category, string $name): Space
    {
        $cat = SpaceCategory::create(['area_id' => $this->area->id, 'name' => $category, 'slug' => strtolower($category), 'is_active' => true]);

        return Space::create(['area_id' => $this->area->id, 'category_id' => $cat->id, 'name' => $name, 'status' => 'available', 'sort_order' => 1]);
    }

    private function roomCharge(Space $space, string $roomNo, string $amount): void
    {
        static $n = 0;
        $n++;
        $order = Order::create([
            'order_number' => sprintf('88-ALL-%03d', $n), 'order_type' => 'dine_in', 'area_id' => $this->area->id,
            'space_category_id' => $space->category_id, 'space_id' => $space->id,
            'status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => $amount,
        ]);
        OrderItem::create(['order_id' => $order->id, 'item_name' => 'Item', 'unit_price' => $amount, 'quantity' => 1, 'subtotal' => $amount]);

        $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", [
            'payments' => [['method' => 'room_charge', 'amount' => $amount, 'room_id' => Room::where('room_no', $roomNo)->value('id')]],
        ])->assertSessionHasNoErrors();
    }

    private function massageRoomCharge(string $roomNo, string $amount): void
    {
        $therapist = User::factory()->create(['role' => UserRole::Staff, 'department' => Department::Services, 'is_active' => true]);
        $service = MassageService::create(['name' => 'M-SIGNATURE', 'price' => $amount]);
        $this->actingAs($therapist)->post(route('massage.orders.store'), [
            'room_number' => $roomNo, 'items' => [['service_id' => $service->id, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();

        $this->post(route('massage.orders.pay', MassageOrder::latest('id')->firstOrFail()), [
            'payments' => [['method' => 'room_charge', 'amount' => $amount, 'room_id' => Room::where('room_no', $roomNo)->value('id')]],
        ])->assertSessionHasNoErrors();
    }
}
