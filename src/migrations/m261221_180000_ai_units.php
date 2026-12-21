<?php

use yii\db\Migration;

/**
 * Units of SkeekS AI (platform-plan crm/ai-units.md, steps У2-1 and У2-2).
 *
 * - cms_ai_run.units, units_basis — what a closed run cost in units (1 000 000 units = 1 USD at the official API
 *   price) and how it was counted: tokens, time (the engine reported no tokens), not_started, unsaved (the CRM could
 *   not save the answer), unpriced (no rate for the model: units stay null). Filled by ChatApi::finish (RunUnits);
 *   older runs by `cms-ai-units/recalc`;
 * - cms_ai_account — the unit account of a CRM service (cms_deal, one account per service): balance (negative —
 *   debt), granted in the current term, the term's start, the last tariff, warning marks;
 * - cms_ai_unit_entry — the journal of the account, only appended: kind, signed amount, balance after the entry, the
 *   idempotency key `source` unique per account, the run, the project and the person, tokens and the rates used,
 *   tariff and term end of a grant, the bill, a comment;
 * - cms_ai_account_project — projects (sites) spending from an account, a project belongs to one account.
 *
 * No foreign keys to cms_deal, cms_site or cms_ai_run: a journal outlives a deleted chat or run and keeps its history.
 * The down drops the units columns (derived: `cms-ai-units/recalc` restores them) and refuses while the account
 * tables hold rows.
 */
class m261221_180000_ai_units extends Migration
{
    private const ACCOUNT = '{{%cms_ai_account}}';
    private const ENTRY = '{{%cms_ai_unit_entry}}';
    private const PROJECT = '{{%cms_ai_account_project}}';
    private const RUN = '{{%cms_ai_run}}';

    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        $ascii = static fn(int $length) => "VARCHAR($length) CHARACTER SET ascii COLLATE ascii_bin";

        $run = $this->db->getTableSchema(self::RUN, true);
        if ($run->getColumn('units') === null) {
            $this->addColumn(self::RUN, 'units', $this->bigInteger());
        }
        if ($run->getColumn('units_basis') === null) {
            $this->addColumn(self::RUN, 'units_basis', $ascii(16));
        }

        if ($this->db->getTableSchema(self::ACCOUNT, true) === null) {
            $this->createTable(self::ACCOUNT, [
                'id' => $this->primaryKey(),
                'cms_deal_id' => $this->integer()->notNull(),
                'balance' => $this->bigInteger()->notNull()->defaultValue(0),
                'granted' => $this->bigInteger()->notNull()->defaultValue(0),
                'term_started_at' => $this->integer(),
                'tariff' => $ascii(64),
                'warned_at' => $this->integer(),
                'expiry_warned_at' => $this->integer(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ], $options);
        }
        if (!$this->hasIndex(self::ACCOUNT, 'ai_account_deal')) {
            $this->createIndex('ai_account_deal', self::ACCOUNT, 'cms_deal_id', true);
        }

        if ($this->db->getTableSchema(self::ENTRY, true) === null) {
            $this->createTable(self::ENTRY, [
                'id' => $this->bigPrimaryKey(),
                'account_id' => $this->integer()->notNull(),
                'kind' => $ascii(16) . ' NOT NULL',
                'amount' => $this->bigInteger()->notNull(),
                'balance_after' => $this->bigInteger()->notNull(),
                'source' => $ascii(100) . ' NOT NULL',
                'run_id' => $this->integer(),
                'site_id' => $this->integer(),
                'user_id' => $this->integer(),
                'engine' => $ascii(64),
                'model' => $this->string(100),
                'tokens_input' => $this->bigInteger(),
                'tokens_cached' => $this->bigInteger(),
                'tokens_output' => $this->bigInteger(),
                'images' => $this->integer(),
                'rate_input' => $this->decimal(14, 6),
                'rate_cached' => $this->decimal(14, 6),
                'rate_output' => $this->decimal(14, 6),
                'rate_factor' => $this->decimal(10, 6),
                'basis' => $ascii(16),
                'tariff' => $ascii(64),
                'term_end' => $this->integer(),
                'bill_id' => $this->integer(),
                'comment' => $this->string(1000),
                'created_by' => $this->integer(),
                'created_at' => $this->integer()->notNull(),
            ], $options);
        }
        if (!$this->hasIndex(self::ENTRY, 'ai_unit_entry_source')) {
            $this->createIndex('ai_unit_entry_source', self::ENTRY, ['account_id', 'source'], true);
        }
        if (!$this->hasIndex(self::ENTRY, 'ai_unit_entry_run')) {
            $this->createIndex('ai_unit_entry_run', self::ENTRY, 'run_id');
        }
        if (!$this->hasIndex(self::ENTRY, 'ai_unit_entry_kind')) {
            $this->createIndex('ai_unit_entry_kind', self::ENTRY, ['account_id', 'kind', 'created_at']);
        }
        if (!isset($this->db->getTableSchema(self::ENTRY, true)->foreignKeys['ai_unit_entry_account'])) {
            $this->addForeignKey('ai_unit_entry_account', self::ENTRY, 'account_id', self::ACCOUNT, 'id', 'RESTRICT');
        }

        if ($this->db->getTableSchema(self::PROJECT, true) === null) {
            $this->createTable(self::PROJECT, [
                'id' => $this->primaryKey(),
                'account_id' => $this->integer()->notNull(),
                'site_id' => $this->integer()->notNull(),
                'created_by' => $this->integer(),
                'created_at' => $this->integer()->notNull(),
            ], $options);
        }
        if (!$this->hasIndex(self::PROJECT, 'ai_account_project_site')) {
            $this->createIndex('ai_account_project_site', self::PROJECT, 'site_id', true);
        }
        if (!isset($this->db->getTableSchema(self::PROJECT, true)->foreignKeys['ai_account_project_account'])) {
            $this->addForeignKey('ai_account_project_account', self::PROJECT, 'account_id', self::ACCOUNT, 'id', 'CASCADE');
        }
    }

    public function safeDown()
    {
        foreach ([self::ENTRY => 'journal entries', self::ACCOUNT => 'unit accounts', self::PROJECT => 'project bindings'] as $table => $what) {
            if ($this->db->getTableSchema($table, true) !== null && (new \yii\db\Query())->from($table)->exists($this->db)) {
                echo "Откат невозможен: в $table есть данные ($what). Восстановите копию базы.\n";
                return false;
            }
        }
        foreach ([self::PROJECT, self::ENTRY, self::ACCOUNT] as $table) {
            if ($this->db->getTableSchema($table, true) !== null) {
                $this->dropTable($table);
            }
        }
        $run = $this->db->getTableSchema(self::RUN, true);
        foreach (['units_basis', 'units'] as $column) {
            if ($run !== null && $run->getColumn($column) !== null) {
                $this->dropColumn(self::RUN, $column);
            }
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        if ($this->db->getTableSchema($table, true) === null) {
            return false;
        }
        foreach ($this->db->getSchema()->getTableIndexes($table, true) as $index) {
            if ($index->name === $name) {
                return true;
            }
        }
        return false;
    }
}
