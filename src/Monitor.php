<?php

namespace Laboratory\Monitoring;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Laboratory\Monitoring\Support\Breadcrumbs;
use Laboratory\Monitoring\Support\EventBuffer;
use Laboratory\Monitoring\Support\PayloadLimiter;
use Laboratory\Monitoring\Support\Redactor;
use Laboratory\Monitoring\Transport\HttpTransport;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;
use WeakMap;

/**
 * The LABORATORY client. Every public method is safe to call from anywhere:
 * it never throws into the host application and never reports its own failures.
 */
class Monitor
{
    public const EVENT_TYPES = ['exception', 'error', 'message', 'log', 'frontend_error', 'unhandled_rejection', 'panic'];

    public const SEVERITIES = ['debug', 'info', 'warning', 'error', 'critical'];

    private readonly EventBuffer $buffer;

    private readonly Breadcrumbs $breadcrumbs;

    private readonly PayloadLimiter $limiter;

    /** Recursion guard: true while the SDK itself is capturing or delivering. */
    private bool $busy = false;

    /** @var WeakMap<Throwable, string> exceptions already captured in this process */
    private WeakMap $seen;

    private ?string $requestId = null;

    /** @var array{method?: string, path?: string} */
    private array $httpRequest = [];

    /** @var array<string, mixed> */
    private array $tags = [];

    /** @var array<string, mixed> */
    private array $context = [];

    /** @var array{id?: string|int|null, segment?: string|null} */
    private array $user = [];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly HttpTransport $transport,
        private readonly Redactor $redactor,
        private readonly ?Container $app = null,
    ) {
        $this->buffer = new EventBuffer(max(1, (int) ($config['max_buffer'] ?? 100)));
        $this->breadcrumbs = new Breadcrumbs(min(100, max(0, (int) ($config['max_breadcrumbs'] ?? 50))));
        $this->limiter = PayloadLimiter::fromConfig((array) ($config['limits'] ?? []), (int) ($config['max_breadcrumbs'] ?? 50));
        $this->seen = new WeakMap;
    }

    public function isEnabled(): bool
    {
        return (bool) ($this->config['enabled'] ?? false)
            && filled($this->config['endpoint'] ?? null)
            && filled($this->config['project_key'] ?? null);
    }

    /**
     * Capture a throwable. Returns the event id, or null when nothing was buffered.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $tags
     */
    public function captureException(Throwable $exception, array $context = [], array $tags = [], ?string $severity = null): ?string
    {
        if (! $this->isEnabled() || $this->busy) {
            return null;
        }

        $this->busy = true;

        try {
            if (isset($this->seen[$exception]) || $this->isIgnored($exception)) {
                return null;
            }

            $event = $this->baseEvent('exception', $severity ?? $this->severityFor($exception));
            $event['exception'] = $this->exceptionPayload($exception);

            $exceptionContext = $this->exceptionContext($exception);
            $event['context'] = array_merge($this->context, $exceptionContext, $context);
            $event['tags'] = array_merge($this->tags, $tags);

            $id = $this->buffer($event);
            if ($id !== null) {
                $this->seen[$exception] = $id;
            }

            return $id;
        } catch (Throwable) {
            return null;
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Capture a plain message (event_type "message" by default, or "log").
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $tags
     */
    public function captureMessage(string $message, string $severity = 'info', array $context = [], array $tags = [], string $type = 'message'): ?string
    {
        if (! $this->isEnabled() || $this->busy) {
            return null;
        }

        $this->busy = true;

        try {
            $event = $this->baseEvent(in_array($type, self::EVENT_TYPES, true) ? $type : 'message', $severity);
            $event['message'] = $message;
            $event['context'] = array_merge($this->context, $context);
            $event['tags'] = array_merge($this->tags, $tags);

            return $this->buffer($event);
        } catch (Throwable) {
            return null;
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Whether an exception was already captured (used to de-duplicate the
     * queue/scheduler listeners against the exception handler).
     */
    public function hasCaptured(Throwable $exception): bool
    {
        return isset($this->seen[$exception]);
    }

    /** @param  array<string, mixed>  $data */
    public function addBreadcrumb(string $category, string $message, string $level = 'info', array $data = []): void
    {
        if ($this->busy) {
            return;
        }

        try {
            $this->breadcrumbs->add($category, $this->redactor->scrubString($message), $level, $data);
        } catch (Throwable) {
            // never throw
        }
    }

    public function setRequestId(?string $requestId): void
    {
        $this->requestId = $requestId;
    }

    /**
     * Record the current HTTP request (called by the correlation middleware).
     */
    public function setRequestContext(string $method, string $path, ?string $requestId = null): void
    {
        $this->httpRequest = ['method' => mb_substr($method, 0, 10), 'path' => mb_substr($path, 0, 2000)];

        if ($requestId !== null) {
            $this->requestId = $requestId;
        }
    }

    public function requestId(): ?string
    {
        return $this->requestId;
    }

    public function setUser(string|int|null $id, ?string $segment = null): void
    {
        $this->user = array_filter(['id' => $id, 'segment' => $segment], static fn ($v) => $v !== null);
    }

    public function setTag(string $key, mixed $value): void
    {
        $this->tags[$key] = $value;
    }

    public function setContext(string $key, mixed $value): void
    {
        $this->context[$key] = $value;
    }

    /**
     * Clear per-request / per-job scope (breadcrumbs, tags, context, user, request id).
     */
    public function resetScope(): void
    {
        $this->breadcrumbs->clear();
        $this->tags = [];
        $this->context = [];
        $this->user = [];
        $this->requestId = null;
        $this->httpRequest = [];
    }

    /**
     * Deliver everything buffered. Safe to call at any time; never throws.
     */
    public function flush(): int
    {
        if ($this->busy || $this->buffer->isEmpty()) {
            return 0;
        }

        $this->busy = true;

        try {
            return $this->transport->sendEvents($this->buffer->drain());
        } catch (Throwable) {
            return 0;
        } finally {
            $this->busy = false;
        }
    }

    /**
     * @param  array<string, string>  $checks
     */
    public function heartbeat(string $status, array $checks = []): ?Response
    {
        if (! $this->isEnabled()) {
            return null;
        }

        return $this->guarded(fn () => $this->transport->heartbeat(array_filter([
            'project' => $this->config['project'] ?? null,
            'environment' => $this->config['environment'] ?? null,
            'release' => $this->config['release'] ?? null,
            'status' => $status,
            'checks' => $checks,
        ], static fn ($v) => $v !== null)));
    }

    public function registerRelease(string $version, ?string $commitSha = null, ?string $deployedAt = null, ?string $deployedBy = null): ?Response
    {
        if (! $this->isEnabled()) {
            return null;
        }

        return $this->guarded(fn () => $this->transport->release(array_filter([
            'project' => $this->config['project'] ?? null,
            'environment' => $this->config['environment'] ?? null,
            'version' => $version,
            'commit_sha' => $commitSha,
            'deployed_at' => $deployedAt ?? gmdate('Y-m-d\TH:i:s\Z'),
            'deployed_by' => $deployedBy,
        ], static fn ($v) => $v !== null && $v !== '')));
    }

    public function bufferedCount(): int
    {
        return $this->buffer->count();
    }

    public function droppedCount(): int
    {
        return $this->buffer->dropped();
    }

    /** @return list<array<string, mixed>> */
    public function breadcrumbs(): array
    {
        return $this->breadcrumbs->all();
    }

    public function transport(): HttpTransport
    {
        return $this->transport;
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|null
     */
    private function guarded(callable $callback): mixed
    {
        if ($this->busy) {
            return null;
        }

        $this->busy = true;

        try {
            return $callback();
        } catch (Throwable) {
            return null;
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Redact, limit and enqueue. Returns the event id or null when dropped.
     *
     * @param  array<string, mixed>  $event
     */
    private function buffer(array $event): ?string
    {
        $event['breadcrumbs'] = $this->breadcrumbs->all();

        if ($this->user !== []) {
            $event['user'] = $this->user;
        } elseif (($user = $this->currentUser()) !== null) {
            $event['user'] = $user;
        }

        $event = $this->limiter->limit($this->redact($event));
        $event = array_filter($event, static fn ($v) => $v !== null && $v !== []);

        return $this->buffer->push($event) ? $event['event_id'] : null;
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function redact(array $event): array
    {
        foreach (['context', 'tags', 'request', 'user', 'breadcrumbs'] as $key) {
            if (isset($event[$key])) {
                $event[$key] = $this->redactor->redact($this->limiter->normalise($event[$key], 0));
            }
        }

        if (isset($event['message']) && is_string($event['message'])) {
            $event['message'] = $this->redactor->scrubString($event['message']);
        }

        if (isset($event['exception']['message']) && is_string($event['exception']['message'])) {
            $event['exception']['message'] = $this->redactor->scrubString($event['exception']['message']);
        }

        return $event;
    }

    /** @return array<string, mixed> */
    private function baseEvent(string $type, string $severity): array
    {
        return array_filter([
            'event_id' => (string) Str::uuid(),
            'event_type' => $type,
            'severity' => in_array($severity, self::SEVERITIES, true) ? $severity : 'error',
            'project' => $this->config['project'] ?? null,
            'environment' => $this->config['environment'] ?? null,
            'release' => $this->config['release'] ?? null,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'request' => $this->requestPayload(),
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** @return array<string, mixed> */
    private function exceptionPayload(Throwable $e): array
    {
        $maxFrames = (int) ($this->config['limits']['stack_frames'] ?? 100);
        $frames = [];

        foreach ($e->getTrace() as $frame) {
            if (count($frames) >= $maxFrames) {
                break;
            }
            $frames[] = array_filter([
                'file' => isset($frame['file']) ? $this->relativePath($frame['file']) : null,
                'line' => $frame['line'] ?? null,
                'function' => $frame['function'] ?? null,
                'class' => $frame['class'] ?? null,
            ], static fn ($v) => $v !== null);
        }

        $message = $e->getMessage();

        return [
            'class' => $e::class,
            'message' => $message !== '' ? $message : $e::class,
            'file' => $this->relativePath($e->getFile()),
            'line' => $e->getLine(),
            'stack_trace' => $frames,
        ];
    }

    /** @return array<string, mixed> */
    private function exceptionContext(Throwable $e): array
    {
        $context = [];

        if (method_exists($e, 'context')) {
            try {
                $extra = $e->context();
                if (is_array($extra) && $extra !== []) {
                    $context['exception'] = $extra;
                }
            } catch (Throwable) {
                // ignore
            }
        }

        $previous = [];
        $current = $e->getPrevious();
        while ($current !== null && count($previous) < 3) {
            $previous[] = [
                'class' => $current::class,
                'message' => mb_substr($this->redactor->scrubString($current->getMessage()), 0, 1000),
                'file' => $this->relativePath($current->getFile()),
                'line' => $current->getLine(),
            ];
            $current = $current->getPrevious();
        }

        if ($previous !== []) {
            $context['previous'] = $previous;
        }

        return $context;
    }

    /** @return array<string, string>|null */
    private function requestPayload(): ?array
    {
        $payload = $this->httpRequest;

        try {
            if ($payload === [] && $this->app !== null && ! $this->runningInConsole() && $this->app->bound('request')) {
                $request = $this->app->make('request');
                $payload['method'] = $request->getMethod();
                $payload['path'] = '/'.ltrim($request->path(), '/');
            }
        } catch (Throwable) {
            // ignore
        }

        if ($this->requestId !== null) {
            $payload['request_id'] = $this->requestId;
        }

        return $payload === [] ? null : $payload;
    }

    /** @return array{id: string|int}|null */
    private function currentUser(): ?array
    {
        if (! ($this->config['send_user_id'] ?? true) || $this->app === null) {
            return null;
        }

        try {
            // Only look at an already-resolved guard: never trigger auth queries while reporting.
            if (! method_exists($this->app, 'resolved') || ! $this->app->resolved('auth')) {
                return null;
            }

            $guard = $this->app->make('auth')->guard();
            if (method_exists($guard, 'hasUser') && $guard->hasUser()) {
                $id = $guard->id();

                return $id !== null ? ['id' => is_int($id) ? $id : (string) $id] : null;
            }
        } catch (Throwable) {
            // ignore
        }

        return null;
    }

    private function severityFor(Throwable $e): string
    {
        return $e instanceof FatalError || $e instanceof \Error ? 'critical' : 'error';
    }

    private function isIgnored(Throwable $e): bool
    {
        foreach ((array) ($this->config['ignore_exceptions'] ?? []) as $class) {
            if (is_string($class) && $e instanceof $class) {
                return true;
            }
        }

        // Never report the SDK's own internals.
        return str_starts_with($e->getFile(), __DIR__.DIRECTORY_SEPARATOR);
    }

    private function relativePath(string $file): string
    {
        try {
            if ($this->app !== null && method_exists($this->app, 'basePath')) {
                $base = rtrim($this->app->basePath(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
                if (str_starts_with($file, $base)) {
                    return substr($file, strlen($base));
                }
            }
        } catch (Throwable) {
            // ignore
        }

        return $file;
    }

    private function runningInConsole(): bool
    {
        return $this->app !== null && method_exists($this->app, 'runningInConsole') && $this->app->runningInConsole();
    }
}
