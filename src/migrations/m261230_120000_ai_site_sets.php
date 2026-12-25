<?php

use yii\db\Migration;

/** The set of skills a project's site is made with and the one a run has really worked with (SiteSets); NULL — the ordinary one, or not a site. */
class m261230_120000_ai_site_sets extends Migration
{
    private const TABLES = ['{{%cms_ai_project}}', '{{%cms_ai_run}}'];

    public function safeUp()
    {
        foreach (self::TABLES as $table) {
            $this->db->getTableSchema($table, true)->getColumn('site_set') !== null || $this->addColumn($table, 'site_set', $this->string(16)->comment('Set of skills for a site (SiteSets)'));
        }
    }

    public function safeDown()
    {
        foreach (self::TABLES as $table) {
            $this->db->getTableSchema($table, true)->getColumn('site_set') === null || $this->dropColumn($table, 'site_set');
        }
    }
}
