# Laboratory Monitoring for Laravel

Client SDK that reports exceptions, failed jobs, failed scheduled tasks, heartbeats and
releases from a Laravel 8 to 13 application to a Laboratory server.

The SDK is built so it never breaks the host application: every hook is wrapped in
`try/catch`, network calls use short timeouts, and events are buffered in memory and sent
after the response has been delivered.

## Installation

Requires PHP 8.1 or newer and Laravel 8.83+, 9.1+, 10, 11, 12 or 13. Guzzle 7 and 8 both work.

The package is not on Packagist, so tell Composer where the repository is first. Until a
version is tagged, install the `main` branch:

```bash
composer config repositories.laboratory vcs https://github.com/ubpon/laraboratory-laravel.git
composer require laboratory/laravel-monitoring:dev-main
php artisan vendor:publish --tag=laboratory-config   # optional
```

The service provider and the `Laboratory` facade are auto-discovered.

## Configuration

```dotenv
LABORATORY_ENDPOINT=https://laboratory.example.com
LABORATORY_PROJECT_KEY=lab_live_xxxxxxxxxxxx
LABORATORY_ENVIRONMENT=production   # optional; must match the key's environment if set
LABORATORY_RELEASE=v1.4.2           # optional
LABORATORY_ENABLED=true
```

The SDK only does anything when it is enabled **and** both `LABORATORY_ENDPOINT` and
`LABORATORY_PROJECT_KEY` are set. Other options (see `config/laboratory.php`):

| Env / key | Default | Purpose |
|---|---|---|
| `LABORATORY_TIMEOUT` | `2` | HTTP timeout in seconds |
| `LABORATORY_CONNECT_TIMEOUT` | `1` | Connect timeout in seconds |
| `LABORATORY_MAX_BUFFER` | `100` | Max events held in memory; extra events are dropped |
| `LABORATORY_PROJECT` | `null` | Project slug; must match the key if set |
| `retry.times` / `retry.backoff_ms` | `2` / `100` | Retries on 429/5xx/connection errors, with exponential backoff |
| `retry.max_retry_after` | `2` | A longer `Retry-After` pauses sending instead of blocking |
| `max_breadcrumbs` | `50` | Size of the breadcrumb ring buffer |
| `breadcrumbs.*` | logs, jobs, requests on; queries off | Breadcrumb sources |
| `limits.*` | 4000 chars / 100 frames | Payload limits applied on the client |
| `redact` | password, token, secret, ... | Key fragments whose values are masked |
| `ignore_exceptions` | `[]` | Exception classes never reported |
| `report_exceptions`, `report_failed_jobs`, `report_failed_scheduled_tasks` | `true` | Integration toggles |
| `correlation_middleware`, `correlation_header` | `true`, `X-Correlation-ID` | Request correlation |
| `send_user_id` | `true` | Attach the authenticated user id (only from an already-resolved guard) |

Turn the SDK off in tests by adding this to your application's `phpunit.xml`:

```xml
<env name="LABORATORY_ENABLED" value="false"/>
```

## What is captured automatically

- **Exceptions**: a `reportable()` callback on the exception handler, so `dontReport`,
  `$dontReport` and `report()` rules all apply. An exception that defines its own
  `report()` method returning anything other than `false` bypasses reportable callbacks,
  as it does everywhere in Laravel. Call `Laboratory::captureException($e)` yourself in
  that case.
- **Failed queue jobs** (`JobFailed`): job name, queue, connection and attempts. The same
  exception is not reported a second time through the handler.
- **Failed scheduled tasks** (`ScheduledTaskFailed`): command and expression.
- **Breadcrumbs**: log messages (level `info` and above), the
  start of each queue job, the incoming request, and optionally SQL queries (without bindings).
- **Correlation**: the `laboratory.correlate` middleware is prepended to the HTTP kernel.
  It reads `X-Correlation-ID` or `X-Request-ID`, or generates a UUID. It then adds the ID
  to the log context, to the events and to the response header.

## Manual API

```php
use Laboratory\Monitoring\Facades\Laboratory;

Laboratory::captureException($e, context: ['order_id' => 42], tags: ['feature' => 'checkout']);
Laboratory::captureMessage('Payment provider slow', 'warning');
Laboratory::addBreadcrumb('payment', 'Charging card', 'info', ['amount' => 1000]);
Laboratory::setUser($user->id);
Laboratory::setTag('tenant', 'acme');
Laboratory::setContext('cart', ['items' => 3]);
Laboratory::flush(); // normally automatic
```

## Commands

```bash
php artisan laboratory:heartbeat                     # database, cache, queue checks
php artisan laboratory:heartbeat --checks=database,cache --dry-run
php artisan laboratory:release v1.4.2 --commit=abc1234 --deployed-by=ci
```

Schedule the heartbeat, for example in `routes/console.php`:

```php
Schedule::command('laboratory:heartbeat')->everyMinute()->runInBackground();
```

The heartbeat status is `unhealthy` if the database check fails or if every check fails.
It is `degraded` if only some checks fail. The release command reads the commit from
`.git/HEAD` when `--commit` is not given.

## Reliability

- Events are queued in a bounded in-memory buffer. It is flushed when the app terminates
  (after the response is sent), between queue jobs, after each console command, and in
  a shutdown function. When the buffer is full, new events are dropped and counted.
- A single event is sent to `POST /api/v1/events` with `Idempotency-Key` set to the event
  ID. Two or more events are sent to `POST /api/v1/events/batch` in chunks of 100.
- Each request is retried at most 2 times with backoff, honouring `Retry-After` up to
  `max_retry_after` seconds. A longer `Retry-After` pauses sending, and the pause is kept
  in the cache. 422 responses are never retried.
- A recursion guard stops the SDK from reporting its own failures. SDK errors are
  swallowed and never thrown into the application.

## Privacy

Context, request data and breadcrumb data are redacted before they leave the process.
Values are masked when the key contains a configured fragment (password, token,
authorization, cookie, ...). Messages are also scrubbed: bearer and basic credentials,
`lab_live_` keys, `key=value` secrets and URL credentials are removed. Stack frames never
include function arguments.

## Testing the package

```bash
composer install
vendor/bin/phpunit
```

## Limitations

- Performance and transaction events are not implemented; the server has no endpoint for
  them yet.
- Long-running workers (Octane, queue workers) rely on the scope being reset per request
  and per job. Octane has not been tested specifically.
