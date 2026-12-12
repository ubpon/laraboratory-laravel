<?php

namespace Laboratory\Monitoring\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laboratory\Monitoring\Monitor;
use Throwable;

/**
 * Runs coarse local health checks and sends healthy|degraded|unhealthy statuses.
 * No error messages, hostnames or credentials are transmitted.
 */
class HeartbeatCommand extends Command
{
    protected $signature = 'laboratory:heartbeat
        {--checks= : Comma separated checks to run (database,cache,queue)}
        {--dry-run : Run the checks without sending them}';

    protected $description = 'Send an application health heartbeat to LABORATORY';

    public function handle(Monitor $monitor): int
    {
        $checks = $this->option('checks')
            ? array_filter(array_map('trim', explode(',', (string) $this->option('checks'))))
            : (array) config('laboratory.heartbeat.checks', ['database', 'cache', 'queue']);

        $results = [];
        foreach ($checks as $check) {
            $results[$check] = match ($check) {
                'database', 'db' => $this->checkDatabase(),
                'cache' => $this->checkCache(),
                'queue' => $this->checkQueue(),
                default => null,
            };
        }
        $results = array_filter($results, static fn ($v) => $v !== null);

        $status = self::aggregate($results);

        $this->table(['Check', 'Status'], array_map(fn ($k, $v) => [$k, $v], array_keys($results), $results));
        $this->line("Overall: <info>{$status}</info>");

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        if (! $monitor->isEnabled()) {
            $this->warn('LABORATORY reporting is disabled or not configured; heartbeat not sent.');

            return self::FAILURE;
        }

        $response = $monitor->heartbeat($status, $results);

        if ($response === null || ! $response->successful()) {
            $this->error('Heartbeat could not be delivered'.($response ? " (HTTP {$response->status()})" : '').'.');

            return self::FAILURE;
        }

        $this->info('Heartbeat sent.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, string>  $results
     */
    public static function aggregate(array $results): string
    {
        if ($results === []) {
            return 'healthy';
        }

        if (($results['database'] ?? $results['db'] ?? null) === 'unhealthy') {
            return 'unhealthy';
        }

        $bad = array_filter($results, static fn ($s) => $s !== 'healthy');

        if ($bad === []) {
            return 'healthy';
        }

        return count($bad) === count($results) && in_array('unhealthy', $bad, true) ? 'unhealthy' : 'degraded';
    }

    private function checkDatabase(): string
    {
        try {
            $started = microtime(true);
            DB::connection()->select('select 1');

            return microtime(true) - $started > 1.0 ? 'degraded' : 'healthy';
        } catch (Throwable) {
            return 'unhealthy';
        }
    }

    private function checkCache(): string
    {
        try {
            $key = 'laboratory-heartbeat:'.Str::random(8);
            Cache::put($key, 'ok', 10);
            $ok = Cache::get($key) === 'ok';
            Cache::forget($key);

            return $ok ? 'healthy' : 'degraded';
        } catch (Throwable) {
            return 'unhealthy';
        }
    }

    private function checkQueue(): string
    {
        try {
            $connection = Queue::connection();
            if (method_exists($connection, 'size')) {
                $connection->size();
            }

            return 'healthy';
        } catch (Throwable) {
            return 'unhealthy';
        }
    }
}
