<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

// "A number in the admin menu may have changed: ask for the counts again."
//
// The signal is EMPTY on purpose. Each browser asks GET /admin/attention-counts itself, so everybody
// gets only the counts they may see, and a signal that arrives twice can never count something twice.
//
// AfterCommit: sent only when the change is really saved. Rescue: if Reverb is down, the error is
// logged and the order, payment or review still goes through.
class AdminCountsChanged implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    public function broadcastOn(): array
    {
        return [new PrivateChannel('staff.attention')];
    }

    // The app listens for ".admin.counts"
    public function broadcastAs(): string
    {
        return 'admin.counts';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
