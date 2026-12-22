<?php

use yii\db\Migration;

/**
 * Targets of SkeekS AI (platform-plan crm/ai-quick-sites.md, sections 2 and 3; step З7-1).
 *
 * - cms_ai_project_target — the site a project manages: one of a project, one working project of a record;
 * - cms_ai_run_target — keys of a target issued for a run: what for, until when, whether the key is withdrawn. The key is
 *   encrypted and is dropped once withdrawn. No foreign key to the run: a key is withdrawn whatever became of the chat;
 * - cms_ai_run.link_hash — sha256 of the run's link key, the one that opens the bridge for this run and nothing else.
 *
 * The down first drops confirmations waiting for an action on a site: the code before this step knows one target only and
 * would do such an action in the CRM.
 */
class m261224_100000_ai_targets extends Migration
{
    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        $ascii = static fn(int $size, string $more = 'NOT NULL') => "VARCHAR($size) CHARACTER SET ascii COLLATE ascii_bin $more";
        if ($this->db->getTableSchema('{{%cms_ai_project_target}}', true) === null) {
            $this->createTable('{{%cms_ai_project_target}}', [
                'id' => $this->primaryKey(),
                'ai_project_id' => $this->integer()->notNull(),
                'kind' => $ascii(32),
                'record_id' => $this->integer()->notNull(),
                'created_by' => $this->integer(),
                'created_at' => $this->integer()->notNull(),
                'UNIQUE KEY ai_project_target_project (ai_project_id)',
                'UNIQUE KEY ai_project_target_record (kind, record_id)',
                'CONSTRAINT ai_project_target_project FOREIGN KEY (ai_project_id) REFERENCES {{%cms_ai_project}} (id) ON DELETE CASCADE ON UPDATE CASCADE',
            ], $options);
        }
        if ($this->db->getTableSchema('{{%cms_ai_run_target}}', true) === null) {
            $this->createTable('{{%cms_ai_run_target}}', [
                'id' => $this->primaryKey(),
                'run_id' => $this->integer()->notNull(),
                'kind' => $ascii(32),
                'record_id' => $this->integer()->notNull(),
                'name' => $this->string(255)->notNull()->defaultValue(''),
                'url' => $this->string(255)->notNull()->defaultValue('')->comment('Address of the REST API: origin'),
                'public_url' => $this->string(255)->notNull()->defaultValue('')->comment('Address for people'),
                'ref' => $ascii(64),
                'credential' => $this->binary(),
                'state' => $ascii(16, "NOT NULL DEFAULT 'issuing'"),
                'attempts' => $this->smallInteger()->notNull()->defaultValue(0)->comment('Withdrawals not answered'),
                'error' => $this->string(255),
                'issued_at' => $this->integer(),
                'expires_at' => $this->integer()->notNull(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'UNIQUE KEY ai_run_target_ref (ref)',
                'KEY ai_run_target_run (run_id, state)',
                'KEY ai_run_target_state (state, expires_at)',
            ], $options);
        }
        if ($this->db->getTableSchema('{{%cms_ai_run}}', true)->getColumn('link_hash') === null) {
            $this->execute('ALTER TABLE {{%cms_ai_run}} ADD COLUMN link_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL, ADD UNIQUE KEY ai_run_link (link_hash)');
        }
    }

    public function safeDown()
    {
        $keys = $this->db->getTableSchema('{{%cms_ai_run_target}}', true) === null ? 0
            : (int)(new \yii\db\Query())->from('{{%cms_ai_run_target}}')->where(['state' => ['issuing', 'issued', 'revoking']])->andWhere(['>', 'expires_at', time()])->count('*', $this->db);
        if ($keys) {
            echo "Откат отменён: ещё не отозваны ключи сайтов ($keys). Дождитесь окончания поручений и заданий cms-ai.target-keys.\n";
            return false;
        }
        $this->update('{{%cms_ai_chat}}', ['pending' => null], ['like', 'pending', '"target":{"kind":"site"']);
        if ($this->db->getTableSchema('{{%cms_ai_run}}', true)->getColumn('link_hash') !== null) {
            $this->execute('ALTER TABLE {{%cms_ai_run}} DROP KEY ai_run_link, DROP COLUMN link_hash');
        }
        foreach (['{{%cms_ai_run_target}}', '{{%cms_ai_project_target}}'] as $table) {
            if ($this->db->getTableSchema($table, true) !== null) {
                $this->dropTable($table);
            }
        }
    }
}
