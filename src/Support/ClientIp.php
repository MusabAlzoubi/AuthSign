<?php

declare(strict_types=1);

namespace AuthSign\Support;

/**
 * Resolve the caller's IP for rate limiting behind load balancers (AS-08).
 *
 * X-Forwarded-For is only believed when REMOTE_ADDR is a configured trusted proxy;
 * then the chain is walked right to left and the first address that is NOT a
 * trusted proxy is the client (anything left of it is caller-controlled). With no
 * trusted proxies (the default) REMOTE_ADDR is used as is, so XFF cannot be spoofed.
 */
final class ClientIp
{
    /**
     * @param array<string,mixed> $server         usually $_SERVER
     * @param string[]            $trustedProxies IPs or CIDR ranges (IPv4/IPv6)
     */
    public static function resolve(array $server, array $trustedProxies = []): string
    {
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($remote === '' || filter_var($remote, FILTER_VALIDATE_IP) === false) {
            return 'unknown';
        }
        if ($trustedProxies === [] || !self::inAny($remote, $trustedProxies)) {
            return $remote;
        }

        $chain = array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '')));
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $hop = $chain[$i];
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                break; // garbage: stop trusting the rest of the chain
            }
            if (!self::inAny($hop, $trustedProxies)) {
                return $hop;
            }
        }

        return $remote;
    }

    /** Parse a comma-separated list (e.g. from AUTH_TRUSTED_PROXIES). @return string[] */
    public static function parseList(string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $list)), static function (string $v): bool {
            return $v !== '';
        }));
    }

    /** @param string[] $ranges */
    private static function inAny(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::inRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    private static function inRange(string $ip, string $range): bool
    {
        [$net, $bits] = strpos($range, '/') !== false ? explode('/', $range, 2) : [$range, null];
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $max = strlen($ipBin) * 8;
        $bits = $bits === null ? $max : (int) $bits;
        if ($bits < 0 || $bits > $max) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (strncmp($ipBin, $netBin, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xff << (8 - $rest)) & 0xff;

        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }
}
