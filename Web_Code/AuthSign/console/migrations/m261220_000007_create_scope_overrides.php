<?php

use console\components\TableMigration;

/** Per-route scope overrides, shared by the guard and the catalog. */
class m261220_000007_create_scope_overrides extends TableMigration
{
    public function safeUp()
    {
        $this->createTable('{{%scope_overrides}}', [
            'route'      => $this->string(190)->notNull(),              // guard route key, e.g. orders/item/remove-item
            'scope'      => $this->string(100),                         // NULL = reviewed, keep the verb rule
            'reason'     => $this->string(190)->notNull()->defaultValue(''),
            'created_by' => $this->string(100)->notNull(),
            'created_at' => $this->integer()->unsigned()->notNull(),
            'PRIMARY KEY ([[route]])',
        ], self::TABLE_OPTIONS);
    }
}
