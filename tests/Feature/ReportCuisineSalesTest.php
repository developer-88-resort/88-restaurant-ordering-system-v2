<?php

namespace Tests\Feature;

use App\Enums\Cuisine;
use App\Enums\UserRole;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderInvoiceSnapshot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Reports' Sales by Cuisine: Filipino food, Korean food and Others out of
 * the restaurant sales, each dish by its menu category's cuisine, adding up
 * to Net Collected (Sales by Area) to the centavo.
 */
class ReportCuisineSalesTest extends TestCase
{
    use RefreshDatabase;

    private int $invoice = 0;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => true]);
    }

    private function item(string $category, Cuisine $cuisine, string $name, string $price): MenuItem
    {
        $menuCategory = MenuCategory::firstOrCreate(['name' => $category], ['sort_order' => 1, 'is_active' => true, 'cuisine' => $cuisine]);

        return MenuItem::create([
            'menu_category_id' => $menuCategory->id, 'name' => $name, 'price' => $price,
            'pricing_type' => 'fixed', 'availability_status' => 'available',
        ]);
    }

    /**
     * A paid order of these [item, qty] lines, invoiced at $due (what the
     * guest actually paid after any discount).
     */
    private function paidOrder(array $lines, string $due, ?Carbon $at = null): Order
    {
        $order = Order::create([
            'order_type' => 'dine_in', 'order_number' => 'CUI-'.uniqid(), 'status' => 'served',
            'payment_status' => 'paid', 'total_amount' => $due,
        ]);

        foreach ($lines as [$item, $qty]) {
            $order->items()->create([
                'menu_item_id' => $item->id, 'item_name' => $item->name, 'unit_price' => $item->price,
                'quantity' => $qty, 'subtotal' => bcmul((string) $item->price, (string) $qty, 2), 'line_type' => 'fixed',
            ]);
        }

        OrderInvoiceSnapshot::create([
            'order_id' => $order->id,
            'invoice_number' => 'CUI-'.(++$this->invoice),
            'business_name' => 'Test Resort',
            'tax_registration_type' => 'non_vat',
            'tax_rate' => '12.00',
            'prices_include_vat' => true,
            'invoice_title' => 'Non-VAT Invoice',
            'gross_sales' => $order->items()->sum('subtotal'),
            'total_amount_due' => $due,
            'computed_at' => $at ?? now(),
        ]);

        return $order;
    }

    private function cuisineSales(array $query = ['range' => 'all']): array
    {
        $response = $this->actingAs($this->admin())->get(route('superadmin.reports.index', $query));
        $response->assertOk();

        return $response->viewData('cuisineSales');
    }

    private function row(array $sales, Cuisine $cuisine): array
    {
        return collect($sales['rows'])->firstWhere('key', $cuisine->value);
    }

    public function test_sales_split_by_cuisine_and_add_up_to_net_collected(): void
    {
        $sinigang = $this->item('SOUPS', Cuisine::Filipino, 'Sinigang', '300.00');
        $bibimbap = $this->item('KOREAN SINGLE MEAL SET', Cuisine::Korean, 'Bibimbap', '400.00');
        $soda = $this->item('SODA', Cuisine::Other, 'Coke', '100.00');

        $this->paidOrder([[$sinigang, 1], [$bibimbap, 1], [$soda, 1]], '800.00');
        $this->paidOrder([[$bibimbap, 2]], '800.00');

        $sales = $this->cuisineSales();

        $this->assertEqualsWithDelta(300.00, $this->row($sales, Cuisine::Filipino)['net'], 0.001);
        $this->assertEqualsWithDelta(1200.00, $this->row($sales, Cuisine::Korean)['net'], 0.001);
        $this->assertEqualsWithDelta(100.00, $this->row($sales, Cuisine::Other)['net'], 0.001);
        $this->assertEqualsWithDelta(1600.00, $sales['net'], 0.001);
        $this->assertEqualsWithDelta(75.0, $this->row($sales, Cuisine::Korean)['percent'], 0.001);
    }

    public function test_a_dish_s_own_cuisine_wins_over_its_category_s(): void
    {
        $pancit = $this->item('NOODLES', Cuisine::Filipino, 'Pancit Canton', '300.00');
        $japchae = $this->item('NOODLES', Cuisine::Filipino, 'Japchae', '400.00');
        $japchae->forceFill(['cuisine' => Cuisine::Korean])->save();

        $this->paidOrder([[$pancit, 1], [$japchae, 1]], '700.00');

        $sales = $this->cuisineSales();

        $this->assertEqualsWithDelta(300.00, $this->row($sales, Cuisine::Filipino)['net'], 0.001);
        $this->assertEqualsWithDelta(400.00, $this->row($sales, Cuisine::Korean)['net'], 0.001);
        $this->assertSame(['Japchae'], array_column($this->row($sales, Cuisine::Korean)['dishes'], 'name'));
    }

    public function test_a_discount_comes_off_each_cuisine_in_proportion_to_the_centavo(): void
    {
        $adobo = $this->item('PORK', Cuisine::Filipino, 'Adobo', '100.00');
        $ramyeon = $this->item('KOREAN NOODLES', Cuisine::Korean, 'Ramyeon', '200.00');

        // ₱300 of food paid as ₱233.33 (an odd discount): shared 1 : 2.
        $this->paidOrder([[$adobo, 1], [$ramyeon, 1]], '233.33');

        $sales = $this->cuisineSales();
        $filipino = $this->row($sales, Cuisine::Filipino);
        $korean = $this->row($sales, Cuisine::Korean);

        $this->assertEqualsWithDelta(100.00, $filipino['item_sales'], 0.001);
        $this->assertEqualsWithDelta(200.00, $korean['item_sales'], 0.001);
        $this->assertEqualsWithDelta(77.78, $filipino['net'], 0.001);
        $this->assertEqualsWithDelta(155.55, $korean['net'], 0.001);
        $this->assertEqualsWithDelta(233.33, $filipino['net'] + $korean['net'], 0.001);
    }

    public function test_the_total_matches_sales_by_area(): void
    {
        $adobo = $this->item('PORK', Cuisine::Filipino, 'Adobo', '175.50');
        $galbi = $this->item('KOREAN GRILL MEAT MENU', Cuisine::Korean, 'Galbi', '650.00');
        $beer = $this->item('BEER', Cuisine::Other, 'San Mig', '95.00');

        $this->paidOrder([[$adobo, 3], [$beer, 2]], '611.10');
        $this->paidOrder([[$galbi, 1], [$beer, 4], [$adobo, 1]], '1083.47');
        $this->paidOrder([[$galbi, 2]], '1300.00');

        $response = $this->actingAs($this->admin())->get(route('superadmin.reports.index', ['range' => 'all']));
        $sales = $response->viewData('cuisineSales');

        $this->assertEqualsWithDelta((float) $response->viewData('areaSales')->sum('total_revenue'), $sales['net'], 0.001);
        $this->assertEqualsWithDelta($sales['net'], array_sum(array_column($sales['rows'], 'net')), 0.001);
    }

    public function test_daily_breakdown_per_day(): void
    {
        $adobo = $this->item('PORK', Cuisine::Filipino, 'Adobo', '100.00');
        $ramyeon = $this->item('KOREAN NOODLES', Cuisine::Korean, 'Ramyeon', '200.00');

        $this->paidOrder([[$adobo, 1]], '100.00', Carbon::parse('2026-10-05 12:00'));
        $this->paidOrder([[$ramyeon, 1]], '200.00', Carbon::parse('2026-10-06 19:00'));
        $this->paidOrder([[$adobo, 2], [$ramyeon, 1]], '400.00', Carbon::parse('2026-10-06 20:00'));

        $sales = $this->cuisineSales(['range' => 'month', 'month' => '2026-10']);

        $this->assertSame(['2026-10-05', '2026-10-06'], array_column($sales['daily'], 'date'));
        $this->assertEqualsWithDelta(100.00, $sales['daily'][0]['filipino'], 0.001);
        $this->assertEqualsWithDelta(200.00, $sales['daily'][1]['filipino'], 0.001);
        $this->assertEqualsWithDelta(400.00, $sales['daily'][1]['korean'], 0.001);
        $this->assertEqualsWithDelta(600.00, $sales['daily'][1]['total'], 0.001);
    }

    public function test_the_section_shows_on_the_reports_page_and_pdf(): void
    {
        $adobo = $this->item('PORK', Cuisine::Filipino, 'Adobo', '100.00');
        $this->paidOrder([[$adobo, 1]], '100.00');

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('superadmin.reports.index', ['range' => 'all']))
            ->assertOk()
            ->assertSee('Sales by Cuisine')
            ->assertSee('Filipino Food')
            ->assertSee('Korean Food')
            ->assertSee('Total Restaurant Sales');

        $this->actingAs($admin)->get(route('superadmin.reports.pdf', ['range' => 'all']))->assertOk();
    }

    public function test_each_cuisine_lists_its_dishes_most_sold_first(): void
    {
        $adobo = $this->item('PORK', Cuisine::Filipino, 'Adobo', '100.00');
        $sinigang = $this->item('SOUPS', Cuisine::Filipino, 'Sinigang', '400.00');
        $ramyeon = $this->item('KOREAN NOODLES', Cuisine::Korean, 'Ramyeon', '200.00');
        $coke = $this->item('SODA', Cuisine::Other, 'Coke', '50.00');

        $this->paidOrder([[$adobo, 2], [$sinigang, 1], [$coke, 1]], '650.00');
        $this->paidOrder([[$adobo, 1], [$ramyeon, 3]], '700.00');

        $sales = $this->cuisineSales();
        $filipino = $this->row($sales, Cuisine::Filipino)['dishes'];

        $this->assertSame(['Sinigang', 'Adobo'], array_column($filipino, 'name'));
        $this->assertSame([1, 3], array_column($filipino, 'qty'));
        $this->assertEqualsWithDelta(300.00, $filipino[1]['item_sales'], 0.001);
        $this->assertEqualsWithDelta(42.9, $filipino[1]['percent'], 0.001);
        $this->assertSame(['Ramyeon'], array_column($this->row($sales, Cuisine::Korean)['dishes'], 'name'));
        $this->assertSame(['Coke'], array_column($this->row($sales, Cuisine::Other)['dishes'], 'name'));

        // The dishes take the place of Best-Selling Items on the restaurant's Reports.
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('superadmin.reports.index', ['range' => 'all']))
            ->assertOk()->assertSee('Sinigang')->assertDontSee('Best-Selling Items');
        $this->actingAs($admin)->get(route('superadmin.reports.pdf', ['range' => 'all']))->assertOk();
    }

    public function test_the_category_form_saves_the_cuisine(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('menu-categories.store'), [
            'name' => 'KOREAN DESSERTS', 'sort_order' => 1, 'is_active' => true, 'cuisine' => 'korean',
        ])->assertRedirect();
        $category = MenuCategory::where('name', 'KOREAN DESSERTS')->firstOrFail();
        $this->assertSame(Cuisine::Korean, $category->cuisine);

        $this->actingAs($admin)->put(route('menu-categories.update', $category), [
            'name' => 'KOREAN DESSERTS', 'sort_order' => 1, 'is_active' => true, 'cuisine' => 'other',
        ])->assertRedirect();
        $this->assertSame(Cuisine::Other, $category->fresh()->cuisine);

        $this->actingAs($admin)->post(route('menu-categories.store'), [
            'name' => 'NO CUISINE', 'sort_order' => 2, 'is_active' => true,
        ])->assertRedirect();
        $this->assertSame(Cuisine::Other, MenuCategory::where('name', 'NO CUISINE')->firstOrFail()->cuisine);

        $this->actingAs($admin)->post(route('menu-categories.store'), [
            'name' => 'BAD', 'sort_order' => 3, 'cuisine' => 'japanese',
        ])->assertSessionHasErrors('cuisine');
    }
}
