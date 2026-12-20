<?php

declare(strict_types=1);

namespace common\tests\unit;

use AuthSign\Client\Cache\FileCache;
use AuthSign\Issuer\RateLimiter;
use common\components\RedisCounterCache;
use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;
use yii\redis\Connection;

final class RedisCounterCacheTest extends TestCase
{
    private static function connection(?int $port = null): Connection
    {
        return new Connection([
            'hostname' => (string) (TestEnv::redisHost() ?? '127.0.0.1'),
            'port' => $port ?? (int) (\common\components\Env::raw('AUTH_TEST_REDIS_PORT') ?: 6379),
            'connectionTimeout' => 1,
            'dataTimeout' => 1,
            'retries' => 0,
        ]);
    }

    private function needRedis(): void
    {
        if (TestEnv::redisHost() === null) {
            $this->markTestSkipped('AUTH_TEST_REDIS_HOST not set');
        }
    }

    public function testIncrementIsAtomicAndTheTtlRunsFromTheFirstHit(): void
    {
        $this->needRedis();
        $redis = self::connection();
        $prefix = 'authsign-unit-' . bin2hex(random_bytes(4)) . ':';
        $cache = new RedisCounterCache($redis, new FileCache(TestEnv::newDir('local')), $prefix);
        $this->assertSame(1, $cache->increment('k', 50));
        $this->assertSame(2, $cache->increment('k', 5000));
        $ttl = (int) $redis->executeCommand('TTL', [$prefix . 'k']);
        $this->assertTrue($ttl > 0 && $ttl <= 50, "TTL set once from the first hit, got {$ttl}");

        $cache->set('v', ['a' => 1], 30);
        $this->assertSame(['a' => 1], $cache->get('v'));
        $cache->delete('v');
        $this->assertNull($cache->get('v'));
        $redis->executeCommand('DEL', [$prefix . 'k']);
    }

    public function testConcurrentProcessesNeverOvercount(): void
    {
        $this->needRedis();
        $prefix = 'authsign-unit-' . bin2hex(random_bytes(4)) . ':';
        $script = TestEnv::tmp() . '/hammer.php';
        file_put_contents($script, '<?php
            require ' . var_export(TestEnv::root() . '/vendor/autoload.php', true) . ';
            require ' . var_export(TestEnv::root() . '/vendor/yiisoft/yii2/Yii.php', true) . ';
            $c = new common\components\RedisCounterCache(new yii\redis\Connection(["hostname" => getenv("H"), "port" => (int) getenv("P")]), new AuthSign\Client\Cache\FileCache(getenv("D")), getenv("X"));
            $l = new AuthSign\Issuer\RateLimiter($c, 100, 600, null, "t.");
            $ok = 0; for ($i = 0; $i < 40; $i++) { $ok += $l->hit("one-id") ? 1 : 0; } echo $ok;');
        $procs = [];
        for ($i = 0; $i < 8; $i++) {
            $procs[] = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w']], $pipes[$i], null, [
                'H' => (string) TestEnv::redisHost(), 'P' => (string) (\common\components\Env::raw('AUTH_TEST_REDIS_PORT') ?: 6379),
                'D' => TestEnv::newDir('local'), 'X' => $prefix, 'XDEBUG_MODE' => 'off',
            ]);
        }
        $allowed = 0;
        foreach ($procs as $i => $p) {
            $allowed += (int) stream_get_contents($pipes[$i][1]);
            proc_close($p);
        }
        $this->assertSame(100, $allowed, '8 processes × 40 hits, limit 100 → exactly 100 allowed');
    }

    public function testRedisDownFallsBackToLocalCountersAndRemembersTheOutage(): void
    {
        $calls = [];
        $local = new FileCache(TestEnv::newDir('local'));
        $cache = new RedisCounterCache(self::connection(1), $local, 'p:', 30, static function (string $class) use (&$calls): void {
            $calls[] = $class;
        });
        $limiter = new RateLimiter($cache, 2, 600, null, 't.');
        $this->assertTrue($limiter->hit('a'));
        $this->assertTrue($limiter->hit('a'));
        $this->assertFalse($limiter->hit('a'), 'still limited (per node) — degraded, not open');
        $this->assertTrue($cache->isDown());
        $this->assertCount(1, $calls, 'one connection attempt, then the outage is remembered');
        $cache->set('x', 5, 60);
        $this->assertSame(5, $cache->get('x'));
    }
}
