<?php

namespace Laboratory\Monitoring\Transport;

use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Short-timeout HTTP delivery with bounded retries. Never throws.
 */
class HttpTransport
{
    public const MAX_RETRIES = 2;

    public const MAX_BATCH = 100;

    private const PAUSE_KEY = 'laboratory-monitoring:paused-until';

    private float $pausedUntil = 0.0;

    /** Last transport-level error, for diagnostics (never contains secrets). */
    private ?string $lastError = null;

    /**
     * @param  Closure(): Factory  $http
     * @param  Closure(): (Cache|null)|null  $cache
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly Closure $http,
        private readonly array $config,
        private readonly ?Closure $cache = null,
    ) {}

    /**
     * Deliver events: a single event goes to /events, several go to /events/batch in chunks of 100.
     *
     * @param  list<array<string, mixed>>  $events
     * @return int Number of events the server acknowledged.
     */
    public function sendEvents(array $events): int
    {
        if ($events === []) {
            return 0;
        }

        if (count($events) === 1) {
            $event = $events[0];
            $response = $this->post('/api/v1/events', $event, [
                'Idempotency-Key' => (string) ($event['event_id'] ?? Str::uuid()),
            ]);

            return $response !== null && $response->status() === 202 ? 1 : 0;
        }

        $accepted = 0;
        foreach (array_chunk($events, self::MAX_BATCH) as $chunk) {
            $response = $this->post('/api/v1/events/batch', ['events' => $chunk]);
            if ($response === null) {
                if ($this->isPaused()) {
                    break;
                }

                continue;
            }

            if (in_array($response->status(), [202, 207], true)) {
                $accepted += (int) ($response->json('data.accepted') ?? ($response->status() === 202 ? count($chunk) : 0));
            }
        }

        return $accepted;
    }

    /** @param  array<string, mixed>  $body */
    public function heartbeat(array $body): ?Response
    {
        return $this->post('/api/v1/heartbeat', $body);
    }

    /** @param  array<string, mixed>  $body */
    public function release(array $body): ?Response
    {
        return $this->post('/api/v1/releases', $body);
    }

    /**
     * POST with retries on 5xx / 429 / connection failure. Returns the final
     * response (which may be a 4xx/5xx), or null when nothing usable came back.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public function post(string $path, array $body, array $headers = []): ?Response
    {
        $this->lastError = null;

        if ($this->isPaused()) {
            $this->lastError = 'delivery paused (Retry-After)';

            return null;
        }

        $retries = min(self::MAX_RETRIES, max(0, (int) ($this->config['retry']['times'] ?? self::MAX_RETRIES)));
        $backoffMs = max(0, (int) ($this->config['retry']['backoff_ms'] ?? 100));
        $maxRetryAfter = (float) ($this->config['retry']['max_retry_after'] ?? 2);
        $url = rtrim((string) $this->config['endpoint'], '/').$path;

        $response = null;

        for ($attempt = 0; $attempt <= $retries; $attempt++) {
            $wait = $backoffMs * (2 ** $attempt) / 1000;

            try {
                $response = ($this->http)()
                    ->withToken((string) $this->config['project_key'])
                    ->acceptJson()
                    ->asJson()
                    ->withHeaders($headers + ['User-Agent' => 'laboratory-laravel-monitoring/1.0'])
                    // Not timeout()/connectTimeout(): older Laravel versions truncate the former to
                    // whole seconds (0.5 becomes 0, "no limit") and Laravel 8 lacks the latter.
                    ->withOptions([
                        'timeout' => max(0.1, (float) ($this->config['timeout'] ?? 2)),
                        'connect_timeout' => max(0.1, (float) ($this->config['connect_timeout'] ?? 1)),
                    ])
                    ->post($url, $body);
            } catch (ConnectionException $e) {
                $response = null;
                $this->lastError = 'connection failed';
            } catch (Throwable $e) {
                // Misconfiguration, stray-request guards, etc. are not transient.
                $this->lastError = 'request failed: '.$e::class;

                return null;
            }

            if ($response !== null) {
                $status = $response->status();

                if ($status < 500 && $status !== 429) {
                    return $response;
                }

                $this->lastError = 'http '.$status;

                $retryAfter = $this->retryAfter($response);
                if ($retryAfter !== null) {
                    if ($retryAfter > $maxRetryAfter || $attempt === $retries) {
                        $this->pause($retryAfter);

                        return $response;
                    }
                    $wait = $retryAfter;
                }
            }

            if ($attempt < $retries && $wait > 0) {
                $this->sleep((int) ($wait * 1_000_000));
            }
        }

        return $response;
    }

    public function isPaused(): bool
    {
        $now = microtime(true);

        if ($this->pausedUntil > $now) {
            return true;
        }

        try {
            $until = (float) ($this->cache()?->get(self::PAUSE_KEY) ?? 0);
            if ($until > $now) {
                $this->pausedUntil = $until;

                return true;
            }
        } catch (Throwable) {
            // cache unavailable: in-memory pause only
        }

        return false;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    private function pause(float $seconds): void
    {
        $seconds = min($seconds, 3600);
        $this->pausedUntil = microtime(true) + $seconds;

        try {
            $this->cache()?->put(self::PAUSE_KEY, $this->pausedUntil, (int) ceil($seconds));
        } catch (Throwable) {
            // ignore
        }
    }

    private function sleep(int $microseconds): void
    {
        // Illuminate\Support\Sleep only exists in later Laravel 10 releases and up.
        if (class_exists(Sleep::class)) {
            Sleep::usleep($microseconds);

            return;
        }

        usleep($microseconds);
    }

    private function retryAfter(Response $response): ?float
    {
        $header = trim($response->header('Retry-After'));
        if ($header === '') {
            return null;
        }

        if (is_numeric($header)) {
            return max(0.0, (float) $header);
        }

        $time = strtotime($header);

        return $time === false ? null : max(0.0, (float) ($time - time()));
    }

    private function cache(): ?Cache
    {
        return $this->cache !== null ? ($this->cache)() : null;
    }
}
