<?php

namespace App\Support;

use App\Enums\IncidentImpact;
use App\Enums\IncidentStatus;
use App\Models\StatusIncident;
use App\Models\StatusIncidentUpdate;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Whether the kitchen printer bridge (`php artisan printer:bridge` on the
 * restaurant PC) is up, for the status page's Kitchen Printing row.
 *
 * The bridge asks GET /api/printer-jobs for work every 3 seconds; each ask
 * is its heartbeat. Silent for longer than OFFLINE_AFTER_SECONDS means
 * down: shown live as an open "Printer bridge offline", and saved as a
 * resolved incident (from its last check-in to its return) once it is back,
 * so the day's bar keeps the outage. Never saved open, so it can't be taken
 * for Maintenance Mode's incident (SettingController uses the open one).
 */
class PrinterBridgeStatus
{
    /** Longer than printing a slip's copies, during which it doesn't ask. */
    public const OFFLINE_AFTER_SECONDS = 120;

    public const TITLE = 'Printer bridge offline';

    protected const CACHE_KEY = 'printer-bridge:last-seen';

    /** Called on every bridge check-in. */
    public static function seen(): void
    {
        $last = self::lastSeen();
        if ($last && $last->diffInSeconds(now()) > self::OFFLINE_AFTER_SECONDS) {
            StatusIncident::create([
                'title' => self::TITLE,
                'impact' => IncidentImpact::Major,
                'components' => ['printing'],
                'started_at' => $last,
                'resolved_at' => now(),
            ]);
        }

        Cache::forever(self::CACHE_KEY, now()->getTimestamp());
    }

    /** When the bridge last checked in; null if it never has. */
    public static function lastSeen(): ?Carbon
    {
        $timestamp = Cache::get(self::CACHE_KEY);

        // In the app's timezone: status_incidents keeps local times (dateTime).
        return $timestamp ? Carbon::createFromTimestamp($timestamp, config('app.timezone')) : null;
    }

    public static function isOffline(): bool
    {
        $last = self::lastSeen();

        return $last !== null && $last->diffInSeconds(now()) > self::OFFLINE_AFTER_SECONDS;
    }

    /** The outage going on right now, unsaved, for the status page; null when up. */
    public static function liveIncident(): ?StatusIncident
    {
        if (! self::isOffline()) {
            return null;
        }

        $last = self::lastSeen();
        $incident = new StatusIncident([
            'title' => self::TITLE,
            'impact' => IncidentImpact::Major,
            'components' => ['printing'],
            'started_at' => $last,
            'resolved_at' => null,
        ]);
        $incident->setRelation('updates', collect([
            tap(new StatusIncidentUpdate([
                'status' => IncidentStatus::Investigating,
                'message' => __('The kitchen printer bridge has not checked in since :time. Direct Print slips wait in the queue and print as soon as it is back.', ['time' => StatusPage::stamp($last)]),
            ]), fn (StatusIncidentUpdate $update) => $update->created_at = $last),
        ]));

        return $incident;
    }
}
