<?php

declare(strict_types=1);

namespace AuthSign\Support;

/**
 * Resolve the caller's IP for rate limiting behind load balancers.
 *
 * X-Forwarded-For is only believed when REMOTE_ADDR is a configured trusted proxy;
 * then the chain is walked right to left and the first address that is NOT a
 * trusted proxy is the client (anything left of it is caller-controlled). With no
 * trusted proxies (the default) REMOTE_ADDR is used as is, so XFF cannot be spoofed.
 *
 * Addresses are compared and returned in canonical form: IPv6 is compressed and
 * lowercased, and an IPv4-mapped IPv6 address (::ffff:a.b.c.d, as reported by a
 * dual-stack listener) is treated as the IPv4 address it carries, so it matches an
 * IPv4 proxy entry and shares one rate-limit bucket with its plain form.
 */
final class ClientIp
{
    /**
     * @param array<string,mixed> $server         usually $_SERVER
     * @param string[]            $trustedProxies IPs or CIDR ranges (IPv4/IPv6)
     */
    public static function resolve(array $server, array $trustedProxies = []): string
    {
        $remote = self::canonical(trim((string) ($server['REMOTE_ADDR'] ?? '')));
        if ($remote === null) {
            return 'unknown';
        }
        if ($trustedProxies === [] || !self::inAny($remote, $trustedProxies)) {
            return $remote;
        }

        $chain = array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '')));
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $hop = self::canonical($chain[$i]);
            if ($hop === null) {
                break; // garbage: stop trusting the rest of the chain
            }
            if (!self::inAny($hop, $trustedProxies)) {
                return $hop;
            }
        }

        return $remote;
    }

    /**
     * Is $ip inside any of $ranges (IPs or CIDR ranges)? Both sides are canonicalised
     * first, so ::ffff:10.0.0.5 matches 10.0.0.0/8.
     *
     * @param string[] $ranges
     */
    public static function inRanges(string $ip, array $ranges): bool
    {
        $ip = self::canonical(trim($ip));

        return $ip !== null && self::inAny($ip, $ranges);
    }

    /** The canonical text form of an IP address, or null when it is not one. */
    private static function canonical(string $ip): ?string
    {
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 16 && strncmp($bin, str_repeat("\x00", 10) . "\xff\xff", 12) === 0) {
            $bin = substr($bin, 12); // IPv4-mapped IPv6
        }
        $text = @inet_ntop($bin);

        return $text === false ? null : $text;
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
        $netBin = @inet_pton(trim($net));
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $max = strlen($ipBin) * 8;
        if ($bits !== null && !ctype_digit(trim($bits))) {
            return false; // "10.0.0.0/" or "/x" is a typo, never "trust everything"
        }
        $bits = $bits === null ? $max : (int) trim($bits);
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
