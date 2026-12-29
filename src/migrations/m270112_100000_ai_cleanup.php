<?php

use yii\db\Migration;

/** What becomes of the chats and files of a client's service whose term is over (ClientCleanup): one row for a service and an end of its term. */
class m270112_100000_ai_cleanup extends Migration
{
    private const TABLE = '{{%cms_ai_cleanup}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            return;
        }
        $time = fn(string $what) => $this->integer()->comment($what);
        $this->createTable(self::TABLE, [
            'id' => $this->primaryKey(),
            'cms_deal_id' => $this->integer()->notNull(),
            'term_end' => $this->integer()->notNull()->comment('The end of the term it is about: a prolonged service has another one'),
            'due_at' => $time('Kept until'),
            'before_at' => $time('Told before the end'),
            'ended_at' => $time('Told at the end'),
            'last_at' => $time('Told a day before the deletion'),
            'told' => $this->integer()->notNull()->defaultValue(0)->comment('People the last letter went to'),
            'released_at' => $time('An employee let a held one go'),
            'state' => "VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'wait' COMMENT 'wait, files — records are gone, folders not yet, done'",
            'summary' => $this->text()->comment('What was deleted: numbers and projects'),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ], 'ENGINE=InnoDB');
        $this->createIndex('uq_cms_ai_cleanup_term', self::TABLE, ['cms_deal_id', 'term_end'], true);
    }

    public function safeDown()
    {
        $this->dropTable(self::TABLE);
    }
}
