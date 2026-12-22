<?php

use yii\db\Migration;

/**
 * A chat opened from a card of the CRM remembers the record of any kind (platform-plan crm/ai-projects.md, step П3), not
 * only a company: `record_kind` and `record_id` instead of `company_id`. Chats opened from a company keep their record.
 * The old column stays and is not read any more.
 *
 * Repeatable. The down gives companies back to `company_id` and refuses while a chat has a record of another kind.
 */
class m261223_100000_ai_chat_record extends Migration
{
    private const CHAT = '{{%cms_ai_chat}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::CHAT, true)->getColumn('record_kind') === null) {
            $this->execute('ALTER TABLE ' . self::CHAT . ' ADD COLUMN `record_kind` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER `company_id`');
        }
        if ($this->db->getTableSchema(self::CHAT, true)->getColumn('record_id') === null) {
            $this->execute('ALTER TABLE ' . self::CHAT . ' ADD COLUMN `record_id` INT NULL AFTER `record_kind`');
        }
        $this->update(self::CHAT, ['record_kind' => 'cms_company', 'record_id' => new \yii\db\Expression('company_id')], ['and', ['record_kind' => null], ['>', 'company_id', 0]]);
    }

    public function safeDown()
    {
        $schema = $this->db->getTableSchema(self::CHAT, true);
        if ($schema->getColumn('record_kind') === null) {
            return true;
        }
        if ((new \yii\db\Query())->from(self::CHAT)->where(['not', ['record_kind' => null]])->andWhere(['<>', 'record_kind', 'cms_company'])->exists($this->db)) {
            echo "Есть чаты, открытые из карточек клиентов, услуг или сделок: прежняя схема их записи не вмещает. Верните копию базы.\n";
            return false;
        }
        $this->update(self::CHAT, ['company_id' => new \yii\db\Expression('record_id')], ['record_kind' => 'cms_company']);
        $this->dropColumn(self::CHAT, 'record_id');
        $this->dropColumn(self::CHAT, 'record_kind');
        return true;
    }
}
