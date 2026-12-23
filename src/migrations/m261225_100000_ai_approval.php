<?php

use yii\db\Migration;

/**
 * Confirmation modes of a chat and the way back of changes of the site (platform-plan crm/ai-approval.md, steps З8-1 and З8-2).
 *
 * - cms_ai_chat.approval — NULL: every change waits for the button; `auto`: ordinary changes of the project's site are done at once.
 *   approval_record — the site it was switched on for (`quick_site:5`): with another one the mode is not in force;
 * - cms_ai_run.approval — the mode the run was made in: such a run has no key of the CRM;
 * - cms_ai_chat_message.approval — messages of runs in this mode: answers of the ordinary mode never reach it;
 * - cms_ai_action — what the assistant did on the site inside its runs, with the key of the former state in the executor's store
 *   (kept until expires_at) and the fingerprints of the result: enough to bring the former state back. way, back_* — how it can be
 *   taken back and what came of it;
 * - cms_ai_run.kind — NULL: an order; `revert`: «Вернуть как было», a run without an engine, units and limits.
 *
 * The down is refused while such runs are going; finished reverts go with it: older code would count them as orders. It drops the journal: changes done on sites stay, the way back to the former
 * states is lost.
 */
class m261225_100000_ai_approval extends Migration
{
    private const COLUMNS = ['{{%cms_ai_chat}}' => ['approval' => 8, 'approval_record' => 64], '{{%cms_ai_run}}' => ['approval' => 8, 'kind' => 16], '{{%cms_ai_chat_message}}' => ['approval' => 8]];

    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        $ascii = static fn(int $size, string $more = 'NOT NULL') => "VARCHAR($size) CHARACTER SET ascii COLLATE ascii_bin $more";
        foreach (self::COLUMNS as $table => $columns) {
            $schema = $this->db->getTableSchema($table, true);
            foreach ($columns as $name => $size) {
                if ($schema->getColumn($name) === null) {
                    $this->addColumn($table, $name, $ascii($size, 'NULL'));
                }
            }
        }
        if ($this->db->getTableSchema('{{%cms_ai_action}}', true) === null) {
            $this->createTable('{{%cms_ai_action}}', [
                'id' => $this->primaryKey(),
                'run_id' => $this->integer()->notNull(),
                'chat_id' => $this->integer()->notNull(),
                'ref' => $ascii(64) . " COMMENT 'The executor''s name of the action: done once'",
                'record' => $ascii(64) . " COMMENT 'The site: kind and number'",
                'url' => $this->string(255)->notNull()->defaultValue('')->comment('Address of the site for people'),
                'tool' => $ascii(64),
                'object_type' => $ascii(32, 'NULL'),
                'object_id' => $this->integer(),
                'title' => $this->string(500)->notNull()->defaultValue(''),
                'path' => $this->string(1000),
                'state' => $ascii(16),
                'reason' => $this->string(1000),
                'before_key' => $ascii(100, 'NULL') . " COMMENT 'The former state in the executor''s store'",
                'wanted' => $this->text()->comment('Fingerprints of the values sent, by field'),
                'result' => $this->text()->comment('Fingerprints of the same fields after the change'),
                'way' => $ascii(8, 'NULL') . " COMMENT 'back, hide or stay: what taking it back means'",
                'back_note' => $this->string(500)->comment('What of it will not come back'),
                'back_state' => $ascii(16, 'NULL') . " COMMENT 'doing, done, partial, changed or failed'",
                'back_reason' => $this->string(1000),
                'back_run_id' => $this->integer(),
                'created_at' => $this->integer()->notNull(),
                'finished_at' => $this->integer(),
                'expires_at' => $this->integer()->notNull(),
                'UNIQUE KEY ai_action_ref (run_id, ref)',
                'KEY ai_action_chat (chat_id, state)',
                'KEY ai_action_before (before_key)',
                'KEY ai_action_expires (expires_at)',
                'CONSTRAINT ai_action_run FOREIGN KEY (run_id) REFERENCES {{%cms_ai_run}} (id) ON DELETE CASCADE ON UPDATE CASCADE',
            ], $options);
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%cms_ai_run}}', true)->getColumn('approval') !== null) {
            $going = (int)(new \yii\db\Query())->from('{{%cms_ai_run}}')->where(['or', ['approval' => 'auto'], ['kind' => 'revert']])->andWhere(['status' => ['queued', 'running']])->count('*', $this->db);
            if ($going) {
                echo "Откат отменён: ещё идут поручения в режиме «Подтверждать за меня» или возврат прежнего ($going). Остановите их или дождитесь окончания.\n";
                return false;
            }
            $this->delete('{{%cms_ai_run}}', ['kind' => 'revert']);
        }
        if ($this->db->getTableSchema('{{%cms_ai_action}}', true) !== null) {
            $this->dropTable('{{%cms_ai_action}}');
        }
        foreach (self::COLUMNS as $table => $columns) {
            $schema = $this->db->getTableSchema($table, true);
            foreach (array_keys($columns) as $name) {
                if ($schema->getColumn($name) !== null) {
                    $this->dropColumn($table, $name);
                }
            }
        }
    }
}
