<?php

namespace Tests\Feature;

use App\Enums\IncidentImpact;
use App\Models\StatusIncident;
use App\Support\PrinterBridgeStatus;
use App\Support\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The status page's Kitchen Printing row follows the printer bridge: its
 * every-3-seconds ask for jobs is the heartbeat, more than two minutes of
 * silence is an outage, and the outage is kept once the bridge is back.
 */
class PrinterBridgeStatusTest extends TestCase
{
    use RefreshDatabase;

    private array $bridge = ['Authorization' => 'Bearer bridge-secret'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['printing.bridge_token' => 'bridge-secret']);
    }

    private function printingRow(): array
    {
        return collect(StatusPage::build()['components'])->firstWhere('key', 'printing');
    }

    public function test_a_bridge_that_never_checked_in_is_not_reported_down(): void
    {
        $this->assertFalse(PrinterBridgeStatus::isOffline());
        $this->assertNull($this->printingRow()['state']);
        $this->get('/status')->assertOk()->assertSee('All systems operational');
    }

    public function test_a_silent_bridge_shows_as_down_then_its_outage_is_kept_when_it_is_back(): void
    {
        Carbon::setTestNow('2026-10-24 09:00:00');
        $this->getJson('/api/printer-jobs', $this->bridge)->assertOk();
        $this->assertNull($this->printingRow()['state'], 'just checked in: up');

        Carbon::setTestNow('2026-10-24 09:01:30');
        $this->assertNull($this->printingRow()['state'], '90 s without a check-in is still up');

        Carbon::setTestNow('2026-10-24 09:20:00');
        $this->assertSame(IncidentImpact::Major, $this->printingRow()['state']);
        $this->assertNull(collect(StatusPage::build()['components'])->firstWhere('key', 'ordering')['state'], 'only Kitchen Printing is affected');
        $this->get('/status')->assertOk()->assertSee('Printer bridge offline')->assertDontSee('All systems operational');
        $this->assertSame(0, StatusIncident::count(), 'an ongoing outage is not saved');

        // Back: the 20 minutes are saved as a resolved incident on Kitchen Printing.
        $this->getJson('/api/printer-jobs', $this->bridge)->assertOk();
        $this->assertNull($this->printingRow()['state']);
        $incident = StatusIncident::sole();
        $this->assertSame('Printer bridge offline', $incident->title);
        $this->assertSame(['printing'], $incident->components);
        $this->assertSame('2026-10-24 09:00:00', $incident->started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-24 09:20:00', $incident->resolved_at->format('Y-m-d H:i:s'));
        $this->assertNull(StatusIncident::open()->first(), 'never left open, so Maintenance Mode is not confused');
        $this->assertSame(20, $this->printingRow()['days']->last()['downMinutes']);

        // Ordinary check-ins every few seconds add nothing.
        Carbon::setTestNow('2026-10-24 09:20:03');
        $this->getJson('/api/printer-jobs', $this->bridge)->assertOk();
        $this->assertSame(1, StatusIncident::count());
    }
}
