<?php

declare(strict_types=1);

namespace AuthSign\Admin\Http;

/**
 * Per-session CSRF token. Every state-changing POST in the admin panel must carry
 * the token from the session; a mismatch is rejected before any action runs.
 */
final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }

        return (string) $_SESSION['_csrf'];
    }

    public static function check(?string $presented): bool
    {
        $expected = $_SESSION['_csrf'] ?? '';

        return is_string($presented) && $expected !== '' && hash_equals((string) $expected, $presented);
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(self::token(), ENT_QUOTES) . '">';
    }
}
