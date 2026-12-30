<?php

use yii\db\Migration;

class m270117_100000_ai_connection_limits extends Migration
{
    private const TABLE = '{{%cms_ai_engine_check}}';

    public function safeUp()
    {
        if (!isset($this->db->getTableSchema(self::TABLE, true)->columns['connections'])) {
            $this->addColumn(self::TABLE, 'connections', 'MEDIUMTEXT NULL');
        }
    }

    public function safeDown()
    {
        $this->dropColumn(self::TABLE, 'connections');
    }
}
