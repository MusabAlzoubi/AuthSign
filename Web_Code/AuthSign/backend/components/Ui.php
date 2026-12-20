<?php

declare(strict_types=1);

namespace backend\components;

use common\components\Env;
use Yii;
use yii\helpers\Html;

/** View helpers: dashboard URLs (with AUTH_ADMIN_BASE), the CSRF field, translations. */
final class Ui
{
    public static function url(string $path): string
    {
        return Env::adminBase() . $path;
    }

    public static function csrf(): string
    {
        $request = Yii::$app->getRequest();

        return Html::hiddenInput($request->csrfParam, $request->getCsrfToken());
    }

    /** @param array<string,mixed> $params */
    public static function t(string $message, array $params = []): string
    {
        return Yii::t('admin', $message, $params);
    }

    public static function e($value): string
    {
        return Html::encode((string) $value);
    }
}
