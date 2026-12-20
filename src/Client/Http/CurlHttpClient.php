<?php

declare(strict_types=1);

namespace AuthSign\Client\Http;

use AuthSign\Client\Exception\TokenRequestException;

/**
 * curl-based HTTP client. Requires HTTPS unless explicitly allowed (dev only),
 * so client secrets never travel in clear text by accident. Only http(s) is ever
 * spoken, redirects are not followed, and a response body larger than
 * $maxResponseBytes (default 4 MiB: a JWKS, a token response or a revocation list
 * of {@see \AuthSign\Guard\RevocationList::MAX_JTIS} entries fits easily) is
 * refused instead of being buffered.
 */
final class CurlHttpClient implements HttpClient
{
    public const DEFAULT_MAX_RESPONSE_BYTES = 4194304;

    private bool $allowInsecure;
    private int $maxResponseBytes;

    public function __construct(bool $allowInsecure = false, int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES)
    {
        $this->allowInsecure = $allowInsecure;
        $this->maxResponseBytes = max(1024, $maxResponseBytes);
    }

    public function get(string $url, array $headers, int $timeoutSeconds): HttpResponse
    {
        return $this->send($url, $headers, $timeoutSeconds, null);
    }

    public function post(string $url, string $body, array $headers, int $timeoutSeconds): HttpResponse
    {
        return $this->send($url, $headers, $timeoutSeconds, $body);
    }

    /** @param array<string,string> $headers */
    private function send(string $url, array $headers, int $timeoutSeconds, ?string $body): HttpResponse
    {
        if (!$this->allowInsecure && stripos($url, 'https://') !== 0) {
            throw new TokenRequestException('Refusing to call a non-HTTPS URL.');
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $handle = curl_init($url);
        if ($handle === false) {
            throw new TokenRequestException('Could not initialise the HTTP request.');
        }

        $responseBody = '';
        $tooLarge = false;
        $max = $this->maxResponseBytes;
        $options = [
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$responseBody, &$tooLarge, $max): int {
                if (strlen($responseBody) + strlen($chunk) > $max) {
                    $tooLarge = true;

                    return 0; // abort the transfer
                }
                $responseBody .= $chunk;

                return strlen($chunk);
            },
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => !$this->allowInsecure,
            CURLOPT_SSL_VERIFYHOST => $this->allowInsecure ? 0 : 2,
        ];
        if ($body !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);

        $ok = curl_exec($handle);
        if ($tooLarge) {
            curl_close($handle);
            throw new TokenRequestException('HTTP response is larger than ' . $max . ' bytes.');
        }
        if ($ok === false) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new TokenRequestException('HTTP request failed: ' . $error);
        }

        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        return new HttpResponse($status, $responseBody);
    }
}
