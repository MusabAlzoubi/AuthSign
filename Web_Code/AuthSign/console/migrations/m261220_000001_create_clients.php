<?php

use console\components\TableMigration;

/** The registered calling applications and their allowed scopes. */
class m261220_000001_create_clients extends TableMigration
{
    public function safeUp()
    {
        $this->createTable('{{%clients}}', [
            'id'             => $this->string(100)->notNull(),          // client_id, e.g. orders-app
            'name'           => $this->string(190)->notNull(),
            'owner'          => $this->string(190),                     // team/person responsible
            'status'         => $this->string(20)->notNull()->defaultValue('active'), // active | disabled
            'allowed_scopes' => $this->text()->notNull(),               // space-delimited: orders:read orders/item/view
            'token_ttl'      => $this->integer()->unsigned()->notNull()->defaultValue(600),
            'revoked_before' => $this->integer()->unsigned(),           // unix ts; tokens issued at/before it are rejected
            'created_at'     => $this->dateTime()->notNull(),
            'updated_at'     => $this->dateTime()->notNull(),
            'PRIMARY KEY ([[id]])',
        ], self::TABLE_OPTIONS);
    }
}
