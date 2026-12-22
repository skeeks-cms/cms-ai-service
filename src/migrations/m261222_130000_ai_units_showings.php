<?php

use yii\db\Migration;
use yii\db\Query;
use yii\helpers\Json;

/**
 * The ready tabs of the section «SkeekS AI» (AdminAiUnitAccountController): «Все» — the default one, «Действующие»,
 * «Мало юнитов», «Скоро закончатся», «Закончились», «С долгом». Public tabs of every site; a site that already has named
 * tabs of the section keeps them, an unnamed default tab made by the first opening becomes «Все».
 */
class m261222_130000_ai_units_showings extends Migration
{
    private const KEY = 'cmsAiService/admin-ai-unit-account/index';
    private const WIDGET = 'skeeks\\cms\\backend\\widgets\\FiltersWidget';
    private const FILTERS = ['q', 'state'];

    /** name => [priority, the value of the filter «Состояние»] */
    private const TABS = [
        'Все' => [10, ''],
        'Действующие' => [20, 'acting'],
        'Мало юнитов' => [30, 'low'],
        'Скоро закончатся' => [40, 'expiring'],
        'Закончились' => [50, 'ended'],
        'С долгом' => [60, 'debt'],
    ];

    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%backend_showing}}', true) === null) {
            return;
        }
        $now = time();
        foreach ((new Query())->select('id')->from('{{%cms_site}}')->column($this->db) as $siteId) {
            $rows = (new Query())->from('{{%backend_showing}}')->andWhere(['key' => self::KEY, 'cms_site_id' => (int)$siteId, 'cms_user_id' => null])->all($this->db);
            $names = array_filter(array_map(static fn(array $row) => trim((string)$row['name']), $rows));
            // Tabs people made stay as they are; a run stopped halfway goes on.
            if (array_diff($names, array_keys(self::TABS))) {
                continue;
            }
            $default = null;
            foreach ($rows as $row) {
                if ((int)$row['is_default'] === 1 && trim((string)$row['name']) === '') {
                    $default = $row;
                    break;
                }
            }
            foreach (self::TABS as $name => [$priority, $state]) {
                if (in_array($name, $names, true)) {
                    continue;
                }
                $columns = ['updated_at' => $now, 'name' => $name, 'priority' => $priority,
                    'config_jsoned' => Json::encode([self::WIDGET => [self::KEY => [
                        'visibleFilters' => self::FILTERS, 'filterValues' => ['q' => '', 'state' => $state],
                    ]]])];
                if ($name === 'Все' && $default) {
                    $this->update('{{%backend_showing}}', $columns, ['id' => (int)$default['id']]);
                    continue;
                }
                $this->insert('{{%backend_showing}}', $columns + ['created_at' => $now, 'cms_user_id' => null, 'cms_site_id' => (int)$siteId,
                    'is_default' => $name === 'Все' ? 1 : 0, 'key' => self::KEY]);
            }
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%backend_showing}}', true) === null) {
            return;
        }
        // Only the tabs without an author: a public tab a person made under the same name stays.
        $this->delete('{{%backend_showing}}', ['key' => self::KEY, 'cms_user_id' => null, 'created_by' => null, 'name' => array_keys(self::TABS)]);
    }
}
