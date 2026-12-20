<?php

use yii\db\Migration;

/**
 * Storage of SkeekS AI working folders (technical project crm/ai-workspaces.md, sections 3 and 4.2; step З1в-6).
 *
 * - cms_ai_workspace.used_bytes / usage_at — how much the project takes at the executor (repository, current files,
 *   drafts of its chats, its store and archive) and when it was measured; the quota itself is the executor's setting
 *   and is copied to quota_bytes by the daily reconciliation;
 * - cms_ai_workspace.swept_at — the last cleanup of the project's store by the list of live keys;
 * - an index on cms_ai_attachment.store_key — the daily list of live keys of a project («<project>/%»).
 *
 * Derived state only: the daily reconciliation fills it again. The down removes the columns and the index.
 */
class m261220_180000_ai_storage extends Migration
{
    private const COLUMNS = ['used_bytes', 'usage_at', 'swept_at'];

    public function safeUp()
    {
        $workspace = $this->db->getTableSchema('{{%cms_ai_workspace}}', true);
        foreach (['used_bytes' => $this->bigInteger(), 'usage_at' => $this->integer(), 'swept_at' => $this->integer()] as $name => $type) {
            if ($workspace->getColumn($name) === null) {
                $this->addColumn('{{%cms_ai_workspace}}', $name, $type);
            }
        }
        if (!$this->hasIndex('{{%cms_ai_attachment}}', 'ai_attachment_store_key')) {
            $this->createIndex('ai_attachment_store_key', '{{%cms_ai_attachment}}', 'store_key');
        }
    }

    public function safeDown()
    {
        if ($this->hasIndex('{{%cms_ai_attachment}}', 'ai_attachment_store_key')) {
            $this->dropIndex('ai_attachment_store_key', '{{%cms_ai_attachment}}');
        }
        $workspace = $this->db->getTableSchema('{{%cms_ai_workspace}}', true);
        foreach (self::COLUMNS as $name) {
            if ($workspace !== null && $workspace->getColumn($name) !== null) {
                $this->dropColumn('{{%cms_ai_workspace}}', $name);
            }
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        if ($this->db->getTableSchema($table, true) === null) {
            return false;
        }
        foreach ($this->db->getSchema()->getTableIndexes($table, true) as $index) {
            if ($index->name === $name) {
                return true;
            }
        }
        return false;
    }
}
