<?php

use yii\db\Migration;

class m270116_100000_ai_gateway_connection extends Migration
{
    private const TABLE = '{{%cms_ai_gateway_usage}}';

    public function safeUp()
    {
        $table = $this->db->getTableSchema(self::TABLE, true);
        if ($table && !isset($table->columns['connection_id'])) {
            $this->addColumn(self::TABLE, 'connection_id', 'VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL');
            $this->createIndex('ix_ai_gateway_connection_at', self::TABLE, ['gateway', 'connection_id', 'at']);
        }
    }

    public function safeDown()
    {
        $this->dropIndex('ix_ai_gateway_connection_at', self::TABLE);
        $this->dropColumn(self::TABLE, 'connection_id');
    }
}
