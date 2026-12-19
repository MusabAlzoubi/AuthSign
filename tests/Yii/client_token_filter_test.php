<?php

declare(strict_types=1);

use AuthSign\Yii\ClientTokenFilter;
use yii\base\InvalidConfigException;

if (!class_exists(\yii\base\ActionFilter::class)) {
    require_once __DIR__ . '/stubs.php';
}

/** @param array<string,mixed> $extra */
function ctf_config(array $extra = []): array
{
    return array_merge([
        'issuer' => 'https://auth.hakeem.internal',
        'audience' => 'hakeem-api',
        'jwksUrl' => 'https://auth.hakeem.internal/.well-known/jwks.json',
        'revocationsUrl' => 'https://auth.hakeem.internal/oauth/revocations',
        'mode' => 'enforce',
    ], $extra);
}

test('filter: enforce mode without revocationsUrl is a config error (AS-02)', function (): void {
    $config = ctf_config();
    unset($config['revocationsUrl']);
    assertThrows(InvalidConfigException::class, static function () use ($config): void {
        new ClientTokenFilter($config);
    });
});

test('filter: revocation => false is an explicit opt-out', function (): void {
    $config = ctf_config(['revocation' => false]);
    unset($config['revocationsUrl']);
    $filter = new ClientTokenFilter($config);
    assertFalse($filter->revocation);
});

test('filter: report mode without revocationsUrl starts but logs a warning', function (): void {
    Yii::$logs = [];
    $config = ctf_config(['mode' => 'report']);
    unset($config['revocationsUrl']);
    new ClientTokenFilter($config);
    assertSame(1, count(Yii::$logs));
    assertTrue(strpos(Yii::$logs[0][1], 'revocationsUrl') !== false);
});
