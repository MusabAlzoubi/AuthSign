<?php

use console\components\SqlMigration;

/**
 * Per-route scope overrides (exported to the guard) and the URL-rule route map that
 * links catalog URLs to guard routes.
 */
class m261220_000006_authsign_scope_overrides extends SqlMigration
{
    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `scope_overrides` (
                `route`      VARCHAR(190)  NOT NULL,
                `scope`      VARCHAR(100)  NULL,
                `reason`     VARCHAR(190)  NOT NULL DEFAULT '',
                `created_by` VARCHAR(100)  NOT NULL,
                `created_at` INT UNSIGNED  NOT NULL,
                PRIMARY KEY (`route`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `scope_route_map` (
                `id`      INT UNSIGNED  NOT NULL AUTO_INCREMENT,
                `version` VARCHAR(20)   NOT NULL,               -- API version directory, e.g. v1, v1_0_1
                `verb`    VARCHAR(10)   NOT NULL,               -- GET, POST …
                `pattern` VARCHAR(300)  NOT NULL,               -- URL rule pattern, e.g. Orders/removeItem
                `route`   VARCHAR(190)  NOT NULL,               -- Yii route, e.g. orders/item/remove-item
                PRIMARY KEY (`id`),
                KEY `idx_route_lookup` (`version`, `verb`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL,
        ];
    }
}
