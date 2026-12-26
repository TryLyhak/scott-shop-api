<?php

use Illuminate\Support\Facades\Schedule;

// ---------------------------------------------------------------------------
// Scheduled jobs. ONE cron line on the server runs them all (see DEPLOYMENT.md):
//   * * * * * cd /path/to/scott-shop-api && php artisan schedule:run >> /dev/null 2>&1
// On your own computer: php artisan schedule:work   (list them: php artisan schedule:list)
//
// The app works in UTC. Daily jobs run at a quiet hour in CAMBODIA (03:00 Phnom Penh time),
// so they get ->timezone('Asia/Phnom_Penh').
// withoutOverlapping: a slow run never starts a second copy of itself.
// ---------------------------------------------------------------------------

// Every minute: cancel online orders that were not paid in time and put their stock back.
// The lock ends after 10 minutes: a killed run (power cut) may leave it behind, and Laravel's normal
// 24 hours would keep stock reserved all day. The job itself stops after 5 minutes (MAX_MINUTES).
Schedule::command('orders:expire-unpaid')->everyMinute()->withoutOverlapping(10);

// Every night: delete read notifications older than 90 days.
Schedule::command('notifications:prune --days=90')
    ->dailyAt('03:00')
    ->timezone('Asia/Phnom_Penh')
    ->withoutOverlapping();

// Every night: delete login tokens that expired more than a day ago (only if SANCTUM_EXPIRATION is set).
Schedule::command('sanctum:prune-expired --hours=24')
    ->dailyAt('03:10')
    ->timezone('Asia/Phnom_Penh');

// Every night: forget failed queue jobs older than 7 days.
Schedule::command('queue:prune-failed --hours=168')
    ->dailyAt('03:20')
    ->timezone('Asia/Phnom_Penh');

// Every night: delete expired rate-limit counters and locks from the database cache.
Schedule::command('cache:prune-expired')
    ->dailyAt('03:30')
    ->timezone('Asia/Phnom_Penh');
