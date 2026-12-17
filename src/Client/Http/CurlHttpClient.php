<?php

declare(strict_types=1);

namespace AuthSign\Client\Http;

use AuthSign\Client\Exception\TokenRequestException;

/**
 * curl-based HTTP client. Requires HTTPS unless explicitly allowed (dev only),
 * so client secrets never travel in clear text by accident.
 */
final class CurlHttpClient implements HttpClient
{
    private bool $allowInsecure;

    public function __construct(bool $allowInsecure = false)
    {
        $this->allowInsecure = $allowInsecure;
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

        $options = [
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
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

        $responseBody = curl_exec($handle);
        if ($responseBody === false) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new TokenRequestException('HTTP request failed: ' . $error);
        }

        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        return new HttpResponse($status, (string) $responseBody);
    }
}
