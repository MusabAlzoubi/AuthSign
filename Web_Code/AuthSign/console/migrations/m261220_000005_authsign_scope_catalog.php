<?php

use console\components\SqlMigration;

/**
 * The scope catalog behind the dashboard's scope picker: one row per module with its
 * endpoints as JSON, filled by an import of the API's OpenAPI document. The issuer and
 * the guard never read it.
 */
class m261220_000005_authsign_scope_catalog extends SqlMigration
{
    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `scope_catalog` (
                `module`      VARCHAR(64)   NOT NULL,               -- e.g. orders (scopes orders:read / orders:write)
                `name`        VARCHAR(190)  NOT NULL,               -- display name / tag, e.g. Orders
                `description` TEXT          NULL,
                `endpoints`   MEDIUMTEXT    NOT NULL,               -- JSON array, see above
                `source`      VARCHAR(255)  NOT NULL,               -- e.g. upload:swagger.json
                `imported_at` INT UNSIGNED  NOT NULL,               -- unix ts of the import
                PRIMARY KEY (`module`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL,
        ];
    }
}
