<?php

declare(strict_types=1);

namespace backend\components;

use Yii;
use yii\web\Cookie;

/**
 * One-time display of a new client secret or private key, with POST-redirect-GET
 * (QA-AS-05) and without keeping the plaintext at rest (AS-06):
 *
 *  - The POST that creates the value encrypts it with a fresh random key K
 *    (Yii Security: AES + HMAC). The session — which may live in Redis — keeps
 *    only the ciphertext; K goes to the browser in a short-lived HttpOnly,
 *    SameSite=Strict cookie scoped to the reveal URL. Then the POST redirects.
 *  - GET /reveal/{id} needs both halves, shows the value once, and deletes both.
 *    A refresh shows "already shown"; it never repeats the rotation, because the
 *    browser only ever re-requests the GET.
 *
 * Neither the session store nor the cookie alone reveals the value, and both
 * expire after TTL seconds even if the page is never opened.
 */
final class Reveal
{
    public const TTL = 120;
    private const SESSION_KEY = '_reveal';
    private const COOKIE = 'authsign_reveal';

    /**
     * @param array{label:string,note:string,value:string,back:string} $payload
     * @return string the reveal id for /reveal/{id}
     */
    public static function put(array $payload): string
    {
        $security = Yii::$app->getSecurity();
        $key = random_bytes(32);
        $rid = bin2hex(random_bytes(16));
        $session = Yii::$app->getSession();
        $all = self::live((array) $session->get(self::SESSION_KEY, []));
        $all[$rid] = [
            'ct' => base64_encode($security->encryptByKey((string) json_encode($payload), $key)),
            'exp' => time() + self::TTL,
        ];
        $session->set(self::SESSION_KEY, $all);

        Yii::$app->getResponse()->getCookies()->add(new Cookie([
            'name' => self::COOKIE,
            'value' => $rid . ':' . base64_encode($key),
            'httpOnly' => true,
            'secure' => (bool) ($session->getCookieParams()['secure'] ?? false),
            'sameSite' => Cookie::SAME_SITE_STRICT,
            'path' => Ui::url('/reveal/'),
            'expire' => time() + self::TTL,
        ]));

        return $rid;
    }

    /** @return array{label:string,note:string,value:string,back:string}|null null when gone, expired or tampered */
    public static function take(string $rid): ?array
    {
        $session = Yii::$app->getSession();
        $all = self::live((array) $session->get(self::SESSION_KEY, []));
        $entry = $all[$rid] ?? null;
        unset($all[$rid]);
        $session->set(self::SESSION_KEY, $all);

        $cookie = (string) Yii::$app->getRequest()->getCookies()->getValue(self::COOKIE, '');
        Yii::$app->getResponse()->getCookies()->remove(new Cookie(['name' => self::COOKIE, 'path' => Ui::url('/reveal/')]));
        if ($entry === null || strpos($cookie, $rid . ':') !== 0) {
            return null;
        }
        $key = base64_decode(substr($cookie, strlen($rid) + 1), true);
        $ct = base64_decode((string) $entry['ct'], true);
        if ($key === false || $ct === false) {
            return null;
        }
        $plain = Yii::$app->getSecurity()->decryptByKey($ct, $key);
        $data = is_string($plain) ? json_decode($plain, true) : null;

        return is_array($data) && isset($data['label'], $data['note'], $data['value'], $data['back']) ? $data : null;
    }

    /** @param array<string,mixed> $all @return array<string,mixed> unexpired entries only */
    private static function live(array $all): array
    {
        $now = time();

        return array_filter($all, static function ($e) use ($now): bool {
            return is_array($e) && (int) ($e['exp'] ?? 0) >= $now;
        });
    }
}
