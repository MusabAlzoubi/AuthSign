<?php

declare(strict_types=1);

namespace AuthSign\Yii\Cache;

use AuthSign\Client\Cache\Cache;
use yii\caching\CacheInterface as YiiCacheInterface;

/**
 * Adapts a Yii cache component (FileCache, ApcuCache, RedisCache, …) to the
 * package's Cache interface, so the client and guard use whatever the app has.
 */
final class YiiCacheAdapter implements Cache
{
    private YiiCacheInterface $cache;

    public function __construct(YiiCacheInterface $cache)
    {
        $this->cache = $cache;
    }

    public function get(string $key)
    {
        $value = $this->cache->get($key);

        return $value === false ? null : $value;
    }

    public function set(string $key, $value, int $ttlSeconds): void
    {
        $this->cache->set($key, $value, $ttlSeconds);
    }

    public function delete(string $key): void
    {
        $this->cache->delete($key);
    }
}
