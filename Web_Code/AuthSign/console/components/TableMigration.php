<?php

declare(strict_types=1);

namespace console\components;

use yii\db\Migration;

/**
 * Base for the AuthSign schema migrations (console/migrations): one migration per
 * table, written with the Yii schema builder in its final form.
 * console/tests/_data/schema-mysql8.sql is the schema they build, checked by
 * console/tests/ConsoleCommandsTest.php.
 *
 * Rolling back is refused: every table holds production state (clients, keys,
 * audit trail) that a down() would destroy.
 */
abstract class TableMigration extends Migration
{
    /** MySQL table options shared by every table. */
    protected const TABLE_OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    public function safeDown()
    {
        echo '    > ' . static::class . " cannot be reverted: it would drop production data.\n";

        return false;
    }
}
