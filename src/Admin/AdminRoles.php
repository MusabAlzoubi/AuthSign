<?php

declare(strict_types=1);

namespace AuthSign\Admin;

/**
 * Optional capability of an {@see AdminStore}: a role per admin account, so a
 * dashboard can offer read-only access. Kept out of {@see AdminStore} so custom
 * store implementations keep working unchanged.
 *
 *   - admin:  full access (the behaviour of every account before roles existed);
 *   - viewer: may look at clients, keys and the audit log, but change nothing.
 *
 * An account with no stored role is an admin, so upgrading changes nobody's rights.
 * The PDO store needs migration m261220_000004_authsign_admin_role.
 */
interface AdminRoles
{
    public const ADMIN = 'admin';
    public const VIEWER = 'viewer';
    public const ALL = [self::ADMIN, self::VIEWER];

    /** The account's role; {@see ADMIN} when none is stored. */
    public function roleOf(string $username): string;

    /**
     * @throws \InvalidArgumentException for a role outside {@see ALL}, or an unknown account
     */
    public function setRole(string $username, string $role): void;
}
