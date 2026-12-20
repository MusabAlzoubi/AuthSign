<?php

use console\migrations\SqlFileMigration;

/** scope_overrides + scope_route_map (migrations/006_scope_overrides.sql). */
class m261220_000006_authsign_scope_overrides extends SqlFileMigration
{
    protected function file(): string
    {
        return '006_scope_overrides.sql';
    }
}
