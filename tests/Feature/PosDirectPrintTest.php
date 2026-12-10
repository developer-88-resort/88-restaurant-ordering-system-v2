<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PrinterJob;
use App\Services\Printing\KitchenSlipQueue;
use App\Services\Printing\PrinterRouting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Direct Print for the Massage and Minibar POS (config printing.pos_direct_print):
 * off by default, or on the restaurant kitchen printer, or on their own —
 * and each bridge only takes its own printer's jobs, the restaurant's
 * bridge (which doesn't say which printer) exactly as before.
 */
class PosDirectPrintTest extends TestCase
{
    use RefreshDatabase;

    private array $bridge = ['Authorization' => 'Bearer bridge-secret'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['printing.bridge_token' => 'bridge-secret']);
    }

    private function order(string $department, string $number): Order
    {
        $order = Order::create([
            'order_type' => 'takeout',
            'order_number' => $number,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'total_amount' => '110.00',
            'department' => $department,
        ]);
        $order->items()->create(['item_name' => 'SAN MIG PILSEN', 'unit_price' => '110.00', 'quantity' => 1, 'subtotal' => '110.00']);

        return $order->fresh();
    }

    private function jobsFor(?string $printer): array
    {
        $url = '/api/printer-jobs'.($printer ? '?printer='.$printer : '');

        return collect($this->getJson($url, $this->bridge)->assertOk()->json('jobs'))->pluck('id')->all();
    }

    public function test_the_restaurant_prints_on_its_kitchen_printer_as_before(): void
    {
        $order = $this->order('restaurant', '88-1026-001');
        $job = KitchenSlipQueue::queue($order);

        $this->assertSame('restaurant', $job->printer);
        $this->assertSame([$job->id], $this->jobsFor(null), 'a bridge that names no printer is the restaurant one');
    }

    public function test_minibar_direct_print_is_off_by_default(): void
    {
        $order = $this->order('minibar', 'MB-1026-001');

        $this->assertFalse(PrinterRouting::allowsDirectPrint($order));
        $this->assertNull(PrinterRouting::printerFor($order));
    }

    public function test_minibar_on_the_restaurant_kitchen_printer_is_marked_minibar(): void
    {
        config(['printing.pos_direct_print.minibar' => 'restaurant']);
        $order = $this->order('minibar', 'MB-1026-002');
        $job = KitchenSlipQueue::queue($order);

        $this->assertSame('restaurant', $job->printer);
        $this->assertSame([$job->id], $this->jobsFor(null));
        $this->assertStringContainsString('*** MINIBAR ***', $job->payload['html']);
        $this->assertStringContainsString('MINIBAR', $job->payload['title']);
    }

    public function test_minibar_on_its_own_printer_goes_only_to_its_own_bridge(): void
    {
        config(['printing.pos_direct_print.minibar' => 'own']);
        $restaurantJob = KitchenSlipQueue::queue($this->order('restaurant', '88-1026-002'));
        $minibarJob = KitchenSlipQueue::queue($this->order('minibar', 'MB-1026-003'));

        $this->assertSame('minibar', $minibarJob->printer);
        $this->assertSame([$minibarJob->id], $this->jobsFor('minibar'));
        $this->assertSame([$restaurantJob->id], $this->jobsFor(null), "the kitchen bridge never gets the Minibar's slip");
        $this->assertSame([], $this->jobsFor('massage'));
        $this->getJson('/api/printer-jobs?printer=nowhere', $this->bridge)->assertStatus(422);
        $this->assertSame('printing', PrinterJob::find($minibarJob->id)->status->value);
    }
}
