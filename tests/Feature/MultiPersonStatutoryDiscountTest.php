<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Area;
use App\Models\DiscountRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\User;
use Database\Seeders\DiscountRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Several Senior Citizens / PWDs on one bill: each is their own discounts[]
 * row — own name, own ID, own food — and their own line on the invoice.
 */
class MultiPersonStatutoryDiscountTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private Order $order;

    /** @var array<string, OrderItem> */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();

        $area = Area::create(['name' => 'Resto', 'slug' => 'resto', 'sort_order' => 1, 'is_active' => true]);
        $category = SpaceCategory::create(['area_id' => $area->id, 'name' => 'KR', 'slug' => 'kr', 'is_active' => true]);
        $space = Space::create(['area_id' => $area->id, 'category_id' => $category->id, 'name' => 'KR 1', 'status' => 'available', 'sort_order' => 1]);
        $this->staff = User::factory()->create(['role' => UserRole::Staff, 'is_active' => true]);

        Setting::current()->update(['tax_registration_type' => 'vat', 'tax_rate' => 12, 'prices_include_vat' => true, 'service_charge_enabled' => false]);
        $this->seed(DiscountRuleSeeder::class);

        $this->order = Order::create([
            'order_number' => '88-MULTI-001', 'order_type' => 'dine_in', 'area_id' => $area->id,
            'space_category_id' => $category->id, 'space_id' => $space->id,
            'status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => '1000.00',
        ]);
        foreach (['Sinigang' => '500.00', 'Inihaw' => '300.00', 'Rice' => '200.00'] as $name => $price) {
            $this->items[$name] = OrderItem::create(['order_id' => $this->order->id, 'item_name' => $name, 'unit_price' => $price, 'quantity' => 1, 'subtotal' => $price]);
        }
    }

    public function test_two_seniors_each_get_their_own_food_and_their_own_line(): void
    {
        // Sinigang ₱500 → ₱446.43 net − 20% = ₱357.14; Inihaw ₱300 → ₱267.86
        // net − 20% = ₱214.29; Rice ₱200 as is. Total ₱771.43.
        $this->pay([
            $this->senior('Lola Nena', 'SC-1', ['Sinigang']),
            $this->senior('Lolo Ben', 'SC-2', ['Inihaw']),
        ], '771.43')->assertSessionHasNoErrors();

        $snapshot = $this->order->fresh()->currentInvoiceSnapshot;
        $this->assertSame('771.43', $snapshot->total_amount_due);

        $lines = $snapshot->discounts->sortBy('id_number')->values();
        $this->assertCount(2, $lines);
        $this->assertSame(['Lola Nena', 'Lolo Ben'], $lines->pluck('qualified_name')->all());
        $this->assertSame(['SC-1', 'SC-2'], $lines->pluck('id_number')->all());
        $this->assertSame(['500.00', '300.00'], $lines->pluck('eligible_amount')->all());

        $eligible = OrderItem::where('order_id', $this->order->id)->where('is_discount_eligible', true)->pluck('item_name')->sort()->values()->all();
        $this->assertSame(['Inihaw', 'Sinigang'], $eligible);
    }

    public function test_a_senior_and_a_pwd_together(): void
    {
        $this->pay([
            $this->senior('Lola Nena', 'SC-1', ['Sinigang']),
            $this->person('pwd', 'Tito Ben', 'PWD-9', ['Inihaw']),
        ], '771.43')->assertSessionHasNoErrors();

        $this->assertCount(2, $this->order->fresh()->currentInvoiceSnapshot->discounts);
    }

    public function test_one_food_line_cannot_be_claimed_by_two_persons(): void
    {
        $this->pay([
            $this->senior('Lola Nena', 'SC-1', ['Sinigang']),
            $this->senior('Lolo Ben', 'SC-2', ['Sinigang']),
        ], '1000.00')->assertSessionHasErrors('discounts');

        $this->assertSame(PaymentStatus::Unpaid, $this->order->fresh()->payment_status);
    }

    public function test_the_same_senior_id_cannot_be_used_twice(): void
    {
        $this->pay([
            $this->senior('Lola Nena', 'SC-1', ['Sinigang']),
            $this->senior('Lola Nena', 'sc-1 ', ['Inihaw']),
        ], '1000.00')->assertSessionHasErrors('discounts');
    }

    public function test_a_discount_without_a_person_still_comes_once(): void
    {
        $rule = DiscountRule::where('code', 'custom_amount')->firstOrFail();
        $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);

        $this->actingAs($admin)->patch("/orders/{$this->order->id}/mark-as-paid", [
            'discounts' => [
                ['rule_id' => $rule->id, 'entered_value' => '50'],
                ['rule_id' => $rule->id, 'entered_value' => '50'],
            ],
            'payments' => [['method' => 'cash', 'amount' => '900.00']],
        ])->assertSessionHasErrors('discounts');
    }

    public function test_the_checkout_form_offers_adding_another_person(): void
    {
        $this->actingAs($this->staff)->get(route('orders.show', $this->order))
            ->assertOk()
            ->assertSee('addPerson(rule)', false)
            ->assertSee('Add another senior citizen')
            ->assertDontSee('Qualified persons');
    }

    private function senior(string $name, string $id, array $items): array
    {
        return $this->person('senior_citizen', $name, $id, $items);
    }

    private function person(string $code, string $name, string $id, array $items): array
    {
        return [
            'rule_id' => DiscountRule::where('code', $code)->value('id'),
            'qualified_name' => $name,
            'id_number' => $id,
            'item_ids' => array_map(fn ($item) => $this->items[$item]->id, $items),
        ];
    }

    private function pay(array $discounts, string $due)
    {
        return $this->actingAs($this->staff)->patch("/orders/{$this->order->id}/mark-as-paid", [
            'discounts' => $discounts,
            'payments' => [['method' => 'cash', 'amount' => $due]],
        ]);
    }
}
