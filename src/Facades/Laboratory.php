<?php

namespace Laboratory\Monitoring\Facades;

use Illuminate\Support\Facades\Facade;
use Laboratory\Monitoring\Monitor;

/**
 * @method static string|null captureException(\Throwable $exception, array $context = [], array $tags = [], ?string $severity = null)
 * @method static string|null captureMessage(string $message, string $severity = 'info', array $context = [], array $tags = [], string $type = 'message')
 * @method static void addBreadcrumb(string $category, string $message, string $level = 'info', array $data = [])
 * @method static void setUser(string|int|null $id, ?string $segment = null)
 * @method static void setTag(string $key, mixed $value)
 * @method static void setContext(string $key, mixed $value)
 * @method static void setRequestId(?string $requestId)
 * @method static string|null requestId()
 * @method static int flush()
 * @method static \Illuminate\Http\Client\Response|null heartbeat(string $status, array $checks = [])
 * @method static \Illuminate\Http\Client\Response|null registerRelease(string $version, ?string $commitSha = null, ?string $deployedAt = null, ?string $deployedBy = null)
 * @method static bool isEnabled()
 *
 * @see Monitor
 */
class Laboratory extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Monitor::class;
    }
}
