<?php

declare(strict_types=1);

namespace AuthSign\Support;

/**
 * A clock pinned to a fixed instant, for tests.
 */
final class FixedClock implements Clock
{
    private int $time;

    public function __construct(int $time)
    {
        $this->time = $time;
    }

    public function now(): int
    {
        return $this->time;
    }

    public function set(int $time): void
    {
        $this->time = $time;
    }

    public function advance(int $seconds): void
    {
        $this->time += $seconds;
    }
}
