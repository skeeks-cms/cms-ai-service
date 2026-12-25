<?php

use yii\db\Migration;

/**
 * Talks with guests of skeeks-site.ru (SiteTalk): the talk itself, encrypted with a key only the guest has and removed in a day; numbers of a
 * day without a word of anybody; the switch. The down loses talks that are going on, deals made of them stay.
 */
class m261231_100000_ai_site_talk extends Migration
{
    public function safeUp()
    {
        $mysql = $this->db->driverName === 'mysql';
        $options = $mysql ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        $has = fn(string $table): bool => $this->db->getTableSchema($table, true) !== null;
        if (!$has('{{%cms_ai_site_talk}}')) {
            $this->createTable('{{%cms_ai_site_talk}}', [
                'id' => $this->primaryKey(), 'key_hash' => $this->char(64)->notNull()->unique(), 'visitor' => $this->string(64)->notNull(), 'browser' => $this->string(64)->notNull(),
                'state' => $this->string(10)->notNull()->defaultValue('talk'), 'said' => $this->integer()->notNull()->defaultValue(0), 'ready' => $this->smallInteger()->notNull()->defaultValue(0),
                'busy' => $this->string(40), 'busy_until' => $this->integer(), 'data' => $mysql ? 'MEDIUMTEXT' : $this->text(), 'created_at' => $this->integer()->notNull(),
                'KEY `visitor` (`visitor`, `created_at`)', 'KEY `browser` (`browser`, `created_at`)', 'KEY `created_at` (`created_at`)',
            ], $options);
        }
        if (!$has('{{%cms_ai_site_talk_day}}')) {
            $columns = ['day' => $this->date()->notNull()];
            foreach (['started', 'ready', 'sent', 'messages', 'refused', 'form_limit', 'form_cost', 'form_engine', 'form_answer', 'form_off', 'tokens_input', 'tokens_cached', 'tokens_output'] as $number) {
                $columns[$number] = $this->integer()->notNull()->defaultValue(0);
            }
            $this->createTable('{{%cms_ai_site_talk_day}}', $columns + ['spent' => $this->bigInteger()->notNull()->defaultValue(0)->comment('Millionths of a dollar'), 'PRIMARY KEY (day)'], $options);
        }
        if (!$has('{{%cms_ai_site_talk_switch}}')) {
            $this->createTable('{{%cms_ai_site_talk_switch}}', ['id' => $this->integer()->notNull(), 'is_on' => $this->smallInteger()->notNull()->defaultValue(0), 'updated_by' => $this->integer(), 'updated_at' => $this->integer(),
                'failures' => $this->integer()->notNull()->defaultValue(0), 'pause_until' => $this->integer(), 'pause_reason' => $this->string(20), 'PRIMARY KEY (id)'], $options);
            $this->insert('{{%cms_ai_site_talk_switch}}', ['id' => 1]);
        }
    }

    public function safeDown()
    {
        foreach (['{{%cms_ai_site_talk_switch}}', '{{%cms_ai_site_talk_day}}', '{{%cms_ai_site_talk}}'] as $table) {
            $this->db->getTableSchema($table, true) === null || $this->dropTable($table);
        }
    }
}
