<?php

namespace Laboratory\Monitoring\Support;

use Closure;
use JsonSerializable;
use Stringable;
use Throwable;

/**
 * Enforces payload size limits so a single event can never be unbounded.
 */
final class PayloadLimiter
{
    public function __construct(
        private readonly int $messageLength = 4000,
        private readonly int $stackFrames = 100,
        private readonly int $stringLength = 1000,
        private readonly int $depth = 5,
        private readonly int $items = 100,
        private readonly int $payloadBytes = 131072,
        private readonly int $maxBreadcrumbs = 100,
    ) {}

    /** @param  array<string, mixed>  $config */
    public static function fromConfig(array $config, int $maxBreadcrumbs): self
    {
        return new self(
            messageLength: (int) ($config['message_length'] ?? 4000),
            stackFrames: (int) ($config['stack_frames'] ?? 100),
            stringLength: (int) ($config['string_length'] ?? 1000),
            depth: (int) ($config['context_depth'] ?? 5),
            items: (int) ($config['context_items'] ?? 100),
            payloadBytes: (int) ($config['payload_bytes'] ?? 131072),
            maxBreadcrumbs: min(100, max(0, $maxBreadcrumbs)),
        );
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public function limit(array $event): array
    {
        if (isset($event['message']) && is_string($event['message'])) {
            $event['message'] = $this->cut($event['message'], $this->messageLength);
        }

        if (isset($event['exception']) && is_array($event['exception'])) {
            $exception = $event['exception'];
            if (isset($exception['message']) && is_string($exception['message'])) {
                $exception['message'] = $this->cut($exception['message'], $this->messageLength);
            }
            if (isset($exception['class']) && is_string($exception['class'])) {
                $exception['class'] = $this->cut($exception['class'], 255);
            }
            if (isset($exception['file']) && is_string($exception['file'])) {
                $exception['file'] = $this->cut($exception['file'], 1000);
            }
            if (isset($exception['stack_trace'])) {
                $exception['stack_trace'] = $this->limitStack($exception['stack_trace']);
            }
            $event['exception'] = $exception;
        }

        foreach (['context', 'tags', 'user', 'request'] as $key) {
            if (isset($event[$key])) {
                $event[$key] = $this->normalise($event[$key], 0);
            }
        }

        if (isset($event['breadcrumbs']) && is_array($event['breadcrumbs'])) {
            $event['breadcrumbs'] = $this->normalise(
                array_slice(array_values($event['breadcrumbs']), -$this->maxBreadcrumbs),
                0,
            );
        }

        return $this->fitSize($event);
    }

    /**
     * Normalise arbitrary values into JSON-safe, bounded structures.
     */
    public function normalise(mixed $value, int $level): mixed
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return is_finite($value) ? $value : (string) $value;
        }

        if (is_string($value)) {
            return $this->cut($value, $this->stringLength);
        }

        if ($level >= $this->depth) {
            return is_array($value) ? '[array]' : '[object '.get_debug_type($value).']';
        }

        if (is_array($value)) {
            $out = [];
            $i = 0;
            foreach ($value as $k => $v) {
                if (++$i > $this->items) {
                    $out['…'] = '['.(count($value) - $this->items).' more]';
                    break;
                }
                $out[is_int($k) ? $k : $this->cut((string) $k, 200)] = $this->normalise($v, $level + 1);
            }

            return $out;
        }

        if ($value instanceof Closure) {
            return '[closure]';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if ($value instanceof \UnitEnum) {
            return $value instanceof \BackedEnum ? $value->value : $value->name;
        }

        if (is_object($value)) {
            try {
                if ($value instanceof JsonSerializable) {
                    return $this->normalise($value->jsonSerialize(), $level + 1);
                }
                if (method_exists($value, 'toArray')) {
                    $array = $value->toArray();
                    if (is_array($array)) {
                        return $this->normalise($array, $level + 1);
                    }
                }
                if ($value instanceof Stringable) {
                    return $this->cut((string) $value, $this->stringLength);
                }
            } catch (Throwable) {
                // fall through
            }

            return '[object '.$value::class.']';
        }

        return '['.get_debug_type($value).']';
    }

    private function limitStack(mixed $stack): mixed
    {
        if (is_string($stack)) {
            $lines = preg_split('/\R/', $stack) ?: [];

            return implode("\n", array_slice($lines, 0, $this->stackFrames));
        }

        if (! is_array($stack)) {
            return null;
        }

        $frames = [];
        foreach (array_slice(array_values($stack), 0, $this->stackFrames) as $frame) {
            if (! is_array($frame)) {
                continue;
            }
            $frames[] = array_filter([
                'file' => isset($frame['file']) ? $this->cut((string) $frame['file'], 1000) : null,
                'line' => isset($frame['line']) ? (int) $frame['line'] : null,
                'function' => isset($frame['function']) ? $this->cut((string) $frame['function'], 255) : null,
                'class' => isset($frame['class']) ? $this->cut((string) $frame['class'], 255) : null,
            ], static fn ($v) => $v !== null);
        }

        return $frames;
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function fitSize(array $event): array
    {
        $steps = [
            static function (array $e): array { unset($e['breadcrumbs']); return $e; },
            static function (array $e): array { $e['context'] = ['_truncated' => true]; return $e; },
            function (array $e): array {
                if (isset($e['exception']['stack_trace'])) {
                    $e['exception']['stack_trace'] = is_array($e['exception']['stack_trace'])
                        ? array_slice($e['exception']['stack_trace'], 0, 20)
                        : $this->cut((string) $e['exception']['stack_trace'], 8000);
                }

                return $e;
            },
            function (array $e): array {
                unset($e['tags'], $e['user']);
                if (isset($e['message'])) {
                    $e['message'] = $this->cut((string) $e['message'], 1000);
                }
                if (isset($e['exception']['message'])) {
                    $e['exception']['message'] = $this->cut((string) $e['exception']['message'], 1000);
                }

                return $e;
            },
        ];

        foreach ($steps as $step) {
            if ($this->size($event) <= $this->payloadBytes) {
                return $event;
            }
            $event = $step($event);
        }

        return $event;
    }

    /** @param  array<string, mixed>  $event */
    private function size(array $event): int
    {
        $json = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $json === false ? PHP_INT_MAX : strlen($json);
    }

    private function cut(string $value, int $length): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }

        return mb_strlen($value) > $length ? mb_substr($value, 0, max(0, $length - 1)).'…' : $value;
    }
}
