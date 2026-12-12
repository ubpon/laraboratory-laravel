<?php

namespace Laboratory\Monitoring;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\ServiceProvider;
use Laboratory\Monitoring\Console\HeartbeatCommand;
use Laboratory\Monitoring\Console\ReleaseCommand;
use Laboratory\Monitoring\Http\Middleware\CorrelateRequest;
use Laboratory\Monitoring\Support\Redactor;
use Laboratory\Monitoring\Transport\HttpTransport;
use Throwable;

class MonitoringServiceProvider extends ServiceProvider
{
    private const LOG_LEVELS = ['debug' => 0, 'info' => 1, 'notice' => 2, 'warning' => 3, 'error' => 4, 'critical' => 5, 'alert' => 6, 'emergency' => 7];

    private static bool $shutdownRegistered = false;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/laboratory.php', 'laboratory');

        $this->app->singleton(Redactor::class, fn ($app) => new Redactor((array) $app['config']->get('laboratory.redact', [])));

        $this->app->singleton(HttpTransport::class, function ($app) {
            $config = (array) $app['config']->get('laboratory', []);

            return new HttpTransport(
                http: fn () => $app->make(HttpFactory::class),
                config: $config,
                cache: function () use ($app, $config) {
                    $store = $config['cache_store'] ?? null;
                    if ($store === false || ! $app->bound('cache')) {
                        return null;
                    }

                    return $app->make('cache')->store($store);
                },
            );
        });

        $this->app->singleton(Monitor::class, fn ($app) => new Monitor(
            (array) $app['config']->get('laboratory', []),
            $app->make(HttpTransport::class),
            $app->make(Redactor::class),
            $app,
        ));

        $this->app->alias(Monitor::class, 'laboratory');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/laboratory.php' => $this->app->configPath('laboratory.php'),
            ], 'laboratory-config');

            $this->commands([HeartbeatCommand::class, ReleaseCommand::class]);
        }

        try {
            $this->registerExceptionReporting();
            $this->registerMiddleware();
            $this->registerListeners();
            $this->registerFlushing();
        } catch (Throwable) {
            // The SDK must never break application boot.
        }
    }

    private function registerExceptionReporting(): void
    {
        if (! $this->app['config']->get('laboratory.report_exceptions', true)) {
            return;
        }

        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if (! method_exists($handler, 'reportable')) {
                return;
            }

            // Runs inside Laravel's report pipeline (after dontReport filtering).
            // Returning null lets the handler continue to the normal log channel.
            $handler->reportable(function (Throwable $e): void {
                try {
                    $this->app->make(Monitor::class)->captureException($e);
                } catch (Throwable) {
                    // never throw into the handler
                }
            });
        });
    }

    private function registerMiddleware(): void
    {
        if (! $this->app['config']->get('laboratory.correlation_middleware', true)) {
            return;
        }

        $this->app['router']->aliasMiddleware('laboratory.correlate', CorrelateRequest::class);

        $this->callAfterResolving(HttpKernel::class, function ($kernel) {
            if (method_exists($kernel, 'hasMiddleware') && $kernel->hasMiddleware(CorrelateRequest::class)) {
                return;
            }
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(CorrelateRequest::class);
            }
        });
    }

    private function registerListeners(): void
    {
        /** @var Dispatcher $events */
        $events = $this->app['events'];
        $config = $this->app['config'];

        if ($config->get('laboratory.report_failed_jobs', true)) {
            $events->listen(JobFailed::class, function (JobFailed $event) {
                $this->safely(function (Monitor $monitor) use ($event) {
                    $job = $event->job;
                    $monitor->captureException($event->exception, [
                        'job' => array_filter([
                            'name' => $job->resolveName(),
                            'queue' => $job->getQueue(),
                            'connection' => $event->connectionName,
                            'attempts' => $job->attempts(),
                            'id' => $job->getJobId(),
                        ], static fn ($v) => $v !== null && $v !== ''),
                    ], ['source' => 'queue']);
                });
            });
        }

        if ($config->get('laboratory.report_failed_scheduled_tasks', true)) {
            $events->listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event) {
                $this->safely(function (Monitor $monitor) use ($event) {
                    $task = $event->task;
                    $monitor->captureException($event->exception, [
                        'scheduled_task' => array_filter([
                            'command' => is_string($task->command ?? null) ? $task->command : null,
                            'description' => $task->description ?? null,
                            'expression' => $task->expression ?? null,
                        ], static fn ($v) => $v !== null && $v !== ''),
                    ], ['source' => 'scheduler']);
                    // Delivered immediately: the scheduler process may run for a while.
                    $monitor->flush();
                });
            });
        }

        if ($config->get('laboratory.breadcrumbs.logs', true)) {
            $minimum = self::LOG_LEVELS[(string) $config->get('laboratory.breadcrumbs.log_level', 'info')] ?? 1;
            $events->listen(MessageLogged::class, function (MessageLogged $event) use ($minimum) {
                if ((self::LOG_LEVELS[$event->level] ?? 0) < $minimum) {
                    return;
                }
                $this->safely(fn (Monitor $m) => $m->addBreadcrumb('log', (string) $event->message, self::crumbLevel($event->level)));
            });
        }

        if ($config->get('laboratory.breadcrumbs.queries', false)) {
            $events->listen(QueryExecuted::class, function (QueryExecuted $event) {
                // SQL only, never bindings.
                $this->safely(fn (Monitor $m) => $m->addBreadcrumb('query', $event->sql, 'info', [
                    'connection' => $event->connectionName,
                    'time_ms' => $event->time,
                ]));
            });
        }

        $events->listen(JobProcessing::class, function (JobProcessing $event) use ($config) {
            $this->safely(function (Monitor $monitor) use ($event, $config) {
                // Each job is its own scope in long-running workers.
                $monitor->resetScope();
                if ($config->get('laboratory.breadcrumbs.jobs', true)) {
                    $monitor->addBreadcrumb('queue', 'Processing '.$event->job->resolveName(), 'info', [
                        'queue' => $event->job->getQueue(),
                    ]);
                }
            });
        });
    }

    private function registerFlushing(): void
    {
        // HTTP: deliver after the response has been sent.
        $this->app->terminating(function () {
            $this->safely(function (Monitor $monitor) {
                $monitor->flush();
                $monitor->resetScope();
            });
        });

        // Long-running queue workers never terminate between jobs.
        $flush = fn () => $this->safely(fn (Monitor $m) => $m->flush());
        $this->app['events']->listen([Looping::class, WorkerStopping::class, CommandFinished::class], $flush);

        // Last resort for fatal errors reported during shutdown.
        if (! self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            $app = $this->app;
            register_shutdown_function(static function () use ($app) {
                try {
                    if ($app->resolved(Monitor::class)) {
                        $app->make(Monitor::class)->flush();
                    }
                } catch (Throwable) {
                    // ignore
                }
            });
        }
    }

    /** @param  callable(Monitor): mixed  $callback */
    private function safely(callable $callback): void
    {
        try {
            $callback($this->app->make(Monitor::class));
        } catch (Throwable) {
            // never throw into the host application
        }
    }

    private static function crumbLevel(string $level): string
    {
        return match ($level) {
            'debug' => 'debug',
            'info', 'notice' => 'info',
            'warning' => 'warning',
            'error' => 'error',
            default => 'critical',
        };
    }
}
