<?php

/**
 * @author Musab Alzoubi
 */

namespace common\models;

use common\utilities\CallApi;
use common\utilities\Session;
use Yii;
use yii\httpclient\Client;

/**
 * Application token for Hakeem API, from AuthSign (OAuth2 client_credentials).
 *
 * Two clients: "public" (guest visitors) and "private" (logged-in users).
 * The token is kept in the session until 30 s before expiry; CallApi sends it
 * in the "webauthorization" header. The secret never leaves the server.
 *
 * No fallback: if AuthSign cannot issue a token the request is stopped via
 * CallApi::handleAuthExceptions().
 *
 * Config (params['authsign']):
 *   enabled, token_url, timeout,
 *   public_client_id,  public_client_secret,
 *   private_client_id, private_client_secret
 */
final class TokenManagement
{
    private const SESSION_TOKEN   = 'web_auth_token';
    private const SESSION_EXPIRES = 'web_auth_expires';   // Unix timestamp
    private const SESSION_TYPE    = 'web_auth_type';
    private const RENEW_BEFORE    = 30;                   // seconds before expiry

    /** Is application authentication enabled (params['authsign']['enabled'])? */
    public static function enabled(): bool
    {
        return !empty(Yii::$app->params['authsign']['enabled']);
    }

    /**
     * Ensures the session holds a valid token for $type ("public" | "private").
     * Does nothing when authentication is disabled.
     */
    public static function generateToken(string $type): void
    {
        if (!self::enabled()) {
            self::destroyToken();
            return;
        }
        if (self::hasValidToken($type)) {
            return;
        }
        self::fetchAndStore($type);
    }

    /**
     * Clears the session token.
     * To permanently cut off a client, revoke it in the AuthSign dashboard.
     */
    public static function destroyToken(): void
    {
        Session::set(self::SESSION_TOKEN,   null);
        Session::set(self::SESSION_EXPIRES, null);
        Session::set(self::SESSION_TYPE,    null);
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private static function hasValidToken(string $type): bool
    {
        $expiresAt = Session::get(self::SESSION_EXPIRES);
        return Session::get(self::SESSION_TOKEN) !== null
            && Session::get(self::SESSION_TYPE) === $type
            && is_int($expiresAt)
            && $expiresAt > time();
    }

    private static function fetchAndStore(string $type): void
    {
        $cfg      = Yii::$app->params['authsign'];
        $tokenUrl = (string) $cfg['token_url'];

        self::assertSafeUrl($tokenUrl);
        self::destroyToken();

        $response = (new Client())->createRequest()
            ->setMethod('POST')
            ->setUrl($tokenUrl)
            ->setOptions(['timeout' => (int) $cfg['timeout'], 'followLocation' => false])
            ->setHeaders(['Authorization' => 'Basic ' . base64_encode(
                $cfg[$type . '_client_id'] . ':' . $cfg[$type . '_client_secret']
            )])
            ->setData(['grant_type' => 'client_credentials'])
            ->send();

        $body = $response->data;

        if ($response->isOk && is_array($body) && isset($body['access_token'])) {
            $ttl = max(self::RENEW_BEFORE, (int) ($body['expires_in'] ?? 600) - self::RENEW_BEFORE);
            Session::set(self::SESSION_TOKEN,   $body['access_token']);
            Session::set(self::SESSION_EXPIRES, time() + $ttl);
            Session::set(self::SESSION_TYPE,    $type);
            return;
        }

        // Log only the error code, never the secret or the full response body.
        $error = is_array($body) && isset($body['error']) ? (string) $body['error'] : 'unknown';
        Yii::error('AuthSign: token request failed for ' . $type . ' client: HTTP ' . $response->statusCode . ' — ' . $error, __CLASS__);
        CallApi::handleAuthExceptions(json_encode(['auth_code' => 0, 'message' => 'Application authentication failed']), 401);
    }

    /** Rejects non-HTTPS URLs except localhost (allowed for local development only). */
    private static function assertSafeUrl(string $url): void
    {
        $scheme    = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host      = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        $localhost = ['127.0.0.1', 'localhost', '::1'];

        if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, $localhost, true))) {
            Yii::error('AuthSign: token_url must be HTTPS: ' . $url, __CLASS__);
            CallApi::handleAuthExceptions(json_encode(['auth_code' => 0, 'message' => 'Application authentication failed']), 401);
        }
    }
}
