-- AuthSign: denials reported by the API guards (run after 007). MySQL 5.7+/8.0.
--
-- guard_denials: one row per denied API request that a guard with the optional
--   DenyReporter sent to POST /guard/events. Only the fields listed below: never a
--   token, header value, query string or body. client_id and jti are filled only
--   when the caller's token verified at the guard. reporter is the client that sent
--   the batch (its own client_credentials token, scope authsign/guard/report).
--   Rows older than AUTH_GUARD_EVENTS_RETENTION_DAYS are deleted by ./yii cleanup/tokens.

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
