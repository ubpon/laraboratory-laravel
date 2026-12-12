<?php

namespace Laboratory\Monitoring\Support;

/**
 * Ring buffer of the most recent breadcrumbs (oldest are evicted first).
 */
final class Breadcrumbs
{
    /** @var list<array<string, mixed>> */
    private array $items = [];

    public function __construct(private readonly int $max) {}

    /** @param  array<string, mixed>  $data */
    public function add(string $category, string $message, string $level = 'info', array $data = []): void
    {
        if ($this->max <= 0) {
            return;
        }

        $crumb = [
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'category' => mb_substr($category, 0, 100),
            'level' => $level,
            'message' => mb_substr($message, 0, 500),
        ];

        if ($data !== []) {
            $crumb['data'] = $data;
        }

        $this->items[] = $crumb;

        if (count($this->items) > $this->max) {
            $this->items = array_slice($this->items, -$this->max);
        }
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->items;
    }

    public function clear(): void
    {
        $this->items = [];
    }
}
