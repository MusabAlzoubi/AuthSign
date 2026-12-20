<?php

use console\components\TableMigration;

/** Issuer and dashboard events. Never a secret, token or header value. */
class m261220_000004_create_audit_log extends TableMigration
{
    public function safeUp()
    {
        $this->createTable('{{%audit_log}}', [
            'id'        => $this->bigPrimaryKey()->unsigned(),
            'event'     => $this->string(60)->notNull(),                // token_issued | token_denied | client_created …
            'actor'     => $this->string(190),                          // dashboard username, console, seeder
            'client_id' => $this->string(100),
            'ip'        => $this->string(45),
            'jti'       => $this->string(64),
            'reason'    => $this->string(190),
            'at'        => $this->dateTime()->notNull(),
        ], self::TABLE_OPTIONS);
        $this->createIndex('idx_audit_client', '{{%audit_log}}', 'client_id');
        $this->createIndex('idx_audit_at', '{{%audit_log}}', 'at');
        $this->createIndex('idx_audit_event_at', '{{%audit_log}}', ['event', 'at']);
    }
}
