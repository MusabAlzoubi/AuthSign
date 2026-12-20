-- AuthSign: per-route scope overrides and the URL-rule route map (run after 005). MySQL 5.7+/8.0.
-- scope_overrides: Yii route as the API guard sees it ($action->getUniqueId(), lowercased,
--   e.g. orders/item/remove-item) => required scope. scope NULL = reviewed, keep the verb
--   rule. Edited in the dashboard and exported to the API's ClientTokenFilter scopeOverrides.
-- scope_route_map: the API's urlManager rules ('GET orders/removeItem' => 'adt/admission/…')
--   so catalog URL paths can be linked to guard routes. Filled by ./yii scope-catalog/routes.

CREATE TABLE IF NOT EXISTS `scope_overrides` (
    `route`      VARCHAR(190)  NOT NULL,
    `scope`      VARCHAR(100)  NULL,
    `reason`     VARCHAR(190)  NOT NULL DEFAULT '',
    `created_by` VARCHAR(100)  NOT NULL,
    `created_at` INT UNSIGNED  NOT NULL,
    PRIMARY KEY (`route`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `scope_route_map` (
    `id`      INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `version` VARCHAR(20)   NOT NULL,               -- API version directory, e.g. v1, v1_0_1
    `verb`    VARCHAR(10)   NOT NULL,               -- GET, POST …
    `pattern` VARCHAR(300)  NOT NULL,               -- URL rule pattern, e.g. orders/removeItem
    `route`   VARCHAR(190)  NOT NULL,               -- Yii route, e.g. orders/item/remove-item
    PRIMARY KEY (`id`),
    KEY `idx_route_lookup` (`version`, `verb`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
