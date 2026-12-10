<?php

namespace Database\Seeders;

use App\Enums\Department;
use App\Enums\OrderSource;
use App\Enums\OrderType;
use App\Models\Area;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Room;
use App\Models\Space;
use App\Models\SpaceCategory;
use App\Models\User;
use App\Services\OrderCreator;
use App\Services\PaymentFinalizer;
use App\Services\TableSessionManager;
use App\Support\CurrentDepartment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * SAMPLE data for testing the Minibar POS on localhost: its MINIBAR-MN area
 * with tables MN-T 1–10 (as on production), and a week of orders paid in
 * every way (cash, GCash, card, a foreign card, locker, kubo and room
 * charges) plus a few open tables today, so Order Management, Overview and
 * Reports have something to show.
 *
 * Orders and payments go through the real services (OrderCreator,
 * PaymentFinalizer), the same as the screens. Every order's customer is
 * "SAMPLE …" so they are easy to find and remove. Never on production.
 *
 *   php artisan db:seed --class=MinibarSampleDataSeeder
 */
class MinibarSampleDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Sample data is for localhost only; nothing was added.');

            return;
        }

        CurrentDepartment::set(Department::Minibar);

        $menu = MenuItem::query()->whereNull('deleted_at')->with('variants')->get()
            ->filter(fn (MenuItem $item) => (float) $item->price > 0 || $item->variants->isNotEmpty())
            ->values();
        if ($menu->isEmpty()) {
            $this->command?->warn('The Minibar has no menu yet: run MinibarMenuSeeder first.');

            return;
        }

        $staff = User::where('name', 'TEST Minibar Staff')->first() ?? User::where('department', 'minibar')->first();
        $cashier = User::where('name', 'TEST Minibar')->first() ?? $staff;
        $tables = $this->tables();
        $rooms = Room::orderBy('id')->limit(10)->pluck('id');

        mt_srand(88); // the same sample every run
        // The real time, taken once: each order below moves the clock to
        // its own time, so "today" must not be read again after that.
        $now = Carbon::now();
        $today = $now->copy()->startOfDay();
        $methods = ['cash', 'gcash', 'cash', 'card', 'locker_charge', 'cash', 'kubo_charge', 'gcash', 'room_charge', 'card_foreign', 'maya', 'cash'];
        $paid = 0;
        $open = 0;

        // Six days back to yesterday: three to five paid orders a day.
        foreach (range(6, 1) as $daysAgo) {
            foreach (range(1, mt_rand(3, 5)) as $n) {
                $at = $today->copy()->subDays($daysAgo)->setTime(mt_rand(10, 21), mt_rand(0, 59));
                $order = $this->order($menu, $tables->random(), $staff, $at, 'SAMPLE Guest '.($paid + 1));
                $this->pay($order, $methods[$paid % count($methods)], $cashier, $at->copy()->addMinutes(mt_rand(20, 70)), $rooms);
                $paid++;
            }
        }

        // Today: a few paid, and three tables still open (unpaid).
        foreach (range(1, 3) as $n) {
            $at = $now->copy()->subMinutes(mt_rand(90, 240));
            $order = $this->order($menu, $tables->random(), $staff, $at, 'SAMPLE Guest '.($paid + 1));
            $this->pay($order, $methods[$paid % count($methods)], $cashier, $at->copy()->addMinutes(30), $rooms);
            $paid++;
        }
        foreach ($tables->take(3) as $table) {
            $this->order($menu, $table, $staff, $now->copy()->subMinutes(mt_rand(5, 60)), 'SAMPLE Open Table');
            $open++;
        }

        Carbon::setTestNow();
        CurrentDepartment::set(null);

        $this->command?->info("Minibar sample data: {$tables->count()} tables, {$paid} paid orders over 7 days, {$open} open tables today.");
    }

    /** MINIBAR-MN with tables MN-T 1–10, as on production (kept if already there). */
    private function tables()
    {
        $area = Area::firstOrCreate(['slug' => 'minibar-mn'], ['name' => 'MINIBAR-MN', 'sort_order' => 0, 'is_active' => true]);
        $category = SpaceCategory::firstOrCreate(
            ['area_id' => $area->id, 'slug' => 'minibar-mn'],
            ['name' => 'MINIBAR-MN', 'is_free' => false, 'is_active' => true, 'sort_order' => 0],
        );

        foreach (range(1, 10) as $n) {
            Space::firstOrCreate(
                ['category_id' => $category->id, 'name' => "MN-T {$n}"],
                ['area_id' => $area->id, 'code' => "MN-T {$n}", 'sort_order' => $n],
            );
        }

        return Space::where('category_id', $category->id)->orderBy('sort_order')->get();
    }

    private function order($menu, Space $table, ?User $staff, Carbon $at, string $customer): Order
    {
        Carbon::setTestNow($at);
        // As the screens do: the table as it is now (an earlier sample may
        // have occupied and freed it), so a new order marks it Occupied.
        $table = $table->fresh();

        $lines = $menu->random(mt_rand(1, 4))->map(fn (MenuItem $item) => [
            'menu_item_id' => $item->id,
            'menu_item_variant_id' => $item->variants->first()?->id,
            'quantity' => mt_rand(1, 3),
        ])->values()->all();

        $order = OrderCreator::create($lines, [
            'order_type' => OrderType::DineIn,
            'area_id' => $table->area_id,
            'space_category_id' => $table->category_id,
            'space_id' => $table->id,
            'space_session_id' => TableSessionManager::findOrOpenFor($table)->id,
            'created_by' => $staff?->id,
            'order_source' => OrderSource::Staff,
            'customer_name' => $customer,
        ], $table);

        return $order->refresh();
    }

    private function pay(Order $order, string $method, User $cashier, Carbon $at, $rooms): void
    {
        Carbon::setTestNow($at);
        $due = (string) $order->total_amount;
        $ref = 'S'.mt_rand(100000, 999999);

        $entry = match ($method) {
            'cash' => ['method' => 'cash', 'amount' => $due, 'tendered_amount' => (string) (ceil(((float) $due) / 100) * 100)],
            'gcash', 'maya' => ['method' => $method, 'amount' => $due, 'reference' => $ref],
            'card' => ['method' => 'card', 'amount' => $due, 'card_brand' => 'Visa', 'reference' => $ref, 'approval_code' => 'AP'.mt_rand(1000, 9999)],
            'card_foreign' => ['method' => 'card', 'amount' => $due, 'card_brand' => 'Mastercard', 'reference' => $ref, 'approval_code' => 'AP'.mt_rand(1000, 9999), 'foreign_card' => true],
            'locker_charge' => ['method' => 'locker_charge', 'amount' => $due, 'spot_no' => mt_rand(1, 50), 'guest_name' => $order->customer_name],
            'kubo_charge' => ['method' => 'kubo_charge', 'amount' => $due, 'spot_no' => mt_rand(1, 20), 'guest_name' => $order->customer_name],
            'room_charge' => ['method' => 'room_charge', 'amount' => $due, 'room_id' => $rooms->random(), 'guest_name' => $order->customer_name],
        };

        PaymentFinalizer::finalize($order, ['payments' => [$entry], 'discounts' => []], $cashier);
        $order->refresh()->completeIfSettled();
    }
}
