-- AuthSign admin panel schema (run after 001_init.sql). MySQL 5.7+/8.0.

CREATE TABLE IF NOT EXISTS `admin_users` (
    `username`      VARCHAR(190) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,            -- password_hash() digest (bcrypt/argon)
    `status`        VARCHAR(20)  NOT NULL DEFAULT 'active', -- active | disabled
    `created_at`    DATETIME     NOT NULL,
    PRIMARY KEY (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The admin panel records who made each change. Add an actor column to the audit log.
ALTER TABLE `audit_log` ADD COLUMN `actor` VARCHAR(190) NULL AFTER `event`;
