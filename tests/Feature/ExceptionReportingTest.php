<?php

namespace Laboratory\Monitoring\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laboratory\Monitoring\Monitor;
use Laboratory\Monitoring\Tests\TestCase;
use RuntimeException;

class ExceptionReportingTest extends TestCase
{
    public function test_report_buffers_and_flushes_on_terminate(): void
    {
        Http::fake(['lab.test/*' => Http::response(['success' => true, 'data' => ['accepted' => true]], 202)]);

        report(new RuntimeException('Order failed password=hunter2'));

        Http::assertNothingSent();
        $this->assertSame(1, $this->app->make(Monitor::class)->bufferedCount());

        $this->app->terminate();

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->url() === 'https://lab.test/api/v1/events'
                && $request->hasHeader('Authorization', 'Bearer lab_live_testtoken123')
                && $request->hasHeader('Idempotency-Key', $body['event_id'])
                && $body['event_type'] === 'exception'
                && $body['severity'] === 'error'
                && $body['environment'] === 'testing'
                && $body['release'] === 'v1.0.0'
                && $body['exception']['class'] === RuntimeException::class
                && ! str_contains($body['exception']['message'], 'hunter2')
                && is_array($body['exception']['stack_trace']);
        });
    }

    public function test_multiple_events_use_batch_endpoint(): void
    {
        Http::fake(['lab.test/*' => Http::response(['success' => true, 'data' => ['accepted' => 3]], 202)]);

        report(new RuntimeException('one'));
        report(new RuntimeException('two'));
        report(new RuntimeException('three'));

        $this->assertSame(3, $this->app->make(Monitor::class)->flush());

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://lab.test/api/v1/events/batch' && count($r['events']) === 3);
    }

    public function test_same_exception_is_reported_once(): void
    {
        Http::fake(['lab.test/*' => Http::response([], 202)]);
        $e = new RuntimeException('dup');

        report($e);
        $this->app->make(Monitor::class)->captureException($e);

        $this->assertSame(1, $this->app->make(Monitor::class)->bufferedCount());
    }

    public function test_context_is_redacted_and_request_is_correlated(): void
    {
        Http::fake(['lab.test/*' => Http::response([], 202)]);

        Route::post('/orders', function () {
            app(Monitor::class)->setContext('payload', ['password' => 'p', 'card_number' => '4111', 'item' => 'soap']);
            throw new RuntimeException('boom');
        });

        $response = $this->withHeader('X-Correlation-ID', 'req-123')->postJson('/orders');
        $response->assertStatus(500);
        $response->assertHeader('X-Correlation-ID', 'req-123');

        $this->app->terminate();

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $body['request']['request_id'] === 'req-123'
                && $body['request']['method'] === 'POST'
                && $body['request']['path'] === '/orders'
                && $body['context']['payload']['password'] === '[REDACTED]'
                && $body['context']['payload']['card_number'] === '[REDACTED]'
                && $body['context']['payload']['item'] === 'soap'
                && collect($body['breadcrumbs'])->contains('category', 'http');
        });
    }

    public function test_generates_correlation_id_when_absent(): void
    {
        Route::get('/ping', fn () => 'pong');

        $id = $this->get('/ping')->headers->get('X-Correlation-ID');

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $id);
    }

    public function test_disabled_sdk_sends_nothing(): void
    {
        config(['laboratory.enabled' => false]);
        $this->app->forgetInstance(Monitor::class);
        Http::fake();

        report(new RuntimeException('nope'));
        $this->app->terminate();

        Http::assertNothingSent();
    }

    public function test_buffer_full_drops_events(): void
    {
        config(['laboratory.max_buffer' => 2]);
        $this->app->forgetInstance(Monitor::class);
        $monitor = $this->app->make(Monitor::class);

        foreach (range(1, 5) as $i) {
            report(new RuntimeException("e{$i}"));
        }

        $this->assertSame(2, $monitor->bufferedCount());
        $this->assertSame(3, $monitor->droppedCount());
    }

    public function test_ignored_exceptions_are_not_sent(): void
    {
        config(['laboratory.ignore_exceptions' => [\InvalidArgumentException::class]]);
        $this->app->forgetInstance(Monitor::class);

        report(new \InvalidArgumentException('ignored'));

        $this->assertSame(0, $this->app->make(Monitor::class)->bufferedCount());
    }
}
