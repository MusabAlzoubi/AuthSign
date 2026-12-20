<?php

use console\migrations\SqlFileMigration;

/** Admin accounts and the audit actor column (migrations/002_admin.sql). */
class m261220_000002_authsign_admin extends SqlFileMigration
{
    protected function file(): string
    {
        return '002_admin.sql';
    }
}
