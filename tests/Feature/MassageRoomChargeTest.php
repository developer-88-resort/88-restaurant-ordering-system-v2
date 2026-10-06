<?php

namespace Tests\Feature;

use App\Enums\Department;
use App\Enums\MassageOrderStatus;
use App\Enums\UserRole;
use App\Models\MassageOrder;
use App\Models\MassageService;
use App\Models\Room;
use App\Models\User;
use App\Support\RoomChargePicker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Massage takes payment through the restaurant's payment rows and
 * PaymentFinalizer::validatePayments(), so its Room Charge picks a room from
 * `rooms` the same way and keeps the same snapshots on massage_payments.
 */
class MassageRoomChargeTest extends TestCase
{
    use RefreshDatabase;

    private User $therapist;

    private MassageService $swedish;

    protected function setUp(): void
    {
        parent::setUp();

        $this->therapist = User::factory()->create(['role' => UserRole::Staff, 'department' => Department::Services, 'is_active' => true]);
        $this->swedish = MassageService::create(['name' => 'M-SWEDDISH', 'price' => '800.00', 'duration_minutes' => 60]);
    }

    public function test_a_massage_room_charge_records_the_picked_room(): void
    {
        $order = $this->newOrder();

        $this->pay($order, [
            ['method' => 'cash', 'amount' => '600.00'],
            ['method' => 'room_charge', 'amount' => '1000.00', 'room_id' => $this->room('204')->id, 'guest_name' => 'Santos', 'guest_ref' => 'REG 7'],
        ])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(MassageOrderStatus::Paid, $order->status);
        $charge = $order->payments->firstWhere('room_no', '204');
        $this->assertSame(['204', 'BD', 'Santos', 'REG 7', 'RM 204 BD — Santos'],
            [$charge->room_no, $charge->room_type_code, $charge->guest_name, $charge->guest_ref, $charge->charged_to]);
        $this->assertSame($this->room('204')->id, $charge->room_id);
        $this->assertNull($charge->settled_via);
        $this->assertSame('Room Charge — Room 204 BD', $charge->displayLabel());
    }

    public function test_a_massage_room_charge_needs_a_listed_room(): void
    {
        $order = $this->newOrder();

        $this->pay($order, [['method' => 'room_charge', 'amount' => '1600.00', 'charged_to' => 'Room 204', 'settled_via' => 'cash']])
            ->assertSessionHasErrors('payments');

        $this->assertSame(MassageOrderStatus::Pending, $order->fresh()->status);
    }

    public function test_the_massage_payment_form_offers_the_room_picker(): void
    {
        $order = $this->newOrder();

        $this->actingAs($this->therapist)->get(route('massage.orders.show', $order))
            ->assertOk()
            ->assertSee('Charge to room')
            ->assertDontSee('Room No. / Guest name');
    }

    public function test_massage_room_charges_count_in_the_picker_and_report_per_room(): void
    {
        $order = $this->newOrder();
        $this->pay($order, [['method' => 'room_charge', 'amount' => '1600.00', 'room_id' => $this->room('511')->id, 'guest_name' => 'Kim']]);

        $picker = RoomChargePicker::config();
        $this->assertSame(1, $picker['chargedToday']->{$this->room('511')->id});
        $this->assertSame('Kim', $picker['lastGuest']->{$this->room('511')->id});

        $boss = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
        $response = $this->actingAs($boss)->get(route('superadmin.reports.index', ['range' => 'today']))->assertOk();
        $response->assertViewHas('separateSections', function ($sections) {
            $massage = collect($sections)->firstWhere('key', 'massage');

            return $massage['roomChargesByRoom']->pluck('label')->all() === ['511 PH']
                && $massage['roomChargesByRoom']->first()->total === 1600.0;
        });
        $response->assertSee('Room 511 PH subtotal');
    }

    private function newOrder(): MassageOrder
    {
        $this->actingAs($this->therapist)->post(route('massage.orders.store'), [
            'room_number' => '204',
            'items' => [['service_id' => $this->swedish->id, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();

        return MassageOrder::latest('id')->firstOrFail();
    }

    private function pay(MassageOrder $order, array $payments)
    {
        return $this->actingAs($this->therapist)->post(route('massage.orders.pay', $order), ['payments' => $payments]);
    }

    private function room(string $roomNo): Room
    {
        return Room::with('roomType')->where('room_no', $roomNo)->firstOrFail();
    }
}
