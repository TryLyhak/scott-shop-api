<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

class PruneNotifications extends Command
{
    protected $signature = 'notifications:prune {--days=90 : Delete read notifications older than this many days}';

    protected $description = 'Delete old notifications that were already read, so the table does not grow forever';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));

        // Only READ ones: an unread notification stays until the person has seen it.
        // Deleted in chunks of 1000 so a big table does not lock MySQL for long.
        $deleted = 0;
        do {
            $batch = DatabaseNotification::query()
                ->whereNotNull('read_at')
                ->where('created_at', '<', now()->subDays($days))
                ->limit(1000)
                ->delete();
            $deleted += $batch;
        } while ($batch === 1000);

        $this->info("Deleted {$deleted} old notification(s).");

        return self::SUCCESS;
    }
}
