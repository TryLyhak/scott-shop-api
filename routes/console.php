<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
// Every minute: cancel online orders that were not paid in time.
// withoutOverlapping stops a slow run from starting a second copy of itself.
Schedule::command('orders:expire-unpaid')->everyMinute()->withoutOverlapping();
