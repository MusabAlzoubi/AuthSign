<?php

use console\components\SqlMigration;

/**
 * Issued-token register (one row per token, never the token or a hash of it) with per-
 * token revocation, the audit (event, at) index, and the last sign-in of each account.
 */
class m261220_000007_authsign_tokens_dashboard extends SqlMigration
{
    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `issued_tokens` (
                `jti`           VARCHAR(64)   NOT NULL,
                `client_id`     VARCHAR(100)  NOT NULL,
                `scope`         TEXT          NOT NULL,             -- granted scopes, space-delimited
                `issued_at`     INT UNSIGNED  NOT NULL,             -- unix ts (iat)
                `expires_at`    INT UNSIGNED  NOT NULL,             -- unix ts (exp)
                `ip`            VARCHAR(45)   NULL,                 -- caller IP as the issuer resolved it
                `revoked_at`    INT UNSIGNED  NULL,
                `revoked_by`    VARCHAR(190)  NULL,                 -- dashboard username
                `revoke_reason` VARCHAR(190)  NULL,
                PRIMARY KEY (`jti`),
                KEY `idx_tok_issued` (`issued_at`),
                KEY `idx_tok_client_issued` (`client_id`, `issued_at`),
                KEY `idx_tok_expires` (`expires_at`),
                KEY `idx_tok_revoked` (`revoked_at`, `expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL,
            <<<'SQL'
            ALTER TABLE `audit_log` ADD INDEX `idx_audit_event_at` (`event`, `at`)
            SQL,
            <<<'SQL'
            ALTER TABLE `admin_users` ADD COLUMN `last_login_at` INT UNSIGNED NULL AFTER `role`
            SQL,
        ];
    }
}
