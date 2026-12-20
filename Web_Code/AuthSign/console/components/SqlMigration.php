<?php

declare(strict_types=1);

namespace console\components;

use yii\db\Migration;

/**
 * Base for the AuthSign schema migrations (console/migrations). Each migration
 * carries its own MySQL DDL in statements(), written exactly as the tables must be
 * created (column types, charset, index names), so the schema has one definition:
 * the migrations. console/tests/_data/schema-mysql8.sql is the schema they build,
 * checked by console/tests/ConsoleCommandsTest.php.
 *
 * Safe to re-run on a database whose tables were created before the migration
 * history existed: CREATE TABLE uses IF NOT EXISTS, an ALTER TABLE … ADD COLUMN is
 * skipped when the column exists and an ALTER TABLE … ADD INDEX when the index exists.
 *
 * Rolling back is refused: every table holds production state (clients, keys,
 * audit trail) that a down() would destroy.
 */
abstract class SqlMigration extends Migration
{
    /** @return string[] the DDL statements of this migration, in order */
    abstract public static function statements(): array;

    public function safeUp()
    {
        foreach (static::statements() as $sql) {
            if (preg_match('/^ALTER\s+TABLE\s+`?(\w+)`?\s+ADD\s+COLUMN\s+`?(\w+)`?/i', $sql, $m) === 1) {
                $schema = $this->db->getTableSchema($m[1], true);
                if ($schema !== null && $schema->getColumn($m[2]) !== null) {
                    echo "    > column {$m[1]}.{$m[2]} already exists, skipped\n";
                    continue;
                }
            }
            if (preg_match('/^ALTER\s+TABLE\s+`?(\w+)`?\s+ADD\s+(?:INDEX|KEY)\s+`?(\w+)`?/i', $sql, $m) === 1) {
                $exists = $this->db->createCommand(
                    'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i',
                    [':t' => $m[1], ':i' => $m[2]]
                )->queryScalar();
                if ((int) $exists > 0) {
                    echo "    > index {$m[1]}.{$m[2]} already exists, skipped\n";
                    continue;
                }
            }
            $this->execute($sql);
        }
    }

    public function safeDown()
    {
        echo '    > ' . static::class . " cannot be reverted: it would drop production data.\n";

        return false;
    }
}
