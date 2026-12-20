<?php

use console\components\TableMigration;

/**
 * Public signing keys and their lifecycle. Private keys are never stored here: the
 * active one is a file named by AUTH_SIGNING_KEY_FILE, with AUTH_SIGNING_KID.
 */
class m261220_000003_create_signing_keys extends TableMigration
{
    public function safeUp()
    {
        $this->createTable('{{%signing_keys}}', [
            'kid'        => $this->string(100)->notNull(),
            'public_jwk' => $this->text()->notNull(),                   // public JWK JSON (kty/crv/x/y/kid/alg/use)
            'status'     => $this->string(20)->notNull()->defaultValue('next'), // next | active | retired
            'retired_at' => $this->integer()->unsigned(),               // unix ts; published until the grace ends
            'created_at' => $this->dateTime()->notNull(),
            'PRIMARY KEY ([[kid]])',
        ], self::TABLE_OPTIONS);
        $this->createIndex('idx_key_status', '{{%signing_keys}}', 'status');
    }
}
