<?php

use yii\db\Migration;

/**
 * Sites the studio makes by the briefs of deals (SiteOrders): a row of a deal with the step it has come to, and the switch of the button — the second row
 * of the switch of talks. The down loses only the ties: sites, projects, chats and deals stay.
 */
class m270101_100000_ai_site_order extends Migration
{
    private const ORDER = '{{%cms_ai_site_order}}';
    private const SWITCH = '{{%cms_ai_site_talk_switch}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::ORDER, true) === null) {
            $this->createTable(self::ORDER, [
                'id' => $this->primaryKey(), 'cms_lead_id' => $this->integer()->notNull()->unique(), 'state' => $this->string(10)->notNull()->defaultValue('going'),
                'code' => $this->string(63), 'target' => $this->string(60), 'ai_project_id' => $this->integer(), 'chat_id' => $this->integer(),
                'created_by' => $this->integer()->notNull(), 'created_at' => $this->integer()->notNull(), 'updated_at' => $this->integer()->notNull(),
                'KEY `ai_project_id` (`ai_project_id`)',
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
        }
        if (!(new \yii\db\Query())->from(self::SWITCH)->where(['id' => 2])->exists($this->db)) {
            $this->insert(self::SWITCH, ['id' => 2]);
        }
    }

    public function safeDown()
    {
        $this->delete(self::SWITCH, ['id' => 2]);
        $this->db->getTableSchema(self::ORDER, true) === null || $this->dropTable(self::ORDER);
    }
}
