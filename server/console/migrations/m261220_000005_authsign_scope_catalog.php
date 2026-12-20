<?php

use console\migrations\SqlFileMigration;

/** scope_catalog (migrations/005_scope_catalog.sql). */
class m261220_000005_authsign_scope_catalog extends SqlFileMigration
{
    protected function file(): string
    {
        return '005_scope_catalog.sql';
    }
}
