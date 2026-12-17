<?php

declare(strict_types=1);

namespace AuthSign\Client\Http;

/**
 * Minimal HTTP transport the package needs. Implementations must enforce the
 * timeout and must not follow redirects.
 *
 * @param array<string,string> $headers
 */
interface HttpClient
{
    public function get(string $url, array $headers, int $timeoutSeconds): HttpResponse;

    public function post(string $url, string $body, array $headers, int $timeoutSeconds): HttpResponse;
}
