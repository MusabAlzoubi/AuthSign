<?php

use console\migrations\SqlFileMigration;

/** Clients, secrets, signing keys, audit log (migrations/001_init.sql). */
class m261220_000001_authsign_init extends SqlFileMigration
{
    protected function file(): string
    {
        return '001_init.sql';
    }
}
