<?php

use console\migrations\SqlFileMigration;

/** guard_denials: denials reported by the API guards (migrations/008_guard_denials.sql). */
class m261220_000008_authsign_guard_denials extends SqlFileMigration
{
    protected function file(): string
    {
        return '008_guard_denials.sql';
    }
}
