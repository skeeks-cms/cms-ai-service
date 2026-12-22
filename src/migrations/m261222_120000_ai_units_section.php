<?php

use yii\db\Migration;

/**
 * The section «SkeekS AI» of the services:
 *
 * - cms_ai_account.open_key — the key of the form that created the service together with its account, unique: the form
 *   sent twice leaves one service (UnitServiceForm);
 * - the code `skeeks-ai` for the service type found until now by its name (params cmsAi.units.dealType): the type may
 *   then be renamed in the CRM. Needs cms_deal_type.code of skeeks/cms (m261222_100000); without it the step is skipped
 *   and `cms-ai-units/deal-type` sets the code after the core is updated.
 *
 * The down drops the column (a key guards only a repeated sending) and takes the code back.
 */
class m261222_120000_ai_units_section extends Migration
{
    private const ACCOUNT = '{{%cms_ai_account}}';
    private const TYPE = '{{%cms_deal_type}}';
    private const CODE = 'skeeks-ai';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::ACCOUNT, true)->getColumn('open_key') === null) {
            $this->addColumn(self::ACCOUNT, 'open_key', 'VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL');
        }
        if (!$this->hasIndex(self::ACCOUNT, 'ai_account_open_key')) {
            $this->createIndex('ai_account_open_key', self::ACCOUNT, 'open_key', true);
        }

        if (!$this->hasCode()) {
            echo "    > skeeks/cms has no codes of service types yet: run cms-ai-units/deal-type after its update.\n";
            return;
        }
        if ((new \yii\db\Query())->from(self::TYPE)->where(['code' => self::CODE])->exists($this->db)) {
            return;
        }
        $units = Yii::$app->params['cmsAi']['units'] ?? [];
        $name = trim((string)(is_array($units) ? ($units['dealType'] ?? '') : ''));
        $id = (new \yii\db\Query())->from(self::TYPE)->where(['name' => $name !== '' ? $name : 'SkeekS AI', 'code' => null])
            ->orderBy(['id' => SORT_ASC])->select('id')->scalar($this->db);
        if ($id) {
            $this->update(self::TYPE, ['code' => self::CODE], ['id' => (int)$id]);
        }
    }

    public function safeDown()
    {
        if ($this->hasCode()) {
            $this->update(self::TYPE, ['code' => null], ['code' => self::CODE]);
        }
        if ($this->hasIndex(self::ACCOUNT, 'ai_account_open_key')) {
            $this->dropIndex('ai_account_open_key', self::ACCOUNT);
        }
        if ($this->db->getTableSchema(self::ACCOUNT, true)->getColumn('open_key') !== null) {
            $this->dropColumn(self::ACCOUNT, 'open_key');
        }
    }

    private function hasCode(): bool
    {
        $schema = $this->db->getTableSchema(self::TYPE, true);
        return $schema !== null && $schema->getColumn('code') !== null;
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
