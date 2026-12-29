<?php

use yii\db\Migration;

/**
 * Numbers a service may have of its own, above those of its tariff (ClientTariff): runs at once and pictures a day; NULL — by the tariff.
 * And the journal of pictures runs of clients have asked for (ClientPictures): several runs of a service draw at the same time, so a picture is taken before it is
 * made; a refusal is written with its reason.
 */
class m270110_100000_ai_unit_tariff extends Migration
{
    private const ACCOUNT = '{{%cms_ai_account}}';
    private const PICTURE = '{{%cms_ai_picture}}';

    public function safeUp()
    {
        foreach (['parallel' => 'Runs at once', 'pictures' => 'Pictures a day'] as $column => $what) {
            if ($this->db->getTableSchema(self::ACCOUNT, true)->getColumn($column) === null) {
                $this->addColumn(self::ACCOUNT, $column, $this->smallInteger()->unsigned()->comment($what . ', null — by the tariff'));
            }
        }
        if ($this->db->getTableSchema(self::PICTURE, true) === null) {
            $this->createTable(self::PICTURE, [
                'id' => $this->primaryKey(),
                'run_id' => $this->integer()->notNull(),
                'space_deal_id' => $this->integer()->notNull(),
                'created_by' => $this->integer()->notNull(),
                'token' => 'CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
                'state' => "VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'taken, back — not made, refused'",
                'reason' => "VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'of a refusal: service, person, all, pause, units'",
                'created_at' => $this->integer()->notNull(),
            ], 'ENGINE=InnoDB');
            $this->createIndex('uq_cms_ai_picture_token', self::PICTURE, ['run_id', 'token'], true);
            $this->createIndex('ix_cms_ai_picture_day', self::PICTURE, ['created_at', 'space_deal_id']);
        }
    }

    public function safeDown()
    {
        $this->dropTable(self::PICTURE);
        $this->dropColumn(self::ACCOUNT, 'pictures');
        $this->dropColumn(self::ACCOUNT, 'parallel');
    }
}
