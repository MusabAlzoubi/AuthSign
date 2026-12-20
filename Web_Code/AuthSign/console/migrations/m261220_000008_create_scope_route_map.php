<?php

use console\components\TableMigration;

/** The API's URL rules (verb + pattern) linked to guard routes. */
class m261220_000008_create_scope_route_map extends TableMigration
{
    public function safeUp()
    {
        $this->createTable('{{%scope_route_map}}', [
            'id'      => $this->primaryKey()->unsigned(),
            'version' => $this->string(20)->notNull(),                  // API version directory, e.g. v1
            'verb'    => $this->string(10)->notNull(),                  // GET, POST …
            'pattern' => $this->string(300)->notNull(),                 // URL rule pattern, e.g. Orders/removeItem
            'route'   => $this->string(190)->notNull(),                 // Yii route, e.g. orders/item/remove-item
        ], self::TABLE_OPTIONS);
        $this->createIndex('idx_route_lookup', '{{%scope_route_map}}', ['version', 'verb']);
    }
}
