-- AuthSign: issued-token register, per-token revocation, dashboard indexes (run after 006).
-- MySQL 5.7+/8.0.
--
-- issued_tokens: one row per token the issuer hands out, written before the token is
--   returned (fail closed). NEVER the token string or any hash of it: the jti cannot be
--   replayed. revoked_at/revoked_by/revoke_reason are set by a per-token revoke in the
--   dashboard; unexpired revoked jtis are published to the guards in /oauth/revocations.
--   Expired rows are deleted by ./yii cleanup/tokens (AUTH_TOKEN_RETENTION_DAYS).
-- audit_log (event, at): bounded-window counts for the dashboard and the failures page.
-- admin_users.last_login_at: shown on the Admin users page.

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `audit_log` ADD INDEX `idx_audit_event_at` (`event`, `at`);

ALTER TABLE `admin_users` ADD COLUMN `last_login_at` INT UNSIGNED NULL AFTER `role`;
