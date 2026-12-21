<?php

use yii\db\Migration;

/**
 * Tables of SkeekS AI keep people's texts and the engines' answers: emoji are 4-byte characters that a utf8 column
 * refuses («Incorrect string value … cms_ai_chat_message.text»). The early migrations created their tables without
 * table options, so on a database whose default is utf8 they came out utf8 (skeeks.com, 21.12.2026).
 *
 * Only columns in utf8 (utf8mb3) are changed, each keeping its type, NULL, DEFAULT and COMMENT; ascii columns (keys,
 * hashes) and binary ones stay as they are. The table's default becomes utf8mb4 so later columns follow it. A table
 * already in utf8mb4 is skipped: on a database fixed by hand the same way the migration does nothing.
 */
class m261221_120000_ai_utf8mb4 extends Migration
{
    public function safeUp()
    {
        if ($this->db->driverName !== 'mysql') {
            return true;
        }
        $db = $this->db;
        // MariaDB 10.2.7+ reports a default literal quoted ('x'), NULL as the word NULL; MySQL and older MariaDB — the bare value.
        $version = (string)$db->createCommand('SELECT VERSION()')->queryScalar();
        $quotedDefaults = stripos($version, 'mariadb') !== false && version_compare(preg_replace('/-.*/', '', $version), '10.2.7', '>=');
        $prefix = strtr($db->schema->getRawTableName('{{%cms_ai_}}'), ['\\' => '\\\\', '_' => '\\_', '%' => '\\%']);
        $tables = $db->createCommand("SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE :prefix ORDER BY TABLE_NAME",
            [':prefix' => $prefix . '%'])->queryAll();

        foreach ($tables as $table) {
            $name = $table['TABLE_NAME'];
            $columns = $db->createCommand("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT, COLLATION_NAME, EXTRA
                FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
                AND CHARACTER_SET_NAME IN ('utf8', 'utf8mb3') ORDER BY ORDINAL_POSITION", [':table' => $name])->queryAll();
            $tableDone = stripos((string)$table['TABLE_COLLATION'], 'utf8mb4') === 0;
            if ($tableDone && !$columns) {
                continue;
            }

            $parts = [];
            if (!$tableDone) {
                $parts[] = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
            }
            foreach ($columns as $column) {
                if (stripos((string)$column['EXTRA'], 'generated') !== false) {
                    continue;
                }
                $parts[] = 'MODIFY ' . $db->quoteColumnName($column['COLUMN_NAME']) . ' ' . $this->definition($column, $quotedDefaults);
            }
            echo "    > $name: " . count($columns) . " utf8 column(s) to utf8mb4\n";
            $this->execute('ALTER TABLE ' . $db->quoteTableName($name) . ' ' . implode(', ', $parts));
        }

        return true;
    }

    public function safeDown()
    {
        // Emoji written since cannot go back to utf8: the tables stay utf8mb4.
        return true;
    }

    /**
     * The same column in utf8mb4: a binary collation stays binary, any other becomes utf8mb4_unicode_ci.
     */
    private function definition(array $column, bool $quotedDefaults): string
    {
        $collation = preg_match('/_bin$/', (string)$column['COLLATION_NAME']) ? 'utf8mb4_bin' : 'utf8mb4_unicode_ci';
        $sql = $column['COLUMN_TYPE'] . " CHARACTER SET utf8mb4 COLLATE $collation";
        $sql .= $column['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL';
        $default = $column['COLUMN_DEFAULT'];
        if ($quotedDefaults) {
            if ($default !== null && $default !== 'NULL') {
                $sql .= ' DEFAULT ' . $default;
            }
        } elseif ($default !== null) {
            $sql .= ' DEFAULT ' . $this->db->quoteValue($default);
        }
        if ((string)$column['COLUMN_COMMENT'] !== '') {
            $sql .= ' COMMENT ' . $this->db->quoteValue($column['COLUMN_COMMENT']);
        }

        return $sql;
    }
}
