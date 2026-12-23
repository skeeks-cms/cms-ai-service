<?php

use yii\db\Migration;

/**
 * SkeekS AI for clients (platform-plan crm/ai-client.md, step К1-1): whose a project, a chat and a run are.
 *
 * - space_deal_id of cms_ai_project, cms_ai_chat and cms_ai_run — the SkeekS AI service (cms_deal) of the client they belong to;
 *   NULL — the studio. Every former row stays NULL. No foreign key: a deleted service closes the space, it never turns into the studio's;
 * - cms_ai_account.client_people — who of the company uses the service: `all` contacts or the `chosen` ones (a right in dealAccess);
 * - cms_ai_space_site — sites the studio has opened to a service: one service of a site;
 * - cms_ai_gift — free units given: a row for every confirmed phone of the person, by its fingerprint, kept for good;
 * - cms_ai_client_view — who of the studio opened what of a client's chats and files.
 *
 * The down is refused while clients have anything here: older code would take their chats and projects for the studio's own.
 */
class m261226_100000_ai_client_spaces extends Migration
{
    private const ACCOUNT = '{{%cms_ai_account}}';
    private const SITE = '{{%cms_ai_space_site}}';
    private const GIFT = '{{%cms_ai_gift}}';
    private const VIEW = '{{%cms_ai_client_view}}';
    /** Tables of the space: [index => columns]. */
    private const SPACES = [
        '{{%cms_ai_project}}' => ['ai_project_space' => ['space_deal_id', 'kind', 'state']],
        '{{%cms_ai_chat}}' => ['ai_chat_space' => ['space_deal_id', 'owner_id', 'updated_at']],
        '{{%cms_ai_run}}' => ['ai_run_space' => ['space_deal_id', 'status']],
    ];

    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        $ascii = static fn(int $size, string $more = 'NOT NULL') => "VARCHAR($size) CHARACTER SET ascii COLLATE ascii_bin $more";
        foreach (self::SPACES as $table => $indexes) {
            if ($this->db->getTableSchema($table, true)->getColumn('space_deal_id') === null) {
                $this->addColumn($table, 'space_deal_id', $this->integer()->comment('The client service it belongs to, NULL - the studio'));
            }
            foreach ($indexes as $name => $columns) {
                if (!$this->hasIndex($table, $name)) {
                    $this->createIndex($name, $table, $columns);
                }
            }
        }
        if ($this->db->getTableSchema(self::ACCOUNT, true)->getColumn('client_people') === null) {
            $this->addColumn(self::ACCOUNT, 'client_people', $ascii(8, "NOT NULL DEFAULT 'all'"));
        }
        if ($this->db->getTableSchema(self::SITE, true) === null) {
            $this->createTable(self::SITE, [
                'id' => $this->primaryKey(),
                'cms_deal_id' => $this->integer()->notNull(),
                'kind' => $ascii(32),
                'record_id' => $this->integer()->notNull(),
                'created_by' => $this->integer(),
                'created_at' => $this->integer()->notNull(),
                'UNIQUE KEY ai_space_site_record (kind, record_id)',
                'KEY ai_space_site_deal (cms_deal_id)',
            ], $options);
        }
        if ($this->db->getTableSchema(self::GIFT, true) === null) {
            $this->createTable(self::GIFT, [
                'id' => $this->primaryKey(),
                'phone_hash' => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
                'user_id' => $this->integer()->notNull(),
                'cms_deal_id' => $this->integer()->notNull(),
                'units' => $this->bigInteger()->notNull(),
                'created_at' => $this->integer()->notNull(),
                'UNIQUE KEY ai_gift_phone (phone_hash)',
                'KEY ai_gift_user (user_id)',
                'KEY ai_gift_created (created_at)',
            ], $options);
        }
        if ($this->db->getTableSchema(self::VIEW, true) === null) {
            $this->createTable(self::VIEW, [
                'id' => $this->primaryKey(),
                'user_id' => $this->integer()->notNull(),
                'cms_deal_id' => $this->integer()->notNull(),
                'what' => $ascii(16),
                'chat_id' => $this->integer(),
                'ai_project_id' => $this->integer(),
                'name' => $this->string(1000)->comment('A file: its path or name'),
                'created_at' => $this->integer()->notNull(),
                'KEY ai_client_view_deal (cms_deal_id, created_at)',
            ], $options);
        }
    }

    public function safeDown()
    {
        $has = fn(string $table, array $where = []): bool => $this->db->getTableSchema($table, true) !== null
            && (new \yii\db\Query())->from($table)->where($where)->exists($this->db);
        foreach (array_keys(self::SPACES) as $table) {
            if ($this->db->getTableSchema($table, true)->getColumn('space_deal_id') !== null && $has($table, ['not', ['space_deal_id' => null]])) {
                echo "Откат отменён: у клиентов есть проекты и чаты SkeekS AI, прежний код принял бы их за проекты студии. Восстановите копию базы.\n";
                return false;
            }
        }
        foreach ([self::SITE => 'открытые клиентам сайты', self::GIFT => 'отметки о выданных бесплатных юнитах', self::VIEW => 'журнал просмотра переписки клиентов'] as $table => $what) {
            if ($has($table)) {
                echo "Откат отменён: в базе есть $what.\n";
                return false;
            }
        }
        foreach ([self::SITE, self::GIFT, self::VIEW] as $table) {
            if ($this->db->getTableSchema($table, true) !== null) {
                $this->dropTable($table);
            }
        }
        if ($this->db->getTableSchema(self::ACCOUNT, true)->getColumn('client_people') !== null) {
            $this->dropColumn(self::ACCOUNT, 'client_people');
        }
        foreach (self::SPACES as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                if ($this->hasIndex($table, $name)) {
                    $this->dropIndex($name, $table);
                }
            }
            if ($this->db->getTableSchema($table, true)->getColumn('space_deal_id') !== null) {
                $this->dropColumn($table, 'space_deal_id');
            }
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        foreach ($this->db->getSchema()->getTableIndexes($table, true) as $index) {
            if ($index->name === $name) {
                return true;
            }
        }
        return false;
    }
}
