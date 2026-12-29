<?php

use yii\db\Migration;

/** The place of a service on the executor's disk (ClientStorage): its own number of megabytes above the tariff's, and the last known use. */
class m270111_100000_ai_unit_storage extends Migration
{
    private const ACCOUNT = '{{%cms_ai_account}}';

    public function safeUp()
    {
        $columns = [
            'storage' => $this->integer()->unsigned()->comment('Megabytes for all projects, null — by the tariff'),
            'storage_used' => $this->bigInteger()->unsigned()->comment('Bytes taken, the last answer of the executor'),
            'storage_at' => $this->integer()->unsigned()->comment('When it was measured'),
        ];
        foreach ($columns as $name => $type) {
            if ($this->db->getTableSchema(self::ACCOUNT, true)->getColumn($name) === null) {
                $this->addColumn(self::ACCOUNT, $name, $type);
            }
        }
    }

    public function safeDown()
    {
        foreach (['storage_at', 'storage_used', 'storage'] as $name) {
            $this->dropColumn(self::ACCOUNT, $name);
        }
    }
}
