<?php

namespace Database\Seeders;

use App\Enums\Cuisine;
use App\Enums\Department;
use App\Enums\OrderSource;
use App\Enums\OrderType;
use App\Enums\UserRole;
use App\Models\DiscountRule;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Space;
use App\Models\User;
use App\Services\CheckoutDiscountResolver;
use App\Services\InvoiceCalculator;
use App\Services\OrderCreator;
use App\Services\PaymentFinalizer;
use App\Services\TableSessionManager;
use App\Support\CurrentDepartment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * TEMPORARY SAMPLE data for checking Reports' Sales by Cuisine on localhost:
 * restaurant orders from Oct 1 to today mixing Filipino, Korean and Other
 * dishes, some with a 10% discount, paid through the real services.
 * Customer "SAMPLE Cuisine …" on every order, so they are easy to remove.
 * Never on production.
 *
 *   php artisan db:seed --class=CuisineSampleDataSeeder
 */
class CuisineSampleDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Sample data is for localhost only; nothing was added.');

            return;
        }

        CurrentDepartment::set(Department::Restaurant);

        $menu = MenuItem::query()->whereNull('deleted_at')->where('price', '>', 0)->where('pricing_type', 'fixed')
            ->with('menuCategory')->get()
            ->filter(fn (MenuItem $item) => $item->menuCategory !== null)
            ->groupBy(fn (MenuItem $item) => $item->menuCategory->cuisine->value);

        foreach (Cuisine::cases() as $cuisine) {
            if (($menu[$cuisine->value] ?? collect())->isEmpty()) {
                $this->command?->error("No priced {$cuisine->value} menu items; nothing was added.");

                return;
            }
        }

        $cashier = User::where('role', UserRole::Superadmin)->where('is_active', true)->orderBy('id')->firstOrFail();
        $staff = User::where('department', 'restaurant')->where('role', UserRole::Staff)->where('is_active', true)->first() ?? $cashier;
        $tables = Space::orderBy('id')->get();
        $percentRule = DiscountRule::where('name', 'Custom Percentage Discount')->first();

        mt_srand(2026);
        $now = Carbon::now();
        $day = Carbon::parse('2026-10-01')->startOfDay();
        $count = 0;
        $discounted = 0;

        while ($day->lte($now)) {
            foreach (range(1, mt_rand(4, 8)) as $n) {
                $at = $day->copy()->setTime(mt_rand(10, 20), mt_rand(0, 59));
                if ($at->gt($now)) {
                    continue;
                }
                $order = $this->order($menu, $tables->random(), $staff, $at, 'SAMPLE Cuisine '.($count + 1));
                $discount = $percentRule && mt_rand(1, 6) === 1;
                $this->pay($order, $cashier, $at->copy()->addMinutes(mt_rand(25, 80)), $discount ? $percentRule : null, $count);
                $count++;
                $discounted += $discount ? 1 : 0;
            }
            $day->addDay();
        }

        Carbon::setTestNow();
        CurrentDepartment::set(null);

        $this->command?->info("Cuisine sample data: {$count} paid restaurant orders from Oct 1 to today ({$discounted} with a 10% discount).");
    }

    private function order($menu, Space $table, User $staff, Carbon $at, string $customer): Order
    {
        Carbon::setTestNow($at);
        $table = $table->fresh();

        // Mostly a mix: Filipino and/or Korean dishes, often with drinks or dessert.
        $picks = collect()
            ->merge($menu['filipino']->random(mt_rand(0, 2)))
            ->merge($menu['korean']->random(mt_rand(0, 2)))
            ->merge($menu['other']->random(mt_rand(0, 2)));
        if ($picks->isEmpty()) {
            $picks = $menu['filipino']->random(1);
        }

        $lines = $picks->unique('id')->map(fn (MenuItem $item) => [
            'menu_item_id' => $item->id,
            'quantity' => mt_rand(1, 3),
        ])->values()->all();

        return OrderCreator::create($lines, [
            'order_type' => OrderType::DineIn,
            'area_id' => $table->area_id,
            'space_category_id' => $table->category_id,
            'space_id' => $table->id,
            'space_session_id' => TableSessionManager::findOrOpenFor($table)->id,
            'created_by' => $staff->id,
            'order_source' => OrderSource::Staff,
            'customer_name' => $customer,
        ], $table)->refresh();
    }

    private function pay(Order $order, User $cashier, Carbon $at, ?DiscountRule $rule, int $n): void
    {
        Carbon::setTestNow($at);
        $discounts = $rule ? [['rule_id' => $rule->id, 'entered_value' => 10, 'reason' => 'SAMPLE promo']] : [];

        // What the bill comes to after the discount, the way PaymentFinalizer works it out.
        $order->load(['items.adjustments']);
        $resolution = CheckoutDiscountResolver::resolve($order, $discounts, $cashier, null, null);
        $setting = Setting::current();
        $due = InvoiceCalculator::computeWithDiscountLines([
            'gross_sales' => (string) $order->total_amount,
            'tax_registration_type' => $setting->tax_registration_type,
            'tax_rate' => (string) $setting->tax_rate,
            'prices_include_vat' => $setting->prices_include_vat,
            'discount_lines' => $resolution['lines'],
            'service_charge_enabled' => $setting->service_charge_enabled,
            'service_charge_percent' => $setting->service_charge_percent,
            'service_charge_taxable' => $setting->service_charge_taxable,
        ])['total_amount_due'];

        $method = ['cash', 'gcash', 'cash', 'card', 'cash', 'maya'][$n % 6];
        $ref = 'S'.mt_rand(100000, 999999);
        $entry = match ($method) {
            'cash' => ['method' => 'cash', 'amount' => $due, 'tendered_amount' => (string) (ceil(((float) $due) / 100) * 100)],
            'gcash', 'maya' => ['method' => $method, 'amount' => $due, 'reference' => $ref],
            'card' => ['method' => 'card', 'amount' => $due, 'card_brand' => 'Visa', 'reference' => $ref, 'approval_code' => 'AP'.mt_rand(1000, 9999)],
        };

        PaymentFinalizer::finalize($order, ['payments' => [$entry], 'discounts' => $discounts], $cashier);
        $order->refresh()->completeIfSettled();
    }
}
