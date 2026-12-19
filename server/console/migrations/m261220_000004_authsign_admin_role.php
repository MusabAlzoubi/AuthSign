<?php

use console\migrations\SqlFileMigration;

/** admin_users.role (migrations/004_admin_role.sql). */
class m261220_000004_authsign_admin_role extends SqlFileMigration
{
    protected function file(): string
    {
        return '004_admin_role.sql';
    }
}
