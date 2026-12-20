<?php

use console\migrations\SqlFileMigration;

/** signing_keys.retired_at (migrations/003_key_retired_at.sql). */
class m261220_000003_authsign_key_retired_at extends SqlFileMigration
{
    protected function file(): string
    {
        return '003_key_retired_at.sql';
    }
}
