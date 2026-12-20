<?php

use console\components\SqlMigration;

/**
 * Clients, client secrets, signing keys and the audit log. No token is ever stored.
 */
class m261220_000001_authsign_init extends SqlMigration
{
    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `clients` (
                `id`             VARCHAR(100)  NOT NULL,            -- client_id, e.g. orders-app
                `name`           VARCHAR(190)  NOT NULL,
                `owner`          VARCHAR(190)  NULL,                -- team/person responsible
                `status`         VARCHAR(20)   NOT NULL DEFAULT 'active', -- active | disabled
                `allowed_scopes` TEXT          NOT NULL,            -- space-delimited, e.g. "orders:read stock:write"
                `token_ttl`      INT UNSIGNED  NOT NULL DEFAULT 600,
                `revoked_before` INT UNSIGNED  NULL,                -- unix ts; tokens issued at/before this are rejected
                `created_at`     DATETIME      NOT NULL,
                `updated_at`     DATETIME      NOT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `client_secrets` (
                `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `client_id`     VARCHAR(100)    NOT NULL,
                `secret_sha256` CHAR(64)        NOT NULL,           -- SHA-256 of a 256-bit random secret
                `label`         VARCHAR(100)    NULL,               -- e.g. "rotated 2026-12"
                `expires_at`    INT UNSIGNED    NULL,               -- NULL = no expiry; allows 2 active during rotation
                `created_at`    DATETIME        NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_secret_client` (`client_id`),
                CONSTRAINT `fk_secret_client` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `signing_keys` (
                `kid`        VARCHAR(100) NOT NULL,
                `public_jwk` TEXT         NOT NULL,                 -- the public JWK JSON (kty/crv/x/y/kid/alg/use)
                `status`     VARCHAR(20)  NOT NULL DEFAULT 'next',  -- next | active | retired
                `created_at` DATETIME     NOT NULL,
                PRIMARY KEY (`kid`),
                KEY `idx_key_status` (`status`)
                -- Private keys are NOT stored here: the active private key is provided via
                -- a file named by AUTH_SIGNING_KEY_FILE, with AUTH_SIGNING_KID.
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `audit_log` (
                `id`        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `event`     VARCHAR(60)     NOT NULL,               -- token_issued | token_denied | client_created | key_rotated ...
                `client_id` VARCHAR(100)    NULL,
                `ip`        VARCHAR(45)     NULL,
                `jti`       VARCHAR(64)     NULL,
                `reason`    VARCHAR(190)    NULL,                    -- never a secret, token or header value
                `at`        DATETIME        NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_audit_client` (`client_id`),
                KEY `idx_audit_at` (`at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL,
        ];
    }
}
