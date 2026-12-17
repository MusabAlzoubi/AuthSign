<?php

declare(strict_types=1);

namespace AuthSign\Issuer\Repository;

use AuthSign\Issuer\Client;
use AuthSign\Issuer\ClientRepository;

/**
 * In-memory client repository, for tests, demos and small single-node setups.
 */
final class ArrayClientRepository implements ClientRepository
{
    /** @var array<string,Client> */
    private array $clients = [];
    /** @var array<string,string[]> */
    private array $secretHashes = [];

    public function add(Client $client, array $secretHashes): void
    {
        $this->clients[$client->id()] = $client;
        $this->secretHashes[$client->id()] = array_values($secretHashes);
    }

    public function find(string $clientId): ?Client
    {
        return $this->clients[$clientId] ?? null;
    }

    public function activeSecretHashes(string $clientId): array
    {
        return $this->secretHashes[$clientId] ?? [];
    }

    public function revocations(): array
    {
        $map = [];
        foreach ($this->clients as $client) {
            if ($client->revokedBefore() !== null) {
                $map[$client->id()] = $client->revokedBefore();
            }
        }

        return $map;
    }
}
