<?php

namespace Laboratory\Monitoring\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laboratory\Monitoring\Monitor;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Propagates (or creates) a correlation id for the request, attaches it to
 * reported events and log context, and echoes it on the response.
 */
class CorrelateRequest
{
    public function __construct(private readonly Monitor $monitor) {}

    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) config('laboratory.correlation_header', 'X-Correlation-ID');
        $id = $this->resolveId($request, $header);

        try {
            $this->monitor->setRequestContext($request->getMethod(), '/'.ltrim($request->path(), '/'), $id);
            $request->attributes->set('request_id', $id);

            if (config('laboratory.breadcrumbs.requests', true)) {
                $this->monitor->addBreadcrumb('http', $request->getMethod().' /'.ltrim($request->path(), '/'));
            }

            $log = Log::getFacadeRoot();
            if (method_exists($log, 'shareContext')) {
                $log->shareContext(['request_id' => $id]);
            } else {
                // Laravel 8: only the default channel can carry context.
                $log->withContext(['request_id' => $id]);
            }
        } catch (Throwable) {
            // never break the request
        }

        $response = $next($request);

        try {
            if (! $response->headers->has($header)) {
                $response->headers->set($header, $id);
            }
        } catch (Throwable) {
            // ignore
        }

        return $response;
    }

    private function resolveId(Request $request, string $header): string
    {
        foreach ([$header, 'X-Correlation-ID', 'X-Request-ID'] as $name) {
            $value = (string) $request->headers->get($name, '');
            if ($value !== '' && preg_match('/^[A-Za-z0-9._:\-]{1,128}$/', $value) === 1) {
                return $value;
            }
        }

        return (string) Str::uuid();
    }
}
