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
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The checkout form's estimate (resources/js/lib/order-payment.js, run as-is
 * in Node by tests/Support/checkout-harness.mjs) must agree with the server
 * to the centavo, for every kind of discount and mix of them: "Fill" puts in
 * exactly what the server charges, Confirm Payment is never blocked by a
 * fraction of a centavo, and paying that amount — or tendering more cash —
 * settles the bill.
 *
 * Seen at the resto on 2026-10-09: with a Senior discount the form showed
 * "Remaining Balance ₱0.00" yet "Insufficient payment — ₱0.00 still due" and
 * would not confirm.
 */
class CheckoutTotalsMatchServerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Space $space;

    /** @var array<string, DiscountRule> */
    private array $rules;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DiscountRuleSeeder::class);
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $area = Area::create(['name' => 'KR', 'slug' => 'kr', 'sort_order' => 1, 'is_active' => true]);
        $category = SpaceCategory::create(['area_id' => $area->id, 'name' => 'KR', 'slug' => 'kr', 'is_active' => true]);
        $this->space = Space::create(['area_id' => $area->id, 'category_id' => $category->id, 'name' => 'KR 1', 'status' => 'available', 'sort_order' => 1]);
        $this->rules = DiscountRule::all()->keyBy('code')->all();
    }

    public function test_the_form_and_the_server_agree_for_every_discount_mix(): void
    {
        $settings = [
            'VAT 12%' => ['tax_registration_type' => 'vat', 'tax_rate' => 12, 'service_charge_enabled' => false],
            'VAT 12% + 10% service' => ['tax_registration_type' => 'vat', 'tax_rate' => 12, 'service_charge_enabled' => true, 'service_charge_percent' => 10],
            'Non-VAT' => ['tax_registration_type' => 'non_vat', 'service_charge_enabled' => false],
        ];

        // Awkward prices on purpose: the bill from the resto was ₱2,710.
        $bills = [
            [2710], [1500, 1210], [1100], [875, 435, 1295], [333, 667, 149],
            [99, 199, 299, 399], [1935], [5000], [12345], [61, 7],
        ];

        $failures = [];
        $checked = 0;
        $warned = 0;

        foreach ($settings as $settingName => $setting) {
            Setting::current()->update($setting);

            foreach ($bills as $prices) {
                foreach ($this->discountMixes($prices) as $mixName => $build) {
                    $order = $this->order($prices);
                    $label = "{$settingName} | bill ".implode('+', $prices)." | {$mixName}";

                    $result = $this->runForm($order, $build($order->items->pluck('id')->all()));
                    if ($result['skipped'] !== []) {
                        continue; // a mix the form itself does not allow
                    }
                    $checked++;

                    // The form warns and won't submit — the server must refuse it too.
                    if ($result['statutoryProblem']) {
                        $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", [
                            'discounts' => $result['discounts'],
                            'payments' => [['method' => 'cash', 'amount' => $result['fill'], 'tendered_amount' => $result['fill']]],
                        ]);
                        if ($order->refresh()->payment_status === PaymentStatus::Paid) {
                            $failures[] = "{$label}: the form warned \"{$result['statutoryProblem']}\" but the server accepted it";
                        }
                        $warned++;

                        continue;
                    }

                    if ($result['blockedAfterFill']) {
                        $failures[] = "{$label}: Confirm Payment blocked after Fill (estimate {$result['total']}, fill {$result['fill']})";
                    }
                    if ($result['blockedAfterTender']) {
                        $failures[] = "{$label}: Confirm Payment blocked after tendering cash (estimate {$result['total']}, applied {$result['appliedFromTender']})";
                    }

                    // Pay exactly what Fill put in, as the cashier would.
                    $response = $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", [
                        'discounts' => $result['discounts'],
                        'payments' => [['method' => 'cash', 'amount' => $result['fill'], 'tendered_amount' => $result['fill']]],
                    ]);
                    $order->refresh();

                    if ($order->payment_status !== PaymentStatus::Paid) {
                        $failures[] = "{$label}: server refused the Fill amount {$result['fill']}: ".json_encode(session('errors')?->all());

                        continue;
                    }

                    $serverTotal = (string) $order->currentInvoiceSnapshot->total_amount_due;
                    if ($serverTotal !== $result['fill']) {
                        $failures[] = "{$label}: form Fill {$result['fill']} but server charged {$serverTotal}";
                    }
                }
            }
        }

        $this->assertGreaterThan(300, $checked, 'Too few mixes were actually checked.');
        $this->assertGreaterThan(0, $warned, 'The over-the-bill mixes should be caught by the form.');
        $this->assertSame([], $failures, count($failures)." of {$checked} checkouts disagree:\n".implode("\n", array_slice($failures, 0, 40)));
    }

    public function test_tendering_more_cash_than_due_settles_the_bill_with_change(): void
    {
        Setting::current()->update(['tax_registration_type' => 'vat', 'tax_rate' => 12, 'service_charge_enabled' => false]);
        $order = $this->order([2710]);
        $items = $order->items->pluck('id')->all();

        $result = $this->runForm($order, [$this->rules['senior_citizen']->id => $this->persons([['items', $items]])], 4000);
        $this->assertFalse($result['blockedAfterTender']);

        $this->actingAs($this->admin)->patch("/orders/{$order->id}/mark-as-paid", [
            'discounts' => $result['discounts'],
            'payments' => [['method' => 'cash', 'amount' => $result['appliedFromTender'], 'tendered_amount' => '4000']],
        ])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $due = (string) $order->currentInvoiceSnapshot->total_amount_due;
        $this->assertSame($result['appliedFromTender'], $due);
        $this->assertSame(bcsub('4000', $due, 2), (string) $order->payments->sole()->change_amount);
    }

    /**
     * Every kind of discount and the mixes the form allows, built against
     * the order's own item ids.
     *
     * @param  list<int>  $prices
     * @return array<string, callable(list<int>): array<int|string, array<string, mixed>>>
     */
    private function discountMixes(array $prices): array
    {
        $senior = $this->rules['senior_citizen']->id;
        $pwd = $this->rules['pwd']->id;
        $diplomat = $this->rules['diplomat']->id;
        $customPercent = $this->rules['custom_percent']->id;
        $customAmount = $this->rules['custom_amount']->id;
        $total = array_sum($prices);

        $mixes = [
            'no discount' => fn ($items) => [],
            '1 senior, all food' => fn ($items) => [$senior => $this->persons([['items', $items]])],
            '1 senior, first item' => fn ($items) => [$senior => $this->persons([['items', [$items[0]]]])],
            '1 senior, typed amount' => fn ($items) => [$senior => $this->persons([['amount', round($total / 3, 2)]])],
            '1 PWD, all food' => fn ($items) => [$pwd => $this->persons([['items', $items]])],
            '1 PWD, typed amount' => fn ($items) => [$pwd => $this->persons([['amount', 777]])],
            'diplomat 1 of 3' => fn ($items) => [$diplomat => $this->persons([['none']], 3)],
            'diplomat 2 of 7' => fn ($items) => [$diplomat => $this->persons([['none'], ['none']], 7)],
            'custom 10%' => fn ($items) => [$customPercent => $this->custom('10')],
            'custom 12.5%' => fn ($items) => [$customPercent => $this->custom('12.5')],
            'custom 33%' => fn ($items) => [$customPercent => $this->custom('33')],
            'custom less 123.45' => fn ($items) => [$customAmount => $this->custom('123.45')],
            'senior (amount) + diplomat 1 of 4' => fn ($items) => [
                $senior => $this->persons([['amount', round($total / 4, 2)]]),
                $diplomat => $this->persons([['none']], 4),
            ],
        ];

        if (count($prices) >= 2) {
            $mixes += [
                '2 seniors, split food' => fn ($items) => [$senior => $this->persons([['items', [$items[0]]], ['items', array_slice($items, 1)]])],
                'senior + PWD, split food' => fn ($items) => [
                    $senior => $this->persons([['items', [$items[0]]]]),
                    $pwd => $this->persons([['items', array_slice($items, 1)]]),
                ],
                '2 seniors, typed amounts' => fn ($items) => [$senior => $this->persons([['amount', round($total / 5, 2)], ['amount', 101.01]])],
            ];
        }

        if (count($prices) >= 3) {
            $mixes += [
                '3 seniors, one item each' => fn ($items) => [$senior => $this->persons([['items', [$items[0]]], ['items', [$items[1]]], ['items', [$items[2]]]])],
                '2 seniors + 1 PWD + diplomat 1 of 6' => fn ($items) => [
                    $senior => $this->persons([['items', [$items[0]]], ['items', [$items[1]]]]),
                    $pwd => $this->persons([['items', [$items[2]]]]),
                    $diplomat => $this->persons([['none']], 6),
                ],
            ];
        }

        return $mixes;
    }

    /**
     * A person-rule selection in the form's own shape.
     *
     * @param  list<array{0: string, 1?: mixed}>  $people  ['items', ids] | ['amount', n] | ['none']
     */
    private function persons(array $people, int|string $totalPersons = ''): array
    {
        return [
            'enteredValue' => null,
            'reason' => '',
            'totalPersons' => $totalPersons,
            'persons' => array_map(fn (array $person) => [
                'qualifiedName' => 'Guest '.random_int(100, 999),
                'idNumber' => 'ID-'.random_int(10000, 99999),
                'eligMode' => $person[0] === 'amount' ? 'amount' : 'items',
                'itemIds' => $person[0] === 'items' ? $person[1] : [],
                'eligibleAmount' => $person[0] === 'amount' ? $person[1] : '',
            ], $people),
        ];
    }

    private function custom(string $value): array
    {
        return ['enteredValue' => $value, 'reason' => 'Test', 'totalPersons' => '', 'persons' => [['qualifiedName' => '', 'idNumber' => '', 'eligMode' => 'items', 'itemIds' => [], 'eligibleAmount' => '']]];
    }

    /**
     * Render the real checkout page, take the config it hands the browser,
     * and run the form's own JS against it.
     */
    private function runForm(Order $order, array $selections, int $tendered = 0): array
    {
        $html = $this->actingAs($this->admin)->get(route('orders.show', $order))->assertOk()->getContent();
        $this->assertSame(1, preg_match("/orderPayment\(JSON\.parse\('(.+?)'\)\)/s", $html, $m), 'Checkout config not found on the page.');
        $config = json_decode(json_decode('"'.html_entity_decode($m[1], ENT_QUOTES).'"'), true);

        $process = new Process(['node', base_path('tests/Support/checkout-harness.mjs')]);
        $process->setInput(json_encode([
            'config' => $config,
            'selections' => (object) $selections,
            'tendered' => $tendered ?: (int) ceil(($config['orderTotal'] * 1.2) / 100) * 100,
        ]));
        $process->mustRun();

        return json_decode($process->getOutput(), true);
    }

    private function order(array $prices): Order
    {
        static $n = 0;
        $n++;
        $total = number_format(array_sum($prices), 2, '.', '');
        $order = Order::create([
            'order_number' => sprintf('88-CT-%04d', $n), 'order_type' => 'dine_in', 'area_id' => $this->space->area_id,
            'space_category_id' => $this->space->category_id, 'space_id' => $this->space->id,
            'status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => $total,
        ]);
        foreach ($prices as $i => $price) {
            OrderItem::create(['order_id' => $order->id, 'item_name' => 'Item '.($i + 1), 'unit_price' => $price, 'quantity' => 1, 'subtotal' => $price]);
        }

        return $order->fresh(['items']);
    }
}
