<?php

use console\components\SqlMigration;

/**
 * A role per dashboard account: admin (full access) or viewer (read only). Existing
 * accounts become admin.
 */
class m261220_000004_authsign_admin_role extends SqlMigration
{
    public static function statements(): array
    {
        return [
            <<<'SQL'
            ALTER TABLE `admin_users` ADD COLUMN `role` VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER `status`
            SQL,
        ];
    }
}
