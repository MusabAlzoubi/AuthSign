<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

/**
 * Where the issuer reads clients, their secret hashes and their revocations.
 */
interface ClientRepository
{
    public function find(string $clientId): ?Client;

    /** @return string[] active SHA-256 secret hashes for the client (0..2). */
    public function activeSecretHashes(string $clientId): array;

    /** @return array<string,int> clientId => revoked_before unix timestamp. */
    public function revocations(): array;
}
