<?php

declare(strict_types=1);

namespace common\tests\_support;

final class HttpResponse
{
    public int $status;
    public string $body;
    /** @var array<int,array{0:string,1:string}> name (as sent), value */
    public array $headers = [];

    public function __construct(int $status, string $rawHeaders, string $body)
    {
        $this->status = $status;
        $this->body = $body;
        foreach (preg_split('/\r?\n/', trim($rawHeaders)) ?: [] as $line) {
            if (strpos($line, ':') !== false && stripos($line, 'HTTP/') !== 0) {
                [$k, $v] = explode(':', $line, 2);
                $this->headers[] = [trim($k), trim($v)];
            }
        }
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as [$k, $v]) {
            if (strcasecmp($k, $name) === 0) {
                return $v;
            }
        }

        return null;
    }

    /** @return string[] */
    public function all(string $name): array
    {
        $out = [];
        foreach ($this->headers as [$k, $v]) {
            if (strcasecmp($k, $name) === 0) {
                $out[] = $v;
            }
        }

        return $out;
    }

    /** @return mixed */
    public function json()
    {
        return json_decode($this->body, true);
    }

    /** The hidden CSRF field of the first form on the page. */
    public function csrf(): string
    {
        if (preg_match('/name="_csrf-backend" value="([^"]+)"/', $this->body, $m) !== 1) {
            throw new \RuntimeException("No CSRF field in page (status {$this->status}).");
        }

        return html_entity_decode($m[1], ENT_QUOTES);
    }
}
