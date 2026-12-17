<?php

declare(strict_types=1);

namespace AuthSign\Client\Cache;

/**
 * A tiny key/value cache with per-entry TTL. Backed by Yii cache (FileCache or
 * APCu today, Redis later) through an adapter, or by ArrayCache in tests.
 */
interface Cache
{
    /** @return mixed|null the stored value, or null when absent/expired. */
    public function get(string $key);

    public function set(string $key, $value, int $ttlSeconds): void;

    public function delete(string $key): void;
}
