<?php

declare(strict_types=1);

namespace AuthSign\Client;

/**
 * Supplies a valid access token for the calling application.
 *
 * Consumers (a portal's API client) call token() before each outbound request;
 * the implementation is responsible for caching and renewal, so this is cheap to
 * call on every request.
 */
interface TokenProvider
{
    /**
     * A currently-valid access token for $scope (or the configured default scope).
     *
     * @throws Exception\TokenRequestException when a fresh token cannot be obtained.
     */
    public function token(?string $scope = null): string;

    /**
     * Drop any cached token for $scope, forcing the next token() to fetch a new one.
     * Call this when the resource server rejected the token (invalid_token).
     */
    public function forget(?string $scope = null): void;
}
