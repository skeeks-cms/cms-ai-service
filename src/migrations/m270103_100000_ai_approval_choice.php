<?php

use yii\db\Migration;

/** The mode of confirmation an employee has last chosen in a project (Approval): a new chat of his opens with it. The down loses only the choices. */
class m270103_100000_ai_approval_choice extends Migration
{
    private const TABLE = '{{%cms_ai_approval_choice}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::TABLE, true) === null) {
            $this->createTable(self::TABLE, [
                'ai_project_id' => $this->integer()->notNull(), 'user_id' => $this->integer()->notNull(), 'record' => $this->string(60)->notNull(),
                'mode' => $this->string(10)->notNull(), 'updated_at' => $this->integer()->notNull(),
                'PRIMARY KEY (`ai_project_id`, `user_id`)',
                'CONSTRAINT ai_approval_choice_project FOREIGN KEY (ai_project_id) REFERENCES {{%cms_ai_project}} (id) ON DELETE CASCADE ON UPDATE CASCADE',
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
        }
    }

    public function safeDown()
    {
        $this->db->getTableSchema(self::TABLE, true) === null || $this->dropTable(self::TABLE);
    }
}
