<?php

declare(strict_types=1);

namespace common\components;

use AuthSign\Issuer\FormFields;

/**
 * Client credentials via HTTP Basic (preferred) or the form body
 * (client_secret_post). A line-for-line port of resolveClientCredentials() in
 * the legacy issuer: Yii's getAuthCredentials() differs on edge cases (a missing
 * password, a header without a colon), and the contract must not change.
 */
final class ClientCredentials
{
    /**
     * @param array<string,mixed> $server usually $_SERVER
     * @param array<string,mixed> $post   usually $_POST
     * @return array{0:string,1:string}
     */
    public static function resolve(array $server, array $post): array
    {
        if (isset($server['PHP_AUTH_USER'])) {
            return [(string) $server['PHP_AUTH_USER'], (string) ($server['PHP_AUTH_PW'] ?? '')];
        }
        $header = $server['HTTP_AUTHORIZATION'] ?? '';
        if (stripos($header, 'Basic ') === 0) {
            $decoded = base64_decode(substr($header, 6), true);
            if ($decoded !== false && strpos($decoded, ':') !== false) {
                [$id, $secret] = explode(':', $decoded, 2);

                return [$id, $secret];
            }
        }

        return [FormFields::value($post['client_id'] ?? ''), FormFields::value($post['client_secret'] ?? '')]; // QA-SV-04
    }
}
