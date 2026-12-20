<?php

use console\components\TableMigration;

/** Dashboard accounts (admin or viewer). The seeder creates the first ones: ./yii seeder/admins */
class m261220_000005_create_admin_users extends TableMigration
{
    public function safeUp()
    {
        $this->createTable('{{%admin_users}}', [
            'username'      => $this->string(190)->notNull(),
            'password_hash' => $this->string(255)->notNull(),           // password_hash() digest
            'status'        => $this->string(20)->notNull()->defaultValue('active'), // active | disabled
            'role'          => $this->string(20)->notNull()->defaultValue('admin'),  // admin | viewer
            'last_login_at' => $this->integer()->unsigned(),            // unix ts of the last sign-in
            'created_at'    => $this->dateTime()->notNull(),
            'PRIMARY KEY ([[username]])',
        ], self::TABLE_OPTIONS);
    }
}
