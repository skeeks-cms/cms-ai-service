<?php

use yii\db\Migration;

/**
 * Trial access to SkeekS AI (platform-plan crm/ai-client.md, section 12; step К1-5): whom an employee has let in, until when, who and when
 * did it and who took it back. `current` is 1 while the access is not taken back and NULL afterwards, so the unique key allows one of
 * them for a person and any number of former ones.
 *
 * The down is refused while there are rows: they are the history of who was let in. Older code does not notice the table, so going back
 * to it needs no down.
 */
class m261227_100000_ai_client_invites extends Migration
{
    private const TABLE = '{{%cms_ai_client_invite}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            return;
        }
        $this->createTable(self::TABLE, [
            'id' => $this->primaryKey(),
            'user_id' => $this->integer()->notNull(),
            'current' => 'TINYINT NULL DEFAULT 1',
            'until_at' => $this->integer()->comment('The last second of the access, NULL - without a term'),
            'note' => $this->string(500)->notNull()->defaultValue(''),
            'created_by' => $this->integer(),
            'created_at' => $this->integer()->notNull(),
            'updated_by' => $this->integer(),
            'updated_at' => $this->integer(),
            'removed_by' => $this->integer(),
            'removed_at' => $this->integer(),
            'UNIQUE KEY ai_client_invite_person (user_id, `current`)',
            'KEY ai_client_invite_current (`current`, until_at)',
        ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema(self::TABLE, true) === null) {
            return;
        }
        if ((new \yii\db\Query())->from(self::TABLE)->exists($this->db)) {
            echo "Откат отменён: в базе есть список пробного доступа. Прежняя версия пакета работает и с этой таблицей.\n";
            return false;
        }
        $this->dropTable(self::TABLE);
    }
}
