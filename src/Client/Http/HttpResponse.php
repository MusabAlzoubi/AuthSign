<?php

declare(strict_types=1);

namespace AuthSign\Client\Http;

final class HttpResponse
{
    private int $status;
    private string $body;

    public function __construct(int $status, string $body)
    {
        $this->status = $status;
        $this->body = $body;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function isOk(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
