<?php

namespace Laboratory\Monitoring\Support;

/**
 * Bounded in-memory event buffer. When full, new events are dropped (never blocks).
 */
final class EventBuffer
{
    /** @var list<array<string, mixed>> */
    private array $events = [];

    private int $dropped = 0;

    public function __construct(private readonly int $capacity) {}

    /** @param  array<string, mixed>  $event */
    public function push(array $event): bool
    {
        if (count($this->events) >= max(1, $this->capacity)) {
            $this->dropped++;

            return false;
        }

        $this->events[] = $event;

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function drain(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    public function count(): int
    {
        return count($this->events);
    }

    public function isEmpty(): bool
    {
        return $this->events === [];
    }

    public function dropped(): int
    {
        return $this->dropped;
    }

    public function capacity(): int
    {
        return $this->capacity;
    }
}
