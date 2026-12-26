<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    // The command part of every scheduled job, e.g. "notifications:prune --days=90"
    private function scheduled(): array
    {
        return collect(app(Schedule::class)->events())
            // The full text is like: '/usr/bin/php' 'artisan' orders:... (Windows uses " instead of ')
            ->mapWithKeys(fn (Event $event) => [trim(Str::after($event->command, 'artisan'), "\"' ") => $event])
            ->all();
    }

    public function test_every_needed_job_is_scheduled(): void
    {
        $jobs = $this->scheduled();

        $this->assertArrayHasKey('orders:expire-unpaid', $jobs);
        $this->assertSame('* * * * *', $jobs['orders:expire-unpaid']->expression);

        foreach (['notifications:prune --days=90', 'sanctum:prune-expired --hours=24', 'queue:prune-failed --hours=168', 'cache:prune-expired'] as $command) {
            $this->assertArrayHasKey($command, $jobs);
            // Nightly at a quiet hour in Cambodia, while the app itself stays in UTC
            $this->assertSame('Asia/Phnom_Penh', $jobs[$command]->timezone);
        }
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_the_nightly_cleanup_runs_at_3am_phnom_penh_which_is_8pm_utc(): void
    {
        $job = $this->scheduled()['notifications:prune --days=90'];

        // 20:00 UTC = 03:00 the next morning in Phnom Penh (UTC+7)
        $this->travelTo(now('UTC')->setDate(2026, 12, 11)->setTime(20, 0));
        $this->assertTrue($job->isDue($this->app));

        $this->travelTo(now('UTC')->setDate(2026, 12, 11)->setTime(3, 0));
        $this->assertFalse($job->isDue($this->app));
    }

    // The real scheduler is never started here: it would open a second program outside the test database.
    // The test takes the job's lock like a real run does, and never gives it back (a killed run).
    public function test_a_killed_expiry_run_blocks_the_next_ones_for_at_most_ten_minutes(): void
    {
        // The database lock, as in the real app (the array lock of the tests never looks at the end time).
        // No own connection: it stays in the test database.
        config(['cache.default' => 'database', 'cache.stores.database.connection' => null, 'cache.stores.database.lock_connection' => null]);

        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 2, ['payment_method' => 'khqr']);
        $order->update(['payment_expires_at' => now()->subMinute()]);

        $job = $this->scheduled()['orders:expire-unpaid'];
        $this->assertFalse($job->shouldSkipDueToOverlapping()); // free: this run now has the lock

        $this->travel(9)->minutes();
        $this->assertFalse($job->filtersPass($this->app)); // still skipped

        $this->travel(2)->minutes();
        $this->assertTrue($job->filtersPass($this->app)); // the forgotten lock has ended

        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(100, $product->fresh()->stock_quantity);
    }

    public function test_prune_deletes_only_old_read_notifications(): void
    {
        $customer = $this->makeCustomer();
        $make = fn (int $daysAgo, bool $read) => DatabaseNotification::create([
            'id' => (string) Str::uuid(),
            'type' => 'order.placed',
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'data' => ['key' => 'order.placed', 'params' => []],
            'read_at' => $read ? now()->subDays($daysAgo) : null,
            'created_at' => now()->subDays($daysAgo),
        ]);

        $oldRead = $make(120, true);
        $oldUnread = $make(120, false);   // never seen: kept
        $newRead = $make(10, true);       // too young: kept

        $this->artisan('notifications:prune --days=90')
            ->expectsOutput('Deleted 1 old notification(s).')
            ->assertSuccessful();

        $this->assertModelMissing($oldRead);
        $this->assertModelExists($oldUnread);
        $this->assertModelExists($newRead);
    }
}
