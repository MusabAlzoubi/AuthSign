<?php

use console\components\SqlMigration;

/**
 * Dashboard accounts, and the actor of each change in the audit log.
 */
class m261220_000002_authsign_admin extends SqlMigration
{
    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `admin_users` (
                `username`      VARCHAR(190) NOT NULL,
                `password_hash` VARCHAR(255) NOT NULL,            -- password_hash() digest (bcrypt/argon)
                `status`        VARCHAR(20)  NOT NULL DEFAULT 'active', -- active | disabled
                `created_at`    DATETIME     NOT NULL,
                PRIMARY KEY (`username`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL,
            <<<'SQL'
            ALTER TABLE `audit_log` ADD COLUMN `actor` VARCHAR(190) NULL AFTER `event`
            SQL,
        ];
    }
}
