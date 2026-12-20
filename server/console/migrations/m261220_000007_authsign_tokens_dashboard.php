<?php

use console\migrations\SqlFileMigration;

/** issued_tokens, audit_log (event, at) index, admin_users.last_login_at (migrations/007_tokens_dashboard.sql). */
class m261220_000007_authsign_tokens_dashboard extends SqlFileMigration
{
    protected function file(): string
    {
        return '007_tokens_dashboard.sql';
    }
}
