<?php

use yii\db\Migration;

/**
 * The brief of a project's site (SiteBrief), the last looks of the installation (SiteLook) and the mode «Подтверждать за меня» given for one
 * run only (cms_ai_chat.approval_run). The down loses the briefs: the sites made by them stay as they are.
 */
class m261229_100000_ai_site_brief extends Migration
{
    public function safeUp()
    {
        $text = $this->db->driverName === 'mysql' ? 'MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL' : $this->text()->notNull();
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        if ($this->db->getTableSchema('{{%cms_ai_site_brief}}', true) === null) {
            $this->createTable('{{%cms_ai_site_brief}}', [
                'ai_project_id' => $this->integer()->notNull(), 'site_id' => $this->integer()->notNull(), 'data' => $text, 'revision' => $this->integer()->notNull()->defaultValue(0),
                'updated_by' => $this->integer(), 'updated_at' => $this->integer()->notNull(), 'PRIMARY KEY (ai_project_id)',
            ], $options);
        }
        if ($this->db->getTableSchema('{{%cms_ai_site_look}}', true) === null) {
            $this->createTable('{{%cms_ai_site_look}}', ['site_id' => $this->integer()->notNull(), 'recent' => $text, 'PRIMARY KEY (site_id)'], $options);
        }
        if ($this->db->getTableSchema('{{%cms_ai_chat}}', true)->getColumn('approval_run') === null) {
            $this->addColumn('{{%cms_ai_chat}}', 'approval_run', $this->integer()->comment('The mode is for this run only'));
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%cms_ai_chat}}', true)->getColumn('approval_run') !== null) {
            // Given for one run: older code would take it for the choice of the person.
            $this->update('{{%cms_ai_chat}}', ['approval' => null, 'approval_record' => null], ['not', ['approval_run' => null]]);
            $this->dropColumn('{{%cms_ai_chat}}', 'approval_run');
        }
        foreach (['{{%cms_ai_site_look}}', '{{%cms_ai_site_brief}}'] as $table) {
            $this->db->getTableSchema($table, true) === null || $this->dropTable($table);
        }
    }
}
