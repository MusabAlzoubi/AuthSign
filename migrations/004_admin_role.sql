-- AuthSign: a role per admin account (run after 003). MySQL 5.7+/8.0.
-- admin  = full access; viewer = read-only dashboard access.
-- Existing accounts become 'admin', so nobody loses rights on upgrade.
-- Only the Yii2 dashboard (server/) reads this column; the legacy public/admin panel ignores it.

ALTER TABLE `admin_users` ADD COLUMN `role` VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER `status`;
