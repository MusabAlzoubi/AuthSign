<?php

use console\components\TableMigration;

/** Denials reported by the API guards (optional deny reporting). */
class m261220_000010_create_guard_denials extends TableMigration
{
    public function safeUp()
    {
        $this->createTable('{{%guard_denials}}', [
            'id'             => $this->bigPrimaryKey()->unsigned(),
            'at'             => $this->integer()->unsigned()->notNull(), // unix ts, when the guard denied
            'received_at'    => $this->integer()->unsigned()->notNull(), // unix ts, when the issuer stored it
            'reporter'       => $this->string(100)->notNull(),           // reporting client id
            'api'            => $this->string(64)->notNull()->defaultValue(''),
            'api_version'    => $this->string(32)->notNull()->defaultValue(''),
            'client_id'      => $this->string(100),                      // verified caller, else NULL
            'reason'         => $this->string(32)->notNull(),            // missing_token, insufficient_scope, …
            'route'          => $this->string(190)->notNull(),           // framework route key, never a URL
            'method'         => $this->string(10)->notNull(),
            'required_scope' => $this->string(190),
            'ip'             => $this->string(45),
            'jti'            => $this->string(64),                       // verified caller's token id, else NULL
        ], self::TABLE_OPTIONS);
        $this->createIndex('idx_gd_at', '{{%guard_denials}}', 'at');
        $this->createIndex('idx_gd_client_at', '{{%guard_denials}}', ['client_id', 'at']);
        $this->createIndex('idx_gd_route_at', '{{%guard_denials}}', ['route', 'at']);
        $this->createIndex('idx_gd_reason_at', '{{%guard_denials}}', ['reason', 'at']);
        $this->createIndex('idx_gd_ip_at', '{{%guard_denials}}', ['ip', 'at']);
    }
}
