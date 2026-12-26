<?php

use yii\db\Migration;

/**
 * Checks of the connections without a run (EngineCheck): when each was asked last and how it ended, the money left where the connection is
 * paid in advance, the warning about it already given. The index — for the figures of a connection: its runs closed since a moment.
 */
class m261231_150000_ai_engine_check extends Migration
{
    private const TABLE = '{{%cms_ai_engine_check}}';
    private const RUN = '{{%cms_ai_run}}';
    private const INDEX = 'ai_run_engine_finished';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::TABLE, true) === null) {
            $this->createTable(self::TABLE, [
                'engine' => 'VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
                'status' => 'VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT "ok, unsupported, failed, busy"',
                'reason' => 'VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL',
                'checked_at' => $this->integer()->notNull(),
                'balance' => $this->string(500)->comment('JSON: available, amounts [currency => amount]'),
                'balance_at' => $this->integer(),
                'told_level' => $this->smallInteger()->notNull()->defaultValue(0)->comment('0 - nothing told, 1 - little money, 2 - none'),
                'is_talk' => $this->boolean()->notNull()->defaultValue(0)->comment('Talks with guests spend the same account'),
                'PRIMARY KEY (engine)',
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
        }
        if (!$this->indexed()) {
            $this->createIndex(self::INDEX, self::RUN, ['engine', 'finished_at']);
        }
    }

    public function safeDown()
    {
        if ($this->indexed()) {
            $this->dropIndex(self::INDEX, self::RUN);
        }
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            $this->dropTable(self::TABLE);
        }
    }

    private function indexed(): bool
    {
        return (bool)$this->db->createCommand('SHOW INDEX FROM ' . self::RUN . ' WHERE Key_name = :n', [':n' => self::INDEX])->queryOne();
    }
}
