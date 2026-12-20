<?php

use console\components\TableMigration;

/** The API's modules and endpoints, imported from its OpenAPI document (one row per module). */
class m261220_000006_create_scope_catalog extends TableMigration
{
    public function safeUp()
    {
        $this->createTable('{{%scope_catalog}}', [
            'module'      => $this->string(64)->notNull(),              // e.g. orders (orders:read / orders:write)
            'name'        => $this->string(190)->notNull(),             // display name / tag
            'description' => $this->text(),
            'endpoints'   => 'MEDIUMTEXT NOT NULL',                     // JSON: method, path, summary, version, route, scope
            'source'      => $this->string(255)->notNull(),             // e.g. upload:swagger.json
            'imported_at' => $this->integer()->unsigned()->notNull(),   // unix ts of the import
            'PRIMARY KEY ([[module]])',
        ], self::TABLE_OPTIONS);
    }
}
