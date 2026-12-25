<?php

use yii\db\Migration;

/**
 * The first site of a client at the expense of the studio (SiteBuild): one row for a site and for its owner, and on a run — that the studio pays for it.
 * The down forgets who has had his: what was paid is in the journal of the account.
 */
class m261230_100000_ai_site_build extends Migration
{
    public function safeUp()
    {
        $ascii = static fn(int $length) => "VARCHAR($length) CHARACTER SET ascii COLLATE ascii_bin";
        if ($this->db->getTableSchema('{{%cms_ai_site_build}}', true) === null) {
            $this->createTable('{{%cms_ai_site_build}}', [
                'id' => $this->primaryKey(), 'site_id' => $this->integer()->notNull(), 'ai_project_id' => $this->integer()->notNull(), 'target' => $ascii(64) . ' NOT NULL', 'owner' => $ascii(32) . ' NOT NULL',
                'state' => $ascii(16) . ' NOT NULL', 'attempts' => $this->integer()->notNull()->defaultValue(0),
                'extra' => $this->integer()->notNull()->defaultValue(0)->comment('Tries allowed by an employee'), 'allowed_by' => $this->integer(), 'allowed_at' => $this->integer(), 'created_at' => $this->integer()->notNull(), 'updated_at' => $this->integer()->notNull(),
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
            $this->createIndex('ai_site_build_target', '{{%cms_ai_site_build}}', 'target', true);
            $this->createIndex('ai_site_build_owner', '{{%cms_ai_site_build}}', 'owner', true);
            $this->createIndex('ai_site_build_day', '{{%cms_ai_site_build}}', 'created_at');
        }
        if ($this->db->getTableSchema('{{%cms_ai_run}}', true)->getColumn('free') === null) {
            $this->addColumn('{{%cms_ai_run}}', 'free', $ascii(8));
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%cms_ai_run}}', true)->getColumn('free') !== null) {
            $this->dropColumn('{{%cms_ai_run}}', 'free');
        }
        $this->db->getTableSchema('{{%cms_ai_site_build}}', true) === null || $this->dropTable('{{%cms_ai_site_build}}');
    }
}
