<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneExpiredCache extends Command
{
    protected $signature = 'cache:prune-expired';

    protected $description = 'Delete expired rows from the database cache (rate-limit counters, old locks)';

    public function handle(): int
    {
        // Only the "database" cache store keeps rows in MySQL. Others clean themselves up.
        $store = config('cache.default');
        if (config("cache.stores.{$store}.driver") !== 'database') {
            $this->info("The cache store \"{$store}\" is not a database store: nothing to do.");

            return self::SUCCESS;
        }

        // Laravel deletes an expired row only when someone reads that exact key again.
        // Rate limits create one key per IP address or user, most never read again.
        $config = config("cache.stores.{$store}");
        $connection = DB::connection($config['connection'] ?? null);
        $now = now()->getTimestamp();

        $deleted = $connection->table($config['table'] ?? 'cache')->where('expiration', '<', $now)->delete();
        $locks = $connection->table($config['lock_table'] ?? 'cache_locks')->where('expiration', '<', $now)->delete();

        $this->info("Deleted {$deleted} expired cache row(s) and {$locks} old lock(s).");

        return self::SUCCESS;
    }
}
