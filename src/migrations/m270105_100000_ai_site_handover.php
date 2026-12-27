<?php

use yii\db\Migration;

/** When the ready site was given to the client, by whom and with which message (SiteHandovers). A repeated run changes nothing. */
class m270105_100000_ai_site_handover extends Migration
{
    private const TABLE = '{{%cms_ai_site_order}}';

    public function safeUp()
    {
        $has = $this->db->getTableSchema(self::TABLE, true);
        // free_until — the end of the free days as it was told to the client; free_since — when it was written to the service, once and for all.
        foreach (['free_until' => 'До какого времени сайт бесплатен: как сказано клиенту', 'free_since' => 'Когда бесплатные дни начались (срок записан в услугу)', 'handed_at' => 'Когда сайт передан клиенту', 'handed_by' => 'Кто передал', 'handed_message_id' => 'Сообщение, которым передан (cms_comm_message)'] as $name => $comment) {
            if ($has->getColumn($name) === null) {
                $this->addColumn(self::TABLE, $name, $this->integer()->null()->comment($comment));
            }
        }
    }

    public function safeDown()
    {
        $has = $this->db->getTableSchema(self::TABLE, true);
        foreach (['free_since', 'free_until', 'handed_message_id', 'handed_by', 'handed_at'] as $name) {
            if ($has->getColumn($name) !== null) {
                $this->dropColumn(self::TABLE, $name);
            }
        }
    }
}
