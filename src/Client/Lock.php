<?php

declare(strict_types=1);

namespace AuthSign\Client;

/**
 * A mutual-exclusion lock used to collapse a token refresh into a single
 * request when several workers notice the token is stale at once (single-flight).
 *
 * acquire() returns false if the lock could not be taken within $timeoutSeconds;
 * callers then proceed without the lock (and may do a redundant refresh), never block forever.
 */
interface Lock
{
    public function acquire(string $key, int $timeoutSeconds): bool;

    public function release(string $key): void;
}
