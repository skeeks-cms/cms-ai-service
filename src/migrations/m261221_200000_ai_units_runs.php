<?php

use yii\db\Migration;

/**
 * Units of SkeekS AI tied to runs (platform-plan crm/ai-units.md, step У2-3).
 *
 * - cms_ai_chat.account_id — the unit account the chat spends from: the account of its project when the chat is
 *   created (or when its first run is accepted with accounting on); a later move of the project to another service does
 *   not rewrite it;
 * - cms_ai_run.account_id — copied from the chat when the run is accepted with accounting on (params
 *   cmsAi.units.enabled); ChatApi::finish debits this account. Null — the run is not accounted (accounting off, or a
 *   run accepted before it was switched on).
 *
 * The index (account_id, status) serves the acceptance check and the burn: runs of an account still working.
 * No foreign keys, like the journal (m261221_180000): an account outlives the chats and runs that spent from it.
 * The down drops both columns; which account a run was debited from stays in the journal (cms_ai_unit_entry.run_id).
 */
class m261221_200000_ai_units_runs extends Migration
{
    private const CHAT = '{{%cms_ai_chat}}';
    private const RUN = '{{%cms_ai_run}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::CHAT, true)->getColumn('account_id') === null) {
            $this->addColumn(self::CHAT, 'account_id', $this->integer());
        }
        if ($this->db->getTableSchema(self::RUN, true)->getColumn('account_id') === null) {
            $this->addColumn(self::RUN, 'account_id', $this->integer());
        }
        if (!$this->hasIndex(self::CHAT, 'ai_chat_account')) {
            $this->createIndex('ai_chat_account', self::CHAT, 'account_id');
        }
        if (!$this->hasIndex(self::RUN, 'ai_run_account_status')) {
            $this->createIndex('ai_run_account_status', self::RUN, ['account_id', 'status']);
        }
    }

    public function safeDown()
    {
        foreach ([self::RUN => 'ai_run_account_status', self::CHAT => 'ai_chat_account'] as $table => $index) {
            if ($this->hasIndex($table, $index)) {
                $this->dropIndex($index, $table);
            }
            if ($this->db->getTableSchema($table, true)->getColumn('account_id') !== null) {
                $this->dropColumn($table, 'account_id');
            }
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        foreach ($this->db->getSchema()->getTableIndexes($table, true) as $index) {
            if ($index->name === $name) {
                return true;
            }
        }
        return false;
    }
}
