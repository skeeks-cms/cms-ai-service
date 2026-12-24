<?php

use yii\db\Migration;

/**
 * Limits of the engines' connections (platform-plan crm/ai-client.md, «Остаток лимита подписок в CRM»): the last known state of every period of every
 * connection, and `period` 0 — a refusal because of a spent limit, of the whole connection or of one model. The journal: refusals and who has lifted them.
 */
class m261227_120000_ai_engine_limits extends Migration
{
    private const TABLE = '{{%cms_ai_engine_limit}}';
    private const LOG = '{{%cms_ai_engine_limit_log}}';

    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        if ($this->db->getTableSchema(self::LOG, true) === null) {
            $this->createTable(self::LOG, [
                'id' => $this->primaryKey(),
                'engine' => 'VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
                'model' => $this->string(100)->notNull()->defaultValue('')->comment('Empty - the whole connection'),
                'event' => 'VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT "refused, opened, lifted"',
                'user_id' => $this->integer()->comment('Who has lifted it'),
                'run_id' => $this->integer(),
                'created_at' => $this->integer()->notNull(),
                'KEY ai_engine_limit_log_event (engine, event, created_at)',
            ], $options);
        }
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            return;
        }
        $this->createTable(self::TABLE, [
            'id' => $this->primaryKey(),
            'engine' => 'VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
            'period' => $this->integer()->notNull()->comment('Minutes of the period, 0 - a refusal'),
            'model' => $this->string(100)->notNull()->defaultValue('')->comment('Of a refusal: empty - the whole connection'),
            'unchosen' => $this->boolean()->notNull()->defaultValue(0)->comment('Closes chats without a chosen model as well'),
            'used_percent' => $this->decimal(4, 1)->notNull(),
            'resets_at' => $this->integer()->comment('NULL - not known'),
            'received_at' => $this->integer()->notNull(),
            'warned_at' => $this->integer()->comment('Administrators were warned in this period'),
            'spent_at' => $this->integer()->comment('Administrators were told that it is spent'),
            'UNIQUE KEY ai_engine_limit_period (engine, period, model)',
        ], $options);
    }

    public function safeDown()
    {
        foreach ([self::TABLE, self::LOG] as $table) {
            if ($this->db->getTableSchema($table, true) !== null) {
                $this->dropTable($table);
            }
        }
    }
}
