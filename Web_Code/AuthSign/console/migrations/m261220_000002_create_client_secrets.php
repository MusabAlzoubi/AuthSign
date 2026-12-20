<?php

use console\components\TableMigration;

/** SHA-256 digests of client secrets (two may be active during a rotation). */
class m261220_000002_create_client_secrets extends TableMigration
{
    public function safeUp()
    {
        $this->createTable('{{%client_secrets}}', [
            'id'            => $this->bigPrimaryKey()->unsigned(),
            'client_id'     => $this->string(100)->notNull(),
            'secret_sha256' => $this->char(64)->notNull(),              // SHA-256 of a 256-bit random secret
            'label'         => $this->string(100),                      // e.g. "rotated 2026-12"
            'expires_at'    => $this->integer()->unsigned(),            // NULL = no expiry
            'created_at'    => $this->dateTime()->notNull(),
        ], self::TABLE_OPTIONS);
        $this->createIndex('idx_secret_client', '{{%client_secrets}}', 'client_id');
        $this->addForeignKey('fk_secret_client', '{{%client_secrets}}', 'client_id', '{{%clients}}', 'id', 'CASCADE');
    }
}
