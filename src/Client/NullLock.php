<?php

declare(strict_types=1);

namespace AuthSign\Client;

/**
 * A no-op lock: every acquire succeeds. Safe default for a single-process setup;
 * replace with a cache-backed lock to get true single-flight across workers.
 */
final class NullLock implements Lock
{
    public function acquire(string $key, int $timeoutSeconds): bool
    {
        return true;
    }

    public function release(string $key): void
    {
    }
}
