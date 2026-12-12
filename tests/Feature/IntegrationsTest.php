<?php

namespace Laboratory\Monitoring\Tests\Feature;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laboratory\Monitoring\Monitor;
use Laboratory\Monitoring\Tests\TestCase;
use Mockery;
use RuntimeException;

class IntegrationsTest extends TestCase
{
    public function test_failed_jobs_are_reported_with_job_context_once(): void
    {
        Http::fake(['lab.test/*' => Http::response([], 202)]);

        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn('App\\Jobs\\SendInvoice');
        $job->shouldReceive('getQueue')->andReturn('default');
        $job->shouldReceive('attempts')->andReturn(3);
        $job->shouldReceive('getJobId')->andReturn('42');

        $e = new RuntimeException('smtp down');
        event(new JobFailed('redis', $job, $e));
        report($e); // the worker also reports it: must be de-duplicated

        $monitor = $this->app->make(Monitor::class);
        $this->assertSame(1, $monitor->bufferedCount());
        $monitor->flush();

        Http::assertSent(fn (Request $r) => $r['context']['job']['name'] === 'App\\Jobs\\SendInvoice'
            && $r['context']['job']['connection'] === 'redis'
            && $r['tags']['source'] === 'queue');
    }

    public function test_failed_scheduled_tasks_are_reported_immediately(): void
    {
        Http::fake(['lab.test/*' => Http::response([], 202)]);

        $task = new ScheduledEvent(Mockery::mock(EventMutex::class), 'php artisan reports:daily');
        $task->description('Daily report');

        event(new ScheduledTaskFailed($task, new RuntimeException('report failed')));

        Http::assertSent(fn (Request $r) => $r['tags']['source'] === 'scheduler'
            && $r['context']['scheduled_task']['description'] === 'Daily report');
    }

    public function test_logs_become_breadcrumbs(): void
    {
        Log::info('Payment started token=abc123');
        Log::debug('too chatty');

        $crumbs = $this->app->make(Monitor::class)->breadcrumbs();

        $this->assertCount(1, $crumbs);
        $this->assertSame('log', $crumbs[0]['category']);
        $this->assertStringNotContainsString('abc123', $crumbs[0]['message']);
    }

    public function test_heartbeat_command_sends_coarse_statuses(): void
    {
        config(['database.default' => 'testing', 'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        config(['queue.default' => 'sync']);
        Http::fake(['lab.test/*' => Http::response(['success' => true], 202)]);

        $this->artisan('laboratory:heartbeat')->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://lab.test/api/v1/heartbeat'
            && $r['status'] === 'healthy'
            && $r['checks'] === ['database' => 'healthy', 'cache' => 'healthy', 'queue' => 'healthy']
            && $r['release'] === 'v1.0.0');
    }

    public function test_heartbeat_reports_unhealthy_database(): void
    {
        config(['database.default' => 'broken', 'database.connections.broken' => ['driver' => 'sqlite', 'database' => '/nonexistent/dir/db.sqlite']]);
        Http::fake(['lab.test/*' => Http::response(['success' => true], 202)]);

        $this->artisan('laboratory:heartbeat', ['--checks' => 'database,cache'])->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r['status'] === 'unhealthy' && $r['checks']['database'] === 'unhealthy');
    }

    public function test_release_command_registers_release(): void
    {
        Http::fake(['lab.test/*' => Http::response(['success' => true], 201)]);

        $this->artisan('laboratory:release', [
            'version' => 'v2.0.0',
            '--commit' => 'ABC1234',
            '--deployed-by' => 'ci',
        ])->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://lab.test/api/v1/releases'
            && $r['version'] === 'v2.0.0'
            && $r['commit_sha'] === 'abc1234'
            && $r['deployed_by'] === 'ci'
            && isset($r['deployed_at']));
    }

    public function test_release_command_rejects_non_hex_commit(): void
    {
        Http::fake();

        $this->artisan('laboratory:release', ['version' => 'v2', '--commit' => 'not-a-sha'])->assertFailed();

        Http::assertNothingSent();
    }
}
