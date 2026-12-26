<?php

use yii\db\Migration;

/** Sites guests like, looked at by the executor (SiteTalkLooks): how many of a talk and of a day. Only numbers: what was seen is in the sealed words of the talk. */
class m270101_120000_ai_site_talk_looks extends Migration
{
    private const TABLES = ['{{%cms_ai_site_talk}}', '{{%cms_ai_site_talk_day}}'];

    public function safeUp()
    {
        foreach (self::TABLES as $table) {
            if ($this->db->getTableSchema($table, true)->getColumn('looks') === null) {
                $this->addColumn($table, 'looks', $this->integer()->notNull()->defaultValue(0));
            }
        }
    }

    public function safeDown()
    {
        foreach (self::TABLES as $table) {
            if ($this->db->getTableSchema($table, true)->getColumn('looks') !== null) {
                $this->dropColumn($table, 'looks');
            }
        }
    }
}
