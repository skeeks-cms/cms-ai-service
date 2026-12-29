<?php

use yii\db\Migration;

/** What a client has agreed to before his first message, and when (ClientTerms): one row for a person, a document and its version. Rows are only added. */
class m270113_100000_ai_client_terms extends Migration
{
    private const TABLE = '{{%cms_ai_client_terms}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            return;
        }
        $this->createTable(self::TABLE, [
            'id' => $this->primaryKey(),
            'user_id' => $this->integer()->notNull()->comment('No foreign key: the proof outlives the account'),
            'document' => "VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'terms, consent'",
            'version' => $this->string(50)->notNull(),
            'url' => $this->string(300)->notNull(),
            'words' => $this->string(500)->notNull()->comment('The line beside the checkbox'),
            'accepted_at' => $this->integer()->notNull(),
        ], 'ENGINE=InnoDB');
        $this->createIndex('uq_cms_ai_client_terms', self::TABLE, ['user_id', 'document', 'version'], true);
    }

    public function safeDown()
    {
        $this->dropTable(self::TABLE);
    }
}
