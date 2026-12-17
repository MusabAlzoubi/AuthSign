<?php

declare(strict_types=1);

namespace AuthSign\Admin;

use AuthSign\Admin\Exception\AdminException;
use AuthSign\Issuer\Secret;
use AuthSign\Jwt\KeyPair;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * The admin panel's use-cases: manage clients, their secrets and the signing keys,
 * and record every change in the audit log. The HTTP layer is a thin shell over
 * this service; the service is what the tests exercise.
 *
 * One-time secrets: creating a client or rotating a secret returns the plaintext
 * ONCE. Only its SHA-256 is stored. Likewise a generated signing key's private PEM
 * is returned once and never persisted.
 */
final class AdminService
{
    private AdminStore $store;
    private Clock $clock;

    public function __construct(AdminStore $store, ?Clock $clock = null)
    {
        $this->store = $store;
        $this->clock = $clock ?? new SystemClock();
    }

    // ---- clients -----------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    public function listClients(): array
    {
        return $this->store->listClients();
    }

    /** @return array<string,mixed>|null id, name, owner, enabled, scopes, token_ttl, revoked_before, secrets */
    public function clientDetail(string $id): ?array
    {
        $client = $this->store->getClient($id);
        if ($client === null) {
            return null;
        }

        foreach ($this->store->listClients() as $row) {
            if ($row['id'] === $id) {
                $row['secrets'] = $this->store->listSecrets($id);

                return $row;
            }
        }

        return null;
    }

    /**
     * Create a client and issue its first secret.
     *
     * @param string[] $scopes
     * @return string the plaintext secret (shown once)
     */
    public function createClient(string $id, string $name, ?string $owner, array $scopes, int $ttl, string $actor): string
    {
        $id = $this->normaliseId($id);
        if ($this->store->clientExists($id)) {
            throw new AdminException("A client with id '{$id}' already exists.");
        }

        $this->store->upsertClient($id, $this->requireName($name), $this->owner($owner), $this->cleanScopes($scopes), $this->cleanTtl($ttl), true);
        $secret = $this->issueSecret($id, 'initial');
        $this->store->audit('client_created', $actor, $id, null);

        return $secret;
    }

    /** @param string[] $scopes */
    public function updateClient(string $id, string $name, ?string $owner, array $scopes, int $ttl, string $actor): void
    {
        $this->mustExist($id);
        $this->store->upsertClient($id, $this->requireName($name), $this->owner($owner), $this->cleanScopes($scopes), $this->cleanTtl($ttl), $this->store->getClient($id)->isEnabled());
        $this->store->audit('client_updated', $actor, $id, null);
    }

    public function setEnabled(string $id, bool $enabled, string $actor): void
    {
        $this->mustExist($id);
        $this->store->setClientEnabled($id, $enabled);
        $this->store->audit($enabled ? 'client_enabled' : 'client_disabled', $actor, $id, null);
    }

    public function deleteClient(string $id, string $actor): void
    {
        $this->mustExist($id);
        $this->store->deleteClient($id);
        $this->store->audit('client_deleted', $actor, $id, null);
    }

    // ---- secrets -----------------------------------------------------------

    /** Rotate: add a fresh secret (the old ones stay valid until you remove them). Returns the plaintext once. */
    public function rotateSecret(string $id, string $actor): string
    {
        $this->mustExist($id);
        $secret = $this->issueSecret($id, 'rotated ' . gmdate('Y-m-d', $this->clock->now()));
        $this->store->audit('secret_rotated', $actor, $id, null);

        return $secret;
    }

    public function deleteSecret(string $id, string $secretId, string $actor): void
    {
        $this->mustExist($id);
        $this->store->deleteSecret($id, $secretId);
        $this->store->audit('secret_deleted', $actor, $id, $secretId);
    }

    // ---- revocation --------------------------------------------------------

    /** Kill every token issued to this client up to now (takes effect within the guard's poll interval). */
    public function revokeTokens(string $id, string $actor): void
    {
        $this->mustExist($id);
        $this->store->setRevokedBefore($id, $this->clock->now());
        $this->store->audit('tokens_revoked', $actor, $id, null);
    }

    public function clearRevocation(string $id, string $actor): void
    {
        $this->mustExist($id);
        $this->store->setRevokedBefore($id, null);
        $this->store->audit('revocation_cleared', $actor, $id, null);
    }

    // ---- signing keys ------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    public function listKeys(): array
    {
        return $this->store->listKeys();
    }

    /**
     * Generate a new signing key, stored (public part) as the "next" key.
     *
     * @return array{kid:string,private_pem:string} the private PEM is shown ONCE —
     *         put it in the issuer's AUTH_SIGNING_KEY / AUTH_SIGNING_KID, then activate.
     */
    public function generateKey(string $actor): array
    {
        $kid = 'key-' . gmdate('Ymd', $this->clock->now()) . '-' . substr(bin2hex(random_bytes(3)), 0, 5);
        $pair = KeyPair::generate($kid);
        $this->store->addKey($kid, json_encode($pair->toPublicJwk()), 'next');
        $this->store->audit('key_generated', $actor, null, $kid);

        return ['kid' => $kid, 'private_pem' => $pair->privatePem()];
    }

    /** Promote a key to active (demoting the current active to retired). */
    public function activateKey(string $kid, string $actor): void
    {
        $found = false;
        foreach ($this->store->listKeys() as $key) {
            if ($key['kid'] === $kid) {
                $found = true;
            } elseif ($key['status'] === 'active') {
                $this->store->setKeyStatus((string) $key['kid'], 'retired');
            }
        }
        if (!$found) {
            throw new AdminException("Unknown key '{$kid}'.");
        }
        $this->store->setKeyStatus($kid, 'active');
        $this->store->audit('key_activated', $actor, null, $kid);
    }

    public function retireKey(string $kid, string $actor): void
    {
        $this->store->setKeyStatus($kid, 'retired');
        $this->store->audit('key_retired', $actor, null, $kid);
    }

    public function deleteKey(string $kid, string $actor): void
    {
        $this->store->deleteKey($kid);
        $this->store->audit('key_deleted', $actor, null, $kid);
    }

    // ---- audit -------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    public function recentAudit(int $limit = 100): array
    {
        return $this->store->recentAudit($limit);
    }

    // ---- helpers -----------------------------------------------------------

    private function issueSecret(string $id, string $label): string
    {
        $secret = Secret::generate();
        $this->store->addSecret($id, Secret::hash($secret), $label, null);

        return $secret;
    }

    private function mustExist(string $id): void
    {
        if (!$this->store->clientExists($id)) {
            throw new AdminException("Unknown client '{$id}'.");
        }
    }

    private function normaliseId(string $id): string
    {
        $id = strtolower(trim($id));
        if (preg_match('/^[a-z][a-z0-9._-]{1,99}$/', $id) !== 1) {
            throw new AdminException('Client id must be 2–100 chars: a letter then letters, digits, dot, dash or underscore.');
        }

        return $id;
    }

    private function requireName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 190) {
            throw new AdminException('A client name (1–190 chars) is required.');
        }

        return $name;
    }

    private function owner(?string $owner): ?string
    {
        $owner = $owner === null ? null : trim($owner);

        return ($owner === null || $owner === '') ? null : mb_substr($owner, 0, 190);
    }

    /**
     * @param string[] $scopes
     * @return string[]
     */
    private function cleanScopes(array $scopes): array
    {
        $clean = [];
        foreach ($scopes as $scope) {
            $scope = strtolower(trim((string) $scope));
            if ($scope === '') {
                continue;
            }
            if (preg_match('/^[a-z0-9][a-z0-9_-]*:(read|write)$/', $scope) !== 1) {
                throw new AdminException("Invalid scope '{$scope}'. Use module:read or module:write.");
            }
            $clean[$scope] = true;
        }
        if ($clean === []) {
            throw new AdminException('At least one scope (module:read or module:write) is required.');
        }

        $out = array_keys($clean);
        sort($out);

        return $out;
    }

    private function cleanTtl(int $ttl): int
    {
        if ($ttl < 60 || $ttl > 86400) {
            throw new AdminException('Token TTL must be between 60 and 86400 seconds.');
        }

        return $ttl;
    }
}
