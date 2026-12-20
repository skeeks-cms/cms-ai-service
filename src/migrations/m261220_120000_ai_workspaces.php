<?php

use yii\db\Migration;

/**
 * Working folders of SkeekS AI in the CRM (technical project crm/ai-workspaces.md, section 4.1; step З1в-5).
 * Files of projects and chats live in real folders of the executor; the service keeps records and a pointer:
 *
 * - cms_ai_workspace — the project's folder: state, the last commit of main, how many files and bytes,
 *   when the pointer was reconciled (quota and backups — step З1в-6);
 * - cms_ai_workspace_file — the pointer: path, size, kind, git id, who changed the file last (employee, chat,
 *   run); no content;
 * - cms_ai_chat.workspace_* — the chat's draft against the project (base, head, files differing, state) and
 *   transfer_proposal — the agent's proposal to transfer files, waiting for the employee's button;
 * - cms_ai_attachment: the content may be absent — a new attachment or screenshot is kept in the executor's
 *   store (store_key, sha256, mime, kind; expires_at for screenshots, З1в-6). Older rows keep their content
 *   until the transfer of the stand data (step З1в-7), which then drops the column and cms_ai_project_blob.
 *
 * Everything here except attachments is derived state: the pointer and the draft state are rebuilt from the
 * executor, a lost proposal only removes its button (the agent's answer names the files anyway). The down
 * refuses while attachments without content exist: their bytes are only in the executor's store.
 */
class m261220_120000_ai_workspaces extends Migration
{
    private const CHAT_COLUMNS = ['workspace_base', 'workspace_head', 'workspace_changed', 'workspace_state', 'transfer_proposal'];
    private const ATTACHMENT_COLUMNS = ['sha256', 'mime', 'store_key', 'kind', 'expires_at'];

    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        $sha = 'VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL';
        if ($this->db->getTableSchema('{{%cms_ai_workspace}}', true) === null) {
            $this->createTable('{{%cms_ai_workspace}}', [
                'id' => $this->primaryKey(),
                'site_id' => $this->integer()->notNull(),
                'state' => $this->string(16)->notNull()->defaultValue('active'),
                'main' => $sha,
                'files' => $this->integer()->notNull()->defaultValue(0),
                'size_bytes' => $this->bigInteger()->notNull()->defaultValue(0),
                'quota_bytes' => $this->bigInteger(),
                'indexed_at' => $this->integer(),
                'backup_at' => $this->integer(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ], $options);
        }
        if (!$this->hasIndex('{{%cms_ai_workspace}}', 'ai_workspace_site')) {
            $this->createIndex('ai_workspace_site', '{{%cms_ai_workspace}}', 'site_id', true);
        }
        if ($this->db->getTableSchema('{{%cms_ai_workspace_file}}', true) === null) {
            $this->createTable('{{%cms_ai_workspace_file}}', [
                'id' => $this->primaryKey(),
                'site_id' => $this->integer()->notNull(),
                'path' => 'VARCHAR(700) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
                'size' => $this->bigInteger()->notNull()->defaultValue(0),
                'kind' => $this->string(8)->notNull()->defaultValue('other'),
                'sha' => $sha,
                'changed_by' => $this->integer(),
                'chat_id' => $this->integer(),
                'run_id' => $this->integer(),
                'updated_at' => $this->integer()->notNull(),
            ], $options);
        }
        if (!$this->hasIndex('{{%cms_ai_workspace_file}}', 'ai_workspace_file_path')) {
            $this->createIndex('ai_workspace_file_path', '{{%cms_ai_workspace_file}}', ['site_id', 'path'], true);
        }
        $chat = $this->db->getTableSchema('{{%cms_ai_chat}}', true);
        foreach ([
            'workspace_base' => $sha,
            'workspace_head' => $sha,
            'workspace_changed' => $this->integer(),
            'workspace_state' => $this->string(16),
            'transfer_proposal' => $this->text(),
        ] as $name => $type) {
            if ($chat->getColumn($name) === null) {
                $this->addColumn('{{%cms_ai_chat}}', $name, $type);
            }
        }
        $attachment = $this->db->getTableSchema('{{%cms_ai_attachment}}', true);
        foreach ([
            'sha256' => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL',
            'mime' => $this->string(100),
            'store_key' => 'VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL',
            'kind' => $this->string(16)->notNull()->defaultValue('file'),
            'expires_at' => $this->integer(),
        ] as $name => $type) {
            if ($attachment->getColumn($name) === null) {
                $this->addColumn('{{%cms_ai_attachment}}', $name, $type);
            }
        }
        if ($attachment->getColumn('content')->allowNull === false) {
            $this->alterColumn('{{%cms_ai_attachment}}', 'content', 'MEDIUMBLOB NULL');
        }
    }

    public function safeDown()
    {
        $attachment = $this->db->getTableSchema('{{%cms_ai_attachment}}', true);
        if ($attachment->getColumn('content') !== null
            && (new \yii\db\Query())->from('{{%cms_ai_attachment}}')->where(['content' => null])->exists($this->db)) {
            echo "    > Откат невозможен: есть вложения, содержимое которых хранится только у исполнителя (cms_ai_attachment.store_key). Восстановите резервную копию базы.\n";
            return false;
        }
        if ($attachment->getColumn('content') !== null && $attachment->getColumn('content')->allowNull) {
            $this->alterColumn('{{%cms_ai_attachment}}', 'content', 'MEDIUMBLOB NOT NULL');
        }
        foreach (self::ATTACHMENT_COLUMNS as $name) {
            if ($attachment->getColumn($name) !== null) {
                $this->dropColumn('{{%cms_ai_attachment}}', $name);
            }
        }
        $chat = $this->db->getTableSchema('{{%cms_ai_chat}}', true);
        foreach (self::CHAT_COLUMNS as $name) {
            if ($chat->getColumn($name) !== null) {
                $this->dropColumn('{{%cms_ai_chat}}', $name);
            }
        }
        foreach (['{{%cms_ai_workspace_file}}', '{{%cms_ai_workspace}}'] as $table) {
            if ($this->db->getTableSchema($table, true) !== null) {
                $this->dropTable($table);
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
