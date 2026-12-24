<?php

use yii\db\Migration;

/**
 * A record for the project's memory proposed in a chat (MemoryProposal): waiting for the person's button in the chat's row, and in the
 * history of editions — the chat it was saved from. A lost proposal removes only its card, so the down drops both columns.
 */
class m261228_100000_ai_memory_proposal extends Migration
{
    private const COLUMNS = ['{{%cms_ai_chat}}' => 'memory_proposal', '{{%cms_ai_project_rules_edition}}' => 'chat_id'];

    public function safeUp()
    {
        foreach (self::COLUMNS as $table => $column) {
            if ($this->db->getTableSchema($table, true)->getColumn($column) === null) {
                $this->addColumn($table, $column, $column === 'chat_id' ? $this->integer()->comment('The chat whose proposal was saved')
                    : ($this->db->driverName === 'mysql' ? 'MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' : $this->text()));
            }
        }
    }

    public function safeDown()
    {
        foreach (self::COLUMNS as $table => $column) {
            if ($this->db->getTableSchema($table, true)->getColumn($column) !== null) {
                $this->dropColumn($table, $column);
            }
        }
    }
}
