<?php

use console\components\SqlMigration;

/**
 * When a signing key was retired, so it stays in the JWKS for a grace window (max token
 * TTL + leeway) and no longer. Existing retired rows get NULL (already unpublished).
 */
class m261220_000003_authsign_key_retired_at extends SqlMigration
{
    public static function statements(): array
    {
        return [
            <<<'SQL'
            ALTER TABLE `signing_keys` ADD COLUMN `retired_at` INT UNSIGNED NULL AFTER `status`
            SQL,
        ];
    }
}
