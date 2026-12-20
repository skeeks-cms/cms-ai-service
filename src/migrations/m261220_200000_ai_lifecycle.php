<?php

use yii\db\Migration;

/**
 * Life cycle of SkeekS AI working folders (technical project crm/ai-workspaces.md, section 6; step З1в-7).
 *
 * - cms_ai_workspace_trash — projects moved to the executor's trash: the executor's entry id, why (deleted by an
 *   administrator, the site deleted or disabled), who and when, until when it can be brought back, which chats had
 *   drafts in it, and what became of it (trashed / restored / purged by the term);
 * - cms_ai_workspace.state_at — since when the project is in its state (site_deleted / site_disabled are found by the
 *   daily reconciliation; the chats of a deleted site are removed 30 days after that, owner decision 6).
 *
 * A chat whose draft went with a trashed project has cms_ai_chat.workspace_state = 'removed' (no new column).
 * Records only: the folders are the executor's. The down removes the table and the column.
 */
class m261220_200000_ai_lifecycle extends Migration
{
    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        if ($this->db->getTableSchema('{{%cms_ai_workspace_trash}}', true) === null) {
            $this->createTable('{{%cms_ai_workspace_trash}}', [
                'id' => $this->primaryKey(),
                'site_id' => $this->integer()->notNull(),
                'trash_id' => 'VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
                'reason' => $this->string(16)->notNull()->defaultValue('deleted'),
                'state' => $this->string(16)->notNull()->defaultValue('trashed'),
                'chats' => $this->text(),
                'bytes' => $this->bigInteger()->notNull()->defaultValue(0),
                'trashed_by' => $this->integer(),
                'trashed_at' => $this->integer()->notNull(),
                'purge_at' => $this->integer()->notNull(),
                'restored_by' => $this->integer(),
                'updated_at' => $this->integer()->notNull(),
            ], $options);
        }
        if (!$this->hasIndex('{{%cms_ai_workspace_trash}}', 'ai_workspace_trash_id')) {
            $this->createIndex('ai_workspace_trash_id', '{{%cms_ai_workspace_trash}}', 'trash_id', true);
        }
        if (!$this->hasIndex('{{%cms_ai_workspace_trash}}', 'ai_workspace_trash_site')) {
            $this->createIndex('ai_workspace_trash_site', '{{%cms_ai_workspace_trash}}', ['site_id', 'state']);
        }
        if ($this->db->getTableSchema('{{%cms_ai_workspace}}', true)->getColumn('state_at') === null) {
            $this->addColumn('{{%cms_ai_workspace}}', 'state_at', $this->integer());
        }
    }

    public function safeDown()
    {
        $workspace = $this->db->getTableSchema('{{%cms_ai_workspace}}', true);
        if ($workspace !== null && $workspace->getColumn('state_at') !== null) {
            $this->dropColumn('{{%cms_ai_workspace}}', 'state_at');
        }
        if ($this->db->getTableSchema('{{%cms_ai_workspace_trash}}', true) !== null) {
            $this->dropTable('{{%cms_ai_workspace_trash}}');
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
