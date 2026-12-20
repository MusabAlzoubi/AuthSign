<?php

declare(strict_types=1);

namespace common\tests\_support;

/** Minimal HTTP client (curl) with a cookie jar; never follows redirects. */
final class HttpClient
{
    private string $base;
    /** @var array<string,string> */
    public array $cookies = [];
    /** @var array<string,string> sent with every request (e.g. X-Forwarded-For) */
    private array $defaultHeaders;

    /** @param array<string,string> $defaultHeaders */
    public function __construct(string $base, array $defaultHeaders = [])
    {
        $this->base = rtrim($base, '/');
        $this->defaultHeaders = $defaultHeaders;
    }

    /**
     * @param array<string,string>|string|null $body form fields or a raw body
     * @param array<string,string>             $headers
     */
    public function request(string $method, string $path, $body = null, array $headers = [], bool $useCookies = true): HttpResponse
    {
        $ch = curl_init($this->base . $path);
        $h = [];
        foreach ($headers + $this->defaultHeaders as $k => $v) {
            $h[] = "{$k}: {$v}";
        }
        if ($useCookies && $this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $k => $v) {
                $pairs[] = $k . '=' . $v;
            }
            $h[] = 'Cookie: ' . implode('; ', $pairs);
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $h,
            CURLOPT_TIMEOUT => 20,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
        }
        $raw = curl_exec($ch);
        if ($raw === false) {
            throw new \RuntimeException('HTTP request failed: ' . curl_error($ch));
        }
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $response = new HttpResponse($status, substr((string) $raw, 0, $headerSize), (string) substr((string) $raw, $headerSize));
        if ($useCookies) {
            foreach ($response->all('Set-Cookie') as $line) {
                [$pair] = explode(';', $line, 2);
                [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
                $name = trim($name);
                if ($value === '' || $value === 'deleted' || stripos($line, 'Max-Age=0') !== false || preg_match('/expires=[^;]*19[67]0/i', $line) === 1) {
                    unset($this->cookies[$name]);
                } else {
                    $this->cookies[$name] = $value;
                }
            }
        }

        return $response;
    }

    public function get(string $path, array $headers = []): HttpResponse
    {
        return $this->request('GET', $path, null, $headers);
    }

    /** @param array<string,string> $fields */
    public function post(string $path, array $fields, array $headers = []): HttpResponse
    {
        return $this->request('POST', $path, $fields, $headers + ['Content-Type' => 'application/x-www-form-urlencoded']);
    }

    /**
     * POST multipart/form-data with one file (body built by hand: no temp file needed).
     *
     * @param array<string,string> $fields
     */
    public function upload(string $path, array $fields, string $fileField, string $fileName, string $content, string $type = 'application/json'): HttpResponse
    {
        $boundary = '----authsign' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$fileField}\"; filename=\"{$fileName}\"\r\n"
            . "Content-Type: {$type}\r\n\r\n{$content}\r\n--{$boundary}--\r\n";

        return $this->request('POST', $path, $body, ['Content-Type' => 'multipart/form-data; boundary=' . $boundary]);
    }
}
