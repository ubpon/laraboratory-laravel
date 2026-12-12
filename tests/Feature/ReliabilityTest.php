<?php

namespace Laboratory\Monitoring\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laboratory\Monitoring\Monitor;
use Laboratory\Monitoring\Tests\TestCase;
use RuntimeException;

class ReliabilityTest extends TestCase
{
    public function test_retries_transient_failures_at_most_twice(): void
    {
        Http::fake(['lab.test/*' => Http::response(['success' => false], 500)]);

        report(new RuntimeException('x'));
        $this->assertSame(0, $this->app->make(Monitor::class)->flush());

        Http::assertSentCount(3);
        if (class_exists(Sleep::class)) {
            Sleep::assertSleptTimes(2);
        }
    }

    public function test_sub_second_timeouts_are_not_truncated(): void
    {
        config(['laboratory.timeout' => 0.5, 'laboratory.connect_timeout' => 0.25]);
        $sent = [];
        Http::fake(function ($request, $options) use (&$sent) {
            $sent = $options;

            return Http::response([], 202);
        });

        report(new RuntimeException('x'));
        $this->assertSame(1, $this->app->make(Monitor::class)->flush());

        // An integer cast would turn 0.5 into 0, which Guzzle reads as "wait forever".
        $this->assertSame(0.5, $sent['timeout']);
        $this->assertSame(0.25, $sent['connect_timeout']);
    }

    public function test_recovers_after_transient_failure(): void
    {
        Http::fakeSequence('lab.test/*')
            ->push([], 502)
            ->push(['success' => true], 202);

        report(new RuntimeException('x'));

        $this->assertSame(1, $this->app->make(Monitor::class)->flush());
        Http::assertSentCount(2);
    }

    public function test_does_not_retry_validation_errors(): void
    {
        Http::fake(['lab.test/*' => Http::response(['success' => false], 422)]);

        report(new RuntimeException('x'));
        $this->app->make(Monitor::class)->flush();

        Http::assertSentCount(1);
    }

    public function test_short_retry_after_is_honoured(): void
    {
        Http::fakeSequence('lab.test/*')
            ->push([], 429, ['Retry-After' => '1'])
            ->push([], 202);

        report(new RuntimeException('x'));
        $this->assertSame(1, $this->app->make(Monitor::class)->flush());

        if (class_exists(Sleep::class)) {
            Sleep::assertSlept(fn ($duration) => (int) $duration->totalMicroseconds === 1_000_000);
        }
    }

    public function test_long_retry_after_pauses_delivery(): void
    {
        Http::fake(['lab.test/*' => Http::response([], 503, ['Retry-After' => '30'])]);
        $monitor = $this->app->make(Monitor::class);

        report(new RuntimeException('first'));
        $monitor->flush();
        Http::assertSentCount(1);

        report(new RuntimeException('second'));
        $monitor->flush();

        Http::assertSentCount(1);
        $this->assertTrue($monitor->transport()->isPaused());
    }

    public function test_connection_failures_never_throw_into_the_app(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));

        report(new RuntimeException('x'));
        $this->app->terminate();

        Http::assertSentCount(0);
        $this->assertSame(0, $this->app->make(Monitor::class)->bufferedCount());
    }

    public function test_unexpected_client_errors_never_throw(): void
    {
        // preventStrayRequests() is active and nothing is faked: the client throws.
        report(new RuntimeException('x'));
        $this->assertSame(0, $this->app->make(Monitor::class)->flush());
    }

    public function test_recursion_guard_ignores_reports_during_delivery(): void
    {
        Http::fake(function () {
            report(new RuntimeException('reported while sending'));

            return Http::response([], 202);
        });

        report(new RuntimeException('original'));
        $monitor = $this->app->make(Monitor::class);
        $monitor->flush();

        Http::assertSentCount(1);
        $this->assertSame(0, $monitor->bufferedCount());
    }

    public function test_message_size_is_limited(): void
    {
        Http::fake(['lab.test/*' => Http::response([], 202)]);

        app(Monitor::class)->captureMessage(str_repeat('a', 9000), 'warning');
        app(Monitor::class)->flush();

        Http::assertSent(fn ($r) => mb_strlen($r['message']) === 4000 && $r['severity'] === 'warning' && $r['event_type'] === 'message');
    }
}
