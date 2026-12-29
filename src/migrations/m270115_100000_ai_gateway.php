<?php

use yii\db\Migration;

/** Requests to models counted by the shared gateway (Gateway), line by line: the number of a request is unique, so nothing is counted twice, also over two gateways. */
class m270115_100000_ai_gateway extends Migration
{
    private const TABLE = '{{%cms_ai_gateway_usage}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            return;
        }
        $ascii = static fn(int $size, string $null = 'NOT NULL'): string => "VARCHAR($size) CHARACTER SET ascii COLLATE ascii_bin $null";
        $tokens = fn() => $this->bigInteger()->unsigned()->notNull()->defaultValue(0);
        $this->createTable(self::TABLE, [
            'id' => $this->primaryKey(),
            'gateway' => $ascii(20),
            'seq' => $this->bigInteger()->unsigned()->notNull()->comment('Its number in the ledger of the gateway'),
            'request' => 'CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
            'server' => $ascii(24),
            'run_id' => $this->integer()->notNull(),
            'space_deal_id' => $this->integer()->null(),
            'model' => $ascii(80),
            'status' => $this->smallInteger()->unsigned()->notNull(),
            'tokens_input' => $tokens()->comment('With the cached ones, as in runs'),
            'tokens_cached' => $tokens(),
            'tokens_output' => $tokens(),
            'units' => $tokens()->comment('Millionths of a dollar by the prices of the gateway'),
            'basis' => $ascii(10) . " COMMENT 'provider, partial, estimate, lost, none'",
            'at' => $this->integer()->unsigned()->notNull(),
        ], 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB');
        $this->createIndex('uq_cms_ai_gateway_request', self::TABLE, ['request'], true);
        $this->createIndex('uq_cms_ai_gateway_seq', self::TABLE, ['gateway', 'seq'], true);
        $this->createIndex('ix_cms_ai_gateway_run', self::TABLE, ['run_id']);
    }

    public function safeDown()
    {
        $this->dropTable(self::TABLE);
    }
}
