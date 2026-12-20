<?php

use yii\db\Migration;
use yii\db\Query;

/**
 * The end of files in the CRM database (technical project crm/ai-workspaces.md, sections 4.1 and 6; step З1в-7): the
 * former project files (cms_ai_project_file with their contents in cms_ai_project_blob) and the bytes of old
 * attachments (cms_ai_attachment.content) were moved to the executor by the console command
 * `php yii cms-ai-files/import --apply` and are removed here.
 *
 * The up refuses until everything is moved and checked:
 * - every attachment with content has its store key and the same sha256 as its content;
 * - every former project file has the journal record «moved» with its revision (written by the command after the
 *   executor confirmed the commit), unless its site no longer exists.
 * cms_ai_project_file_log stays: the history of who changed the former files (section 6 of the project).
 *
 * The down returns the structure without data (the tables empty, the column NULL): the bytes live in the executor's
 * folders and store.
 */
class m261220_210000_ai_legacy_files_drop extends Migration
{
    public function safeUp()
    {
        $attachment = $this->db->getTableSchema('{{%cms_ai_attachment}}', true);
        if ($attachment !== null && $attachment->getColumn('content') !== null) {
            $left = (new Query())->from('{{%cms_ai_attachment}}')->where(['not', ['content' => null]])
                ->andWhere(['or', ['store_key' => null], ['sha256' => null], 'BINARY sha256 <> BINARY LOWER(SHA2(content, 256))'])->count('*', $this->db);
            if ($left > 0) {
                echo "    > Не перенесено вложений: $left. Сначала выполните php yii cms-ai-files/import --apply и проверку (cms-ai-files/verify).\n";
                return false;
            }
        }
        $file = $this->db->getTableSchema('{{%cms_ai_project_file}}', true);
        if ($file !== null) {
            $moved = (new Query())->from(['l' => '{{%cms_ai_project_file_log}}'])
                ->where('l.site_id = f.site_id AND l.path = f.path AND l.revision = f.revision')->andWhere(['l.action' => 'moved']);
            $left = (new Query())->from(['f' => '{{%cms_ai_project_file}}'])->where(['f.is_dir' => 0])->andWhere(['not exists', $moved]);
            // Files of a site that no longer exists have nowhere to go: they stay only in the backup of the database.
            if ($this->db->getTableSchema('{{%cms_site}}', true) !== null) {
                $left->andWhere(['exists', (new Query())->from(['s' => '{{%cms_site}}'])->where('s.id = f.site_id')]);
            }
            $left = $left->count('*', $this->db);
            if ($left > 0) {
                echo "    > Не перенесено файлов прежних проектов: $left. Сначала выполните php yii cms-ai-files/import --apply.\n";
                return false;
            }
            $this->dropTable('{{%cms_ai_project_file}}');
        }
        if ($this->db->getTableSchema('{{%cms_ai_project_blob}}', true) !== null) {
            $this->dropTable('{{%cms_ai_project_blob}}');
        }
        if ($attachment !== null && $attachment->getColumn('content') !== null) {
            $this->dropColumn('{{%cms_ai_attachment}}', 'content');
        }
    }

    public function safeDown()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        if ($this->db->getTableSchema('{{%cms_ai_attachment}}', true)->getColumn('content') === null) {
            $this->addColumn('{{%cms_ai_attachment}}', 'content', 'MEDIUMBLOB NULL');
        }
        if ($this->db->getTableSchema('{{%cms_ai_project_blob}}', true) === null) {
            $this->createTable('{{%cms_ai_project_blob}}', [
                'revision' => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY',
                'size' => $this->integer()->notNull(),
                'content' => 'MEDIUMBLOB NOT NULL',
                'created_at' => $this->integer()->notNull(),
            ], $options);
        }
        if ($this->db->getTableSchema('{{%cms_ai_project_file}}', true) === null) {
            $this->createTable('{{%cms_ai_project_file}}', [
                'id' => $this->primaryKey(),
                'site_id' => $this->integer()->notNull(),
                'path' => 'VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
                'is_dir' => $this->boolean()->notNull()->defaultValue(false),
                'revision' => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL',
                'size' => $this->integer()->notNull()->defaultValue(0),
                'updated_by' => $this->integer(),
                'updated_at' => $this->integer()->notNull(),
            ], $options);
            $this->createIndex('ai_project_file_path', '{{%cms_ai_project_file}}', ['site_id', 'path'], true);
            $this->addForeignKey('ai_project_file_blob', '{{%cms_ai_project_file}}', 'revision', '{{%cms_ai_project_blob}}', 'revision', 'RESTRICT');
        }
    }
}
