<?php

use yii\db\Migration;

/** When the brief was sent: the screen after it lives a day from then, not from the first word of the talk (SiteTalkAfter). */
class m270104_100000_ai_site_talk_sent extends Migration
{
    private const TABLE = '{{%cms_ai_site_talk}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::TABLE, true)->getColumn('sent_at') === null) {
            $this->addColumn(self::TABLE, 'sent_at', $this->integer()->null());
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema(self::TABLE, true)->getColumn('sent_at') !== null) {
            $this->dropColumn(self::TABLE, 'sent_at');
        }
    }
}
