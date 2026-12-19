<?php

declare(strict_types=1);

namespace AuthSign\Support;

use AuthSign\Jwt\Exception\JwtException;

/**
 * URL-safe Base64 without padding (RFC 4648 §5), as used by JWT/JWS/JWK.
 */
final class Base64Url
{
    public static function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    /**
     * @throws JwtException when the input is not valid base64url.
     */
    public static function decode(string $text): string
    {
        // Reject anything outside the base64url alphabet to avoid silent corruption.
        if ($text !== '' && preg_match('/[^A-Za-z0-9\-_]/', $text) === 1) {
            throw new JwtException('Invalid base64url input.');
        }

        $remainder = strlen($text) % 4;
        if ($remainder !== 0) {
            $text .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($text, '-_', '+/'), true);
        if ($decoded === false) {
            throw new JwtException('Invalid base64url input.');
        }
        // Canonical only: unused trailing bits must be zero, so each byte string has
        // exactly one encoding (AS-07: otherwise a token string is malleable).
        if (self::encode($decoded) !== rtrim($text, '=')) {
            throw new JwtException('Non-canonical base64url input.');
        }

        return $decoded;
    }
}
