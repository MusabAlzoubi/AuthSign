<?php

declare(strict_types=1);

namespace AuthSign\Admin;

/**
 * Checks an admin sign-in so that response time does not reveal which usernames
 * exist (QA-SV-01). Every attempt costs exactly one bcrypt/argon operation at the
 * current PASSWORD_DEFAULT cost:
 *
 *   - unknown (or empty) username: one password_hash() of the typed password;
 *   - known account, enabled or not, empty password or not: one password_verify()
 *     against its stored hash. Disabled/empty are rejected only after that.
 *
 * Stored hashes made with an older cost (e.g. bcrypt 10 on PHP 7.4, while PHP 8.4
 * defaults to 12) are re-hashed on the next successful sign-in, so the cost of a
 * real check converges to the cost of the unknown-user path.
 */
final class AdminLogin
{
    private AdminStore $store;

    public function __construct(AdminStore $store)
    {
        $this->store = $store;
    }

    /**
     * @return AdminAccount|null the signed-in account (with its current hash), or null
     */
    public function attempt(string $username, string $password): ?AdminAccount
    {
        $account = $username === '' ? null : $this->store->findAdmin($username);
        if ($account === null) {
            password_hash($password, PASSWORD_DEFAULT);

            return null;
        }

        $matches = password_verify($password, $account->passwordHash());
        if (!$matches || $password === '' || !$account->isEnabled()) {
            return null;
        }

        if (password_needs_rehash($account->passwordHash(), PASSWORD_DEFAULT)) {
            try {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $this->store->upsertAdmin($account->username(), $hash, true);
                $account = new AdminAccount($account->username(), $hash, true);
            } catch (\Throwable $e) {
                // The sign-in is valid; the upgrade is retried next time.
            }
        }

        return $account;
    }
}
