<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enable reporting
    |--------------------------------------------------------------------------
    |
    | Reporting is only active when this is true AND both an endpoint and a
    | project key are configured. Set LABORATORY_ENABLED=false in phpunit.xml
    | to keep test suites from talking to LABORATORY.
    |
    */

    'enabled' => (bool) env('LABORATORY_ENABLED', true),

    // Base URL of the LABORATORY installation, e.g. https://laboratory.example.com
    'endpoint' => env('LABORATORY_ENDPOINT'),

    // Project + environment scoped ingest token (lab_live_...).
    'project_key' => env('LABORATORY_PROJECT_KEY'),

    // Optional. When set they must match the credential or events are rejected.
    'project' => env('LABORATORY_PROJECT'),
    'environment' => env('LABORATORY_ENVIRONMENT'),

    'release' => env('LABORATORY_RELEASE'),

    /*
    |--------------------------------------------------------------------------
    | Transport
    |--------------------------------------------------------------------------
    */

    // Seconds. Keep these short: application availability must never depend on LABORATORY.
    'timeout' => (float) env('LABORATORY_TIMEOUT', 2),
    'connect_timeout' => (float) env('LABORATORY_CONNECT_TIMEOUT', 1),

    'retry' => [
        // Retries after the first attempt for 5xx / 429 / connection failures (capped at 2).
        'times' => 2,
        // Base exponential backoff in milliseconds (100ms, 200ms, ...).
        'backoff_ms' => 100,
        // A Retry-After longer than this (seconds) is not waited for: delivery is
        // paused for that long instead and the current events are dropped.
        'max_retry_after' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Buffering
    |--------------------------------------------------------------------------
    |
    | Events are held in a bounded in-memory buffer and delivered after the
    | response is sent (application terminating callback), after each queue job,
    | and at the end of console commands. Events beyond the limit are dropped.
    |
    */

    'max_buffer' => (int) env('LABORATORY_MAX_BUFFER', 100),

    'max_breadcrumbs' => 50,

    'breadcrumbs' => [
        'logs' => true,
        'log_level' => 'info',
        'queries' => false,
        'jobs' => true,
        'requests' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Payload limits
    |--------------------------------------------------------------------------
    */

    'limits' => [
        'message_length' => 4000,
        'stack_frames' => 100,
        'string_length' => 1000,
        'context_depth' => 5,
        'context_items' => 100,
        'payload_bytes' => 131072,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redaction
    |--------------------------------------------------------------------------
    |
    | Any context / tag / breadcrumb / request key whose normalised name
    | contains one of these fragments has its value replaced with [REDACTED]
    | before the event leaves the process.
    |
    */

    'redact' => [
        'password',
        'passwd',
        'secret',
        'token',
        'authorization',
        'cookie',
        'session',
        'api_key',
        'apikey',
        'access_key',
        'private_key',
        'credential',
        'card',
        'cvv',
        'cvc',
        'iban',
        'ssn',
    ],

    /*
    |--------------------------------------------------------------------------
    | Integrations
    |--------------------------------------------------------------------------
    */

    'report_exceptions' => true,
    'report_failed_jobs' => true,
    'report_failed_scheduled_tasks' => true,

    // Push the correlation middleware onto the global HTTP middleware stack.
    'correlation_middleware' => true,
    'correlation_header' => 'X-Correlation-ID',

    // Attach the authenticated user's id (never e-mail/name) to events.
    'send_user_id' => true,

    // Exception classes that are never sent (in addition to the handler's dontReport list).
    'ignore_exceptions' => [],

    // Cache store used to share Retry-After pauses across processes. null = default store, false = disabled.
    'cache_store' => null,

    'heartbeat' => [
        'checks' => ['database', 'cache', 'queue'],
    ],

];
