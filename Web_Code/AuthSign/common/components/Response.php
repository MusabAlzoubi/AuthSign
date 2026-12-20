<?php

declare(strict_types=1);

namespace common\components;

use yii\web\HeadersAlreadySentException;

/**
 * Yii response that sends header names exactly as they were set. Yii's default
 * rewrites them with ucwords() ("WWW-Authenticate" → "Www-Authenticate"); header
 * names are case-insensitive, but the issuer contract (api/tests/contract/_data) is
 * byte-for-byte, so they are kept as written.
 */
class Response extends \yii\web\Response
{
    protected function sendHeaders()
    {
        if (headers_sent($file, $line)) {
            throw new HeadersAlreadySentException($file, $line);
        }
        foreach ($this->getHeaders()->toOriginalArray() as $name => $values) {
            $replace = true;
            foreach ((array) $values as $value) {
                header("{$name}: {$value}", $replace);
                $replace = false;
            }
        }
        header("HTTP/{$this->version} {$this->getStatusCode()} {$this->statusText}");
        $this->sendCookies();
    }
}
