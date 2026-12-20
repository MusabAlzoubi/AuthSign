<?php

declare(strict_types=1);

namespace AuthSign\Admin;

/**
 * Optional capability of an {@see AdminStore}: list the dashboard accounts and record
 * sign-ins, for the "Admin users" page. Kept out of {@see AdminStore} so custom store
 * implementations keep working. The PDO store needs migration m261220_000007_authsign_tokens_dashboard (last_login_at).
 */
interface AdminDirectory
{
    /**
     * @return array<int,array<string,mixed>> sorted by username: username, enabled(bool),
     *   role, created_at(int|null), last_login_at(int|null)
     */
    public function listAdmins(): array;

    public function recordLogin(string $username, int $at): void;
}
