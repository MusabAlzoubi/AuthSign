<?php

declare(strict_types=1);

namespace console\migrations;

use Yii;
use yii\db\Migration;

/**
 * Base for the AuthSign schema migrations. Each one applies the matching file in
 * the package's migrations/*.sql — the single source of truth for the schema —
 * so a database built by Yii and one built by running the SQL files by hand are
 * identical. Statements are made idempotent: CREATE TABLE uses IF NOT EXISTS
 * (as in the files), an ALTER TABLE … ADD COLUMN is skipped when the column
 * already exists, and an ALTER TABLE … ADD INDEX when the index already exists. So `./yii migrate` on a database already migrated with the SQL
 * files only records the history.
 */
abstract class SqlFileMigration extends Migration
{
    /** File name under the package migrations/ directory, e.g. 001_init.sql. */
    abstract protected function file(): string;

    public function safeUp()
    {
        foreach (self::statements($this->path()) as $sql) {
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
        echo "    > {$this->file()} is not reversible from the console (it would drop production data).\n";

        return false;
    }

    private function path(): string
    {
        $candidates = [
            Yii::getAlias('@authsign') . '/migrations/' . $this->file(),
            dirname(__DIR__, 4) . '/migrations/' . $this->file(), // Web_Code/AuthSign/ inside the package repo
        ];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        throw new \RuntimeException('Schema file not found: ' . $this->file());
    }

    /** @return string[] the SQL statements of a file, comments removed */
    public static function statements(string $path): array
    {
        $sql = (string) file_get_contents($path);
        $sql = (string) preg_replace('/--[^\n]*/', '', $sql);
        $out = [];
        foreach (explode(';', $sql) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $out[] = $statement;
            }
        }

        return $out;
    }
}
