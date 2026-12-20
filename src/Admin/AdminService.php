<?php

declare(strict_types=1);

namespace AuthSign\Admin;

use AuthSign\Admin\Exception\AdminException;
use AuthSign\Issuer\Secret;
use AuthSign\Jwt\KeyPair;
use AuthSign\Scope\Scope;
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
    /** Clock-skew allowance added to token lifetimes (the guard accepts exp + leeway). */
    public const LEEWAY = 60;

    /** Most scopes one client may hold (a picker typo or a paste must not store thousands). */
    public const MAX_SCOPES = 200;

    /**
     * Longest space-joined scope list a client may hold. The list goes into the token's
     * "scope" claim, and the token travels in an HTTP header: 4096 characters of scopes
     * keep the whole token near 6 KB, under the usual 8 KB header limit (nginx, Apache).
     */
    public const MAX_SCOPE_CHARS = 4096;

    private AdminStore $store;
    private Clock $clock;
    private int $maxTokenTtl;
    private ?string $signingKid;

    /**
     * @param int         $maxTokenTtl the issuer's AUTH_MAX_TTL: no token lives longer than this
     *        (used to decide when every token of a client / signed by a key has expired)
     * @param string|null $signingKid  the issuer's AUTH_SIGNING_KID, when known: key actions that
     *        would withdraw it are refused, and only it can be activated
     */
    public function __construct(AdminStore $store, ?Clock $clock = null, int $maxTokenTtl = 3600, ?string $signingKid = null)
    {
        $this->store = $store;
        $this->clock = $clock ?? new SystemClock();
        $this->maxTokenTtl = max(60, $maxTokenTtl);
        $this->signingKid = ($signingKid === null || $signingKid === '') ? null : $signingKid;
    }

    /** How long a retired key stays published so the tokens it signed still verify. */
    public function retiredKeyGrace(): int
    {
        return $this->maxTokenTtl + self::LEEWAY;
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

    /**
     * Enable or disable a client. Disabling also revokes every token it holds
     * (revoked_before = now): a disabled client must not keep working on old tokens.
     */
    public function setEnabled(string $id, bool $enabled, string $actor): void
    {
        $this->mustExist($id);
        $this->store->setClientEnabled($id, $enabled);
        if (!$enabled) {
            $this->store->setRevokedBefore($id, $this->clock->now());
        }
        $this->store->audit($enabled ? 'client_enabled' : 'client_disabled', $actor, $id, $enabled ? null : 'tokens revoked');
    }

    /**
     * Delete a client. The revocation list is derived from the clients table, so a
     * delete would also erase the client's revocation and re-validate its stolen
     * tokens. Deleting is therefore only allowed once the client is disabled (which
     * revokes) and every token it could hold has expired.
     */
    public function deleteClient(string $id, string $actor): void
    {
        $this->mustExist($id);
        $client = $this->store->getClient($id);
        $revokedBefore = $client !== null ? $client->revokedBefore() : null;
        if ($client === null || $client->isEnabled() || $revokedBefore === null) {
            throw new AdminException('Disable the client first (this revokes its tokens), then delete it once they have expired.');
        }
        $safeAt = $revokedBefore + $this->maxTokenTtl + self::LEEWAY;
        if ($this->clock->now() < $safeAt) {
            throw new AdminException(sprintf(
                'Tokens of this client may still be valid; it can be deleted after %s UTC (keep it disabled until then).',
                gmdate('Y-m-d H:i:s', $safeAt)
            ));
        }
        $this->store->deleteClient($id);
        $this->store->audit('client_deleted', $actor, $id, null);
    }

    // ---- secrets -----------------------------------------------------------

    /**
     * Rotate: add a fresh secret and give every older secret an expiry of now +
     * $graceSeconds (default 24 h), so callers have time to switch but a leaked old
     * secret does not stay valid forever (AS-13). An earlier expiry is never extended.
     * Returns the new plaintext once.
     */
    public function rotateSecret(string $id, string $actor, int $graceSeconds = 86400): string
    {
        $this->mustExist($id);
        $expiresAt = $this->clock->now() + max(0, $graceSeconds);
        foreach ($this->store->listSecrets($id) as $old) {
            if ($old['expires_at'] === null || (int) $old['expires_at'] > $expiresAt) {
                $this->store->expireSecret($id, (string) $old['id'], $expiresAt);
            }
        }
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

    /**
     * Promote a key to active (demoting the current active to retired; it stays
     * published for the grace window). When the issuer's signing kid is known, only
     * that key can be activated: activation records the switch, it cannot cause it.
     */
    public function activateKey(string $kid, string $actor): void
    {
        $this->mustFindKey($kid);
        if ($this->signingKid !== null && $kid !== $this->signingKid) {
            throw new AdminException(sprintf(
                "Key '%s' is not the issuer's signing key (AUTH_SIGNING_KID=%s). Deploy it to the issuer first, then activate it.",
                $kid,
                $this->signingKid
            ));
        }
        foreach ($this->store->listKeys() as $key) {
            if ($key['kid'] !== $kid && $key['status'] === 'active') {
                $this->store->setKeyStatus((string) $key['kid'], 'retired');
            }
        }
        $this->store->setKeyStatus($kid, 'active');
        $this->store->audit('key_activated', $actor, null, $kid);
    }

    /** Retire a key: it stays published for the grace window, then drops out of the JWKS. */
    public function retireKey(string $kid, string $actor): void
    {
        $key = $this->mustFindKey($kid);
        $this->refuseIfSigning($kid, 'retire');
        if ($key['status'] === 'active') {
            throw new AdminException("Key '{$kid}' is active. Activate its replacement instead; that retires this one.");
        }
        $this->store->setKeyStatus($kid, 'retired');
        $this->store->audit('key_retired', $actor, null, $kid);
    }

    /**
     * Remove a key from the store (and so from the JWKS, immediately). Refused for the
     * signing key, the active key and a retired key still inside its grace window,
     * unless $compromised: then tokens it signed must stop verifying now.
     */
    public function deleteKey(string $kid, string $actor, bool $compromised = false): void
    {
        $key = $this->mustFindKey($kid);
        $this->refuseIfSigning($kid, 'delete');
        if (!$compromised) {
            if ($key['status'] === 'active') {
                throw new AdminException("Key '{$kid}' is active. Activate its replacement first.");
            }
            $retiredAt = $key['retired_at'] ?? null;
            if ($key['status'] === 'retired' && $retiredAt !== null
                && (int) $retiredAt + $this->retiredKeyGrace() > $this->clock->now()) {
                throw new AdminException(sprintf(
                    "Tokens signed by '%s' may still be valid; it can be deleted after %s UTC (or delete it as compromised).",
                    $kid,
                    gmdate('Y-m-d H:i:s', (int) $retiredAt + $this->retiredKeyGrace())
                ));
            }
        }
        $this->store->deleteKey($kid);
        $this->store->audit('key_deleted', $actor, null, $compromised ? $kid . ' (compromised)' : $kid);
    }

    /** @return array<string,mixed> */
    private function mustFindKey(string $kid): array
    {
        foreach ($this->store->listKeys() as $key) {
            if ($key['kid'] === $kid) {
                return $key;
            }
        }

        throw new AdminException("Unknown key '{$kid}'.");
    }

    private function refuseIfSigning(string $kid, string $action): void
    {
        if ($this->signingKid !== null && $kid === $this->signingKid) {
            throw new AdminException(
                "Key '{$kid}' is the issuer's current signing key (AUTH_SIGNING_KID); cannot {$action} it. Deploy and activate a new key first."
            );
        }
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
            if (!Scope::isValid($scope)) {
                throw new AdminException("Invalid scope '{$scope}'. Use module:read, module:write or an endpoint route module/controller/action.");
            }
            $clean[$scope] = true;
        }
        if ($clean === []) {
            throw new AdminException('At least one scope (module:read, module:write or an endpoint route) is required.');
        }
        if (count($clean) > self::MAX_SCOPES) {
            throw new AdminException(sprintf('Too many scopes (%d); the limit is %d.', count($clean), self::MAX_SCOPES));
        }

        $out = array_keys($clean);
        sort($out);
        $chars = strlen(implode(' ', $out));
        if ($chars > self::MAX_SCOPE_CHARS) {
            throw new AdminException(sprintf('The scopes are too long together (%d characters); the limit is %d.', $chars, self::MAX_SCOPE_CHARS));
        }

        return $out;
    }

    private function cleanTtl(int $ttl): int
    {
        // Same ceiling as the issuer (AUTH_MAX_TTL), which would otherwise clamp silently (AS-17).
        if ($ttl < 60 || $ttl > $this->maxTokenTtl) {
            throw new AdminException("Token TTL must be between 60 and {$this->maxTokenTtl} seconds (the issuer's AUTH_MAX_TTL).");
        }

        return $ttl;
    }
}
