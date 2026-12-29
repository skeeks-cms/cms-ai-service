<?php

use yii\db\Migration;

/** The service's own number of runs at once, above that of its tariff (ClientQueue); NULL — by the tariff. */
class m270110_100000_ai_unit_parallel extends Migration
{
    private const ACCOUNT = '{{%cms_ai_account}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::ACCOUNT, true)->getColumn('parallel') === null) {
            $this->addColumn(self::ACCOUNT, 'parallel', $this->smallInteger()->unsigned()->comment('Runs at once, null — by the tariff'));
        }
    }

    public function safeDown()
    {
        $this->dropColumn(self::ACCOUNT, 'parallel');
    }
}
