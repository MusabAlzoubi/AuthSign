<?php

declare(strict_types=1);

namespace backend\components;

use common\components\Env;
use Yii;

/**
 * Per-request dashboard setup, before routing: the UI language (cookie, then
 * AUTH_ADMIN_LANG, then Arabic), the session cookie's Secure flag, and the check
 * that the cookie key is set. (Named LanguageSelector so it is not confused with
 * the Bootstrap CSS framework the dashboard uses.)
 */
final class LanguageSelector
{
    public const LANG_COOKIE = 'authsign_lang';

    public static function beforeRequest(): void
    {
        $app = Yii::$app;
        $request = $app->getRequest();
        if (strlen((string) $request->cookieValidationKey) < 32) {
            // Every dashboard node must share one random key (env), or cookies break across nodes.
            throw new \yii\base\InvalidConfigException('AUTH_SERVER_COOKIE_KEY must be set (32+ random characters).');
        }

        // Language: cookie (set by /lang/ar|en) → AUTH_ADMIN_LANG → Arabic.
        $lang = $request->getCookies()->getValue(self::LANG_COOKIE);
        if (!in_array($lang, ['ar', 'en'], true)) {
            $lang = Env::get('AUTH_ADMIN_LANG', 'ar');
        }
        $app->language = $lang === 'en' ? 'en-US' : 'ar';

        // Behind a TLS-terminating proxy the request looks like plain HTTP: set
        // AUTH_ADMIN_SECURE_COOKIE=1, or trust the proxy's X-Forwarded-Proto via
        // AUTH_TRUSTED_PROXIES (AS-18).
        $session = $app->getSession();
        $params = $session->getCookieParams();
        $params['secure'] = Env::flag('AUTH_ADMIN_SECURE_COOKIE') || $request->getIsSecureConnection();
        $session->setCookieParams($params);
    }

    public static function isArabic(): bool
    {
        return strncmp(Yii::$app->language, 'ar', 2) === 0;
    }
}
