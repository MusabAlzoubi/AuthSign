<?php

declare(strict_types=1);

namespace common\components;

use AuthSign\Support\ClientIp;

/**
 * Environment configuration. Every setting is an environment variable: the names
 * the former legacy front controllers (public/, removed) used, plus a few AUTH_SERVER_* /
 * AUTH_REDIS_* ones for this server. The full table is in Web_Code/AuthSign/README.md.
 *
 * Integers keep the legacy semantics `(int) (getenv(X) ?: default)`: an unset,
 * empty or "0" value means the default.
 */
final class Env
{
    public static function get(string $name, ?string $default = null): ?string
    {
        $value = getenv($name);

        return ($value === false || $value === '') ? $default : $value;
    }

    public static function int(string $name, int $default): int
    {
        return (int) (getenv($name) ?: $default);
    }

    public static function flag(string $name): bool
    {
        return in_array(strtolower((string) getenv($name)), ['1', 'true', 'yes', 'on'], true);
    }

    /** @return string[] a comma-separated list, trimmed, empties dropped */
    public static function csv(string $name): array
    {
        return ClientIp::parseList((string) getenv($name));
    }

    /** URL path prefix of the dashboard ('' = at the root), like the legacy AUTH_ADMIN_BASE. */
    public static function adminBase(): string
    {
        $base = rtrim((string) self::get('AUTH_ADMIN_BASE', ''), '/');
        if ($base !== '' && preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $base) !== 1) {
            throw new \RuntimeException('AUTH_ADMIN_BASE must be a path such as /authsign-admin.');
        }

        return $base;
    }

    public static function redisEnabled(): bool
    {
        return self::get('AUTH_REDIS_HOST') !== null;
    }

    /**
     * Yii Request trusted-proxy settings from AUTH_TRUSTED_PROXIES: only those hosts
     * may set X-Forwarded-For (client IP) and X-Forwarded-Proto (https detection).
     * Nothing else (X-Forwarded-Host, Forwarded, …) is trusted from anyone.
     *
     * @return array<string,string[]>
     */
    public static function trustedHosts(): array
    {
        $hosts = [];
        foreach (self::csv('AUTH_TRUSTED_PROXIES') as $range) {
            $hosts[$range] = ['X-Forwarded-For', 'X-Forwarded-Proto'];
        }

        return $hosts;
    }
}
