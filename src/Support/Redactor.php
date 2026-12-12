<?php

namespace Laboratory\Monitoring\Support;

/**
 * Client-side scrubbing of sensitive values before an event leaves the process.
 */
final class Redactor
{
    public const MASK = '[REDACTED]';

    /** @var list<string> */
    private array $fragments;

    /** @param  iterable<string>  $keys */
    public function __construct(iterable $keys)
    {
        $fragments = [];
        foreach ($keys as $key) {
            $normalised = self::normalise((string) $key);
            if ($normalised !== '') {
                $fragments[] = $normalised;
            }
        }

        $this->fragments = array_values(array_unique($fragments));
    }

    public function isSensitiveKey(string|int $key): bool
    {
        if (is_int($key)) {
            return false;
        }

        $normalised = self::normalise($key);

        foreach ($this->fragments as $fragment) {
            if (str_contains($normalised, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recursively mask values of sensitive keys and scrub secrets out of strings.
     */
    public function redact(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->scrubString($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = $this->isSensitiveKey($key) && $item !== null && $item !== ''
                ? self::MASK
                : $this->redact($item);
        }

        return $out;
    }

    /**
     * Remove credentials that commonly leak into free text (messages, URLs, SQL errors).
     */
    public function scrubString(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        $patterns = [
            // Authorization: Bearer xxx / Basic xxx
            '/\b(Bearer|Basic)\s+[A-Za-z0-9\-._~+\/]+=*/i' => '$1 '.self::MASK,
            // LABORATORY-style tokens and common vendor secret prefixes
            '/\b(lab_(?:live|test)_|sk_(?:live|test)_|pk_(?:live|test)_|ghp_|gho_|xox[abpr]-)[A-Za-z0-9_\-]+/' => '$1'.self::MASK,
            // key=value / key: value pairs (query strings, DSNs, log lines)
            '/\b([A-Za-z0-9_\-]*(?:password|passwd|secret|token|api[_\-]?key|access[_\-]?key|authorization)[A-Za-z0-9_\-]*)(\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s&,;"\']+)/i' => '$1$2'.self::MASK,
            // user:password@host in URLs / DSNs
            '/(\b[a-z][a-z0-9+\-.]*:\/\/[^:\/\s@]+:)[^@\s\/]+@/i' => '$1'.self::MASK.'@',
        ];

        return (string) (preg_replace(array_keys($patterns), array_values($patterns), $value) ?? $value);
    }

    private static function normalise(string $key): string
    {
        return strtolower(str_replace(['-', '_', ' ', '.'], '', $key));
    }
}
