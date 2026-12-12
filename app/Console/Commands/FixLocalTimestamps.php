<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// ONE-TIME repair for a local database that was used before MySQL was set to UTC.
//
// Before: MySQL used the PC's time zone (for example +07:00). Laravel sends times in UTC,
// but MySQL read them as local time, so every TIMESTAMP Laravel wrote is stored 7 hours early.
// After the switch to '+00:00' those rows read 7 hours early, so this command adds the
// PC's offset back to them.
//
// Columns that MySQL filled by itself (CURRENT_TIMESTAMP) were already stored correctly,
// so they are skipped. A fresh database (production) never needs this command.
class FixLocalTimestamps extends Command
{
    protected $signature = 'db:fix-local-timestamps
        {--dry-run : Only show how many rows would change, change nothing}';

    protected $description = 'One-time: move times written before MySQL used UTC to real UTC (local database only)';

    // The audit action that marks the repair as done (so it can never run twice)
    public const DONE_ACTION = 'system.timestamps_fixed';

    // Filled by MySQL's CURRENT_TIMESTAMP before the switch, so already correct
    private const SKIP = ['audit_logs.created_at', 'order_status_histories.created_at'];

    public function handle(AuditLogger $audit): int
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->error('This command is only for MySQL.');

            return self::FAILURE;
        }

        // 1. Safety: the connection must already use UTC (config/database.php)
        $sessionZone = DB::selectOne('SELECT @@session.time_zone AS tz')->tz;
        if ($sessionZone !== '+00:00') {
            $this->error("MySQL is not using UTC yet (it uses {$sessionZone}). Check 'timezone' => '+00:00' in config/database.php.");

            return self::FAILURE;
        }

        // 2. Safety: never twice on the same rows
        $done = AuditLog::where('action', self::DONE_ACTION)->first();
        if ($done) {
            $this->warn("Already done on {$done->created_at} UTC. Nothing was changed.");

            return self::SUCCESS;
        }

        // 3. How far the PC's time zone is from UTC right now (in minutes)
        $offset = (int) DB::selectOne(
            "SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', 'SYSTEM')) AS m"
        )->m;
        if ($offset === 0) {
            $this->info('The MySQL server already runs in UTC, so there is nothing to fix.');

            return self::SUCCESS;
        }

        // 4. Every TIMESTAMP column, grouped by table
        $columns = DB::select(
            "SELECT table_name AS t, column_name AS c FROM information_schema.columns
             WHERE table_schema = DATABASE() AND data_type = 'timestamp' ORDER BY table_name, ordinal_position"
        );
        $tables = [];
        foreach ($columns as $column) {
            if (! in_array("{$column->t}.{$column->c}", self::SKIP, true)) {
                $tables[$column->t][] = $column->c;
            }
        }

        // 5. Count the rows that have at least one time to move
        $plan = [];
        foreach ($tables as $table => $cols) {
            $anySet = implode(' OR ', array_map(fn ($c) => "`{$c}` IS NOT NULL", $cols));
            $rows = (int) DB::selectOne("SELECT COUNT(*) AS n FROM `{$table}` WHERE {$anySet}")->n;
            if ($rows > 0) {
                $plan[$table] = ['rows' => $rows, 'columns' => $cols];
            }
        }

        $hours = round($offset / 60, 2);
        $this->info("PC time zone offset: +{$hours} h. Times written by Laravel will move forward by that much.");
        $this->table(
            ['Table', 'Rows', 'Columns'],
            collect($plan)->map(fn ($p, $t) => [$t, $p['rows'], implode(', ', $p['columns'])])->values()->all()
        );
        $this->line('Skipped (already correct): '.implode(', ', self::SKIP));

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was changed.');

            return self::SUCCESS;
        }

        // Rows written AFTER the switch to UTC are already right, so nothing may write meanwhile
        $this->warn('Stop the API server, queue worker, scheduler and Reverb before going on.');
        if (! $this->confirm('Move these times now?')) {
            $this->info('Cancelled: nothing was changed.');

            return self::FAILURE;
        }

        // 6. All tables in one transaction: either everything moves or nothing does.
        // CONVERT_TZ(value, UTC, SYSTEM) adds the PC's offset (NULL stays NULL).
        DB::transaction(function () use ($plan, $audit, $offset) {
            foreach ($plan as $table => $p) {
                $set = implode(', ', array_map(
                    fn ($c) => "`{$c}` = CONVERT_TZ(`{$c}`, '+00:00', 'SYSTEM')",
                    $p['columns']
                ));
                DB::statement("UPDATE `{$table}` SET {$set}");
            }

            // The marker that stops a second run
            $audit->record(null, self::DONE_ACTION, 'Times written before MySQL used UTC were moved to UTC.', null, [
                'offset_minutes' => $offset,
                'rows' => collect($plan)->map(fn ($p) => $p['rows'])->all(),
            ]);
        });

        $this->info('Done. All times are now in UTC.');

        return self::SUCCESS;
    }
}
