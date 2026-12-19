<?php

declare(strict_types=1);

namespace AuthSign\Guard;

use AuthSign\Client\Http\HttpClient;
use AuthSign\Client\Http\HttpResponse;

/**
 * An HttpClient that never makes a request (every call fails). Backs a disabled
 * {@see RevocationList}, which never fetches anything anyway.
 *
 * @internal
 */
final class NullHttpClient implements HttpClient
{
    public function get(string $url, array $headers, int $timeoutSeconds): HttpResponse
    {
        throw new \RuntimeException('NullHttpClient makes no requests.');
    }

    public function post(string $url, string $body, array $headers, int $timeoutSeconds): HttpResponse
    {
        throw new \RuntimeException('NullHttpClient makes no requests.');
    }
}
