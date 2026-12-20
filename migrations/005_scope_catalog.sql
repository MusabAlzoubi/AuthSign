-- AuthSign: the scope catalog shown by the dashboard's scope picker (run after 004). MySQL 5.7+/8.0.
-- One row per module (the first route segment, lowercased, as the ScopeMapper sees it), with
-- its endpoints as JSON: [{version, method, path, summary, description, scope, tags, deprecated}].
-- Filled by an import of the API's OpenAPI document (dashboard or ./yii scope-catalog/import);
-- an import replaces every row. Informational only: the issuer and the guard never read it.

CREATE TABLE IF NOT EXISTS `scope_catalog` (
    `module`      VARCHAR(64)   NOT NULL,               -- e.g. orders (scopes orders:read / orders:write)
    `name`        VARCHAR(190)  NOT NULL,               -- display name / tag, e.g. Orders
    `description` TEXT          NULL,
    `endpoints`   MEDIUMTEXT    NOT NULL,               -- JSON array, see above
    `source`      VARCHAR(255)  NOT NULL,               -- e.g. upload:swagger.json
    `imported_at` INT UNSIGNED  NOT NULL,               -- unix ts of the import
    PRIMARY KEY (`module`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
