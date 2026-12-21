<?php
use yii\db\Migration;

class m261121_180000_ai_project_files extends Migration
{
    public function safeUp()
    {
        // utf8mb4 explicitly: on a database whose default is utf8 the table would refuse emoji (m261221_120000).
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        $this->createTable('{{%cms_ai_project}}', [
            'site_id' => 'int NOT NULL PRIMARY KEY',
            'instructions' => $this->text()->notNull(),
            'skills' => $this->text()->notNull(),
            'revision' => $this->integer()->notNull(),
        ], $options);
        $this->createTable('{{%cms_ai_attachment}}', [
            'id' => $this->primaryKey(),
            'message_id' => $this->integer()->notNull(),
            'name' => $this->string()->notNull(),
            'size' => $this->integer()->notNull(),
            'content' => 'MEDIUMBLOB NOT NULL',
        ], $options);
        $this->addForeignKey('ai_attachment_message','{{%cms_ai_attachment}}','message_id','{{%cms_ai_chat_message}}','id','CASCADE');
    }
    public function safeDown()
    {
        $this->dropTable('{{%cms_ai_attachment}}');
        $this->dropTable('{{%cms_ai_project}}');
    }
}
