<?php

namespace App\Events;

use App\Support\CurrentDepartment;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class DashboardStatsChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            // The POS this happened in only ("dashboard-stats.minibar").
            new PrivateChannel(CurrentDepartment::orRestaurant()->channel('dashboard-stats')),
        ];
    }

    public function broadcastAs(): string
    {
        return 'DashboardStatsChanged';
    }
}
