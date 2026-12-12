<?php

namespace Laboratory\Monitoring\Console;

use Illuminate\Console\Command;
use Laboratory\Monitoring\Monitor;
use Throwable;

/**
 * Registers a deployment so LABORATORY can correlate new errors with releases.
 */
class ReleaseCommand extends Command
{
    protected $signature = 'laboratory:release
        {version? : Release version (defaults to LABORATORY_RELEASE)}
        {--commit= : Commit SHA (defaults to the current git HEAD when available)}
        {--deployed-by= : Who or what performed the deployment}
        {--deployed-at= : ISO8601 deployment time (defaults to now)}';

    protected $description = 'Register a release/deployment with LABORATORY';

    public function handle(Monitor $monitor): int
    {
        $version = (string) ($this->argument('version') ?: config('laboratory.release', ''));
        if ($version === '') {
            $this->error('No release version given. Pass one or set LABORATORY_RELEASE.');

            return self::FAILURE;
        }

        $commit = $this->option('commit') ?: $this->gitHead();
        if ($commit !== null && preg_match('/^[0-9a-f]{6,64}$/i', (string) $commit) !== 1) {
            $this->error('The commit SHA must be hexadecimal (6-64 characters).');

            return self::FAILURE;
        }

        $deployedAt = $this->option('deployed-at');
        if ($deployedAt !== null) {
            $timestamp = strtotime((string) $deployedAt);
            if ($timestamp === false) {
                $this->error('Invalid --deployed-at value.');

                return self::FAILURE;
            }
            $deployedAt = gmdate('Y-m-d\TH:i:s\Z', $timestamp);
        }

        if (! $monitor->isEnabled()) {
            $this->warn('LABORATORY reporting is disabled or not configured; release not registered.');

            return self::FAILURE;
        }

        $response = $monitor->registerRelease(
            $version,
            $commit !== null ? strtolower((string) $commit) : null,
            $deployedAt,
            $this->option('deployed-by') ?: null,
        );

        if ($response === null || ! $response->successful()) {
            $this->error('Release could not be registered'.($response ? " (HTTP {$response->status()})" : '').'.');

            return self::FAILURE;
        }

        $this->info("Release {$version} registered.");

        return self::SUCCESS;
    }

    private function gitHead(): ?string
    {
        try {
            $git = base_path('.git');
            if (! is_file($git.'/HEAD')) {
                return null;
            }

            $head = trim((string) file_get_contents($git.'/HEAD'));
            if (str_starts_with($head, 'ref: ')) {
                $ref = substr($head, 5);
                $file = $git.'/'.$ref;
                if (is_file($file)) {
                    $head = trim((string) file_get_contents($file));
                } elseif (is_file($git.'/packed-refs')) {
                    foreach (file($git.'/packed-refs', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                        if (str_ends_with($line, ' '.$ref)) {
                            $head = strtok($line, ' ');
                            break;
                        }
                    }
                }
            }

            return preg_match('/^[0-9a-f]{40,64}$/i', (string) $head) === 1 ? (string) $head : null;
        } catch (Throwable) {
            return null;
        }
    }
}
