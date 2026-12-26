<?php

use yii\db\Migration;

/** Files of a guest beside his talk (SiteTalkFiles): the bytes are encrypted on the disk, here is what they are, encrypted too. A row without a file is kept for the limits of the day. */
class m270103_100000_ai_site_talk_file extends Migration
{
    private const TABLE = '{{%cms_ai_site_talk_file}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::TABLE, true) === null) {
            $this->createTable(self::TABLE, [
                'id' => $this->primaryKey(), 'talk_id' => $this->integer()->notNull(), 'n' => $this->smallInteger()->notNull(), 'visitor' => $this->string(64)->notNull(),
                'file' => $this->string(40), 'size' => $this->integer()->notNull()->defaultValue(0), 'data' => 'MEDIUMTEXT NULL', 'until' => $this->integer()->notNull(), 'created_at' => $this->integer()->notNull(),
                'UNIQUE KEY `talk_n` (`talk_id`, `n`)', 'KEY `visitor_day` (`visitor`, `created_at`)', 'KEY `created_at` (`created_at`)',
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
        }
    }

    public function safeDown()
    {
        $this->db->getTableSchema(self::TABLE, true) === null || $this->dropTable(self::TABLE);
    }
}
