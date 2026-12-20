<?php

use console\components\TableMigration;

/** The register of issued tokens: the jti only, never the token itself. */
class m261220_000009_create_issued_tokens extends TableMigration
{
    public function safeUp()
    {
        $this->createTable('{{%issued_tokens}}', [
            'jti'           => $this->string(64)->notNull(),
            'client_id'     => $this->string(100)->notNull(),
            'scope'         => $this->text()->notNull(),                // granted scopes, space-delimited
            'issued_at'     => $this->integer()->unsigned()->notNull(), // unix ts (iat)
            'expires_at'    => $this->integer()->unsigned()->notNull(), // unix ts (exp)
            'ip'            => $this->string(45),                       // caller IP as the issuer resolved it
            'revoked_at'    => $this->integer()->unsigned(),
            'revoked_by'    => $this->string(190),                      // dashboard username
            'revoke_reason' => $this->string(190),
            'PRIMARY KEY ([[jti]])',
        ], self::TABLE_OPTIONS);
        $this->createIndex('idx_tok_issued', '{{%issued_tokens}}', 'issued_at');
        $this->createIndex('idx_tok_client_issued', '{{%issued_tokens}}', ['client_id', 'issued_at']);
        $this->createIndex('idx_tok_expires', '{{%issued_tokens}}', 'expires_at');
        $this->createIndex('idx_tok_revoked', '{{%issued_tokens}}', ['revoked_at', 'expires_at']);
    }
}
