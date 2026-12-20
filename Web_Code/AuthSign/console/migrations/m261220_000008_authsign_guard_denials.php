<?php

use console\components\SqlMigration;

/**
 * Denials reported by the API guards (optional deny reporting): only the listed fields,
 * never a token, header, query string or body.
 */
class m261220_000008_authsign_guard_denials extends SqlMigration
{
    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `guard_denials` (
                `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `at`             INT UNSIGNED  NOT NULL,             -- unix ts, when the guard denied
                `received_at`    INT UNSIGNED  NOT NULL,             -- unix ts, when the issuer stored it
                `reporter`       VARCHAR(100)  NOT NULL,             -- reporting client id
                `api`            VARCHAR(64)   NOT NULL DEFAULT '',
                `api_version`    VARCHAR(32)   NOT NULL DEFAULT '',
                `client_id`      VARCHAR(100)  NULL,                 -- verified caller, else NULL
                `reason`         VARCHAR(32)   NOT NULL,             -- missing_token, insufficient_scope, …
                `route`          VARCHAR(190)  NOT NULL,             -- framework route key, never a URL
                `method`         VARCHAR(10)   NOT NULL,
                `required_scope` VARCHAR(190)  NULL,
                `ip`             VARCHAR(45)   NULL,
                `jti`            VARCHAR(64)   NULL,                 -- verified caller's token id, else NULL
                PRIMARY KEY (`id`),
                KEY `idx_gd_at` (`at`),
                KEY `idx_gd_client_at` (`client_id`, `at`),
                KEY `idx_gd_route_at` (`route`, `at`),
                KEY `idx_gd_reason_at` (`reason`, `at`),
                KEY `idx_gd_ip_at` (`ip`, `at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL,
        ];
    }
}
