<?php

use yii\db\Migration;

/** What has happened to the service of a site made by a request, each thing once (SiteLife): bills that have extended it, notices to the employee, the handover. A repeated run changes nothing. */
class m270106_100000_ai_site_event extends Migration
{
    private const TABLE = '{{%cms_ai_site_event}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            return;
        }
        $this->createTable(self::TABLE, [
            'id' => $this->primaryKey(),
            'cms_lead_id' => $this->integer()->notNull()->comment('Сделка, по которой сделан сайт'),
            'cms_deal_id' => $this->integer()->notNull()->defaultValue(0)->comment('Услуга сайта, 0 — не про услугу'),
            'kind' => $this->string(16)->notNull()->comment('site — чья услуга, bill — счёт, given — передан, soon/today/remove/… — уведомление'),
            'ref' => $this->string(64)->notNull()->comment('Номер счёта, сайт или срок: с услугой и видом единственный'),
            'state' => $this->string(16)->null()->comment('Счёт: paid — продлил, short и gone — нет, before — оплачен раньше'),
            'end_at' => $this->integer()->null()->comment('Срок услуги после счёта или тот, о котором уведомление'),
            'was_at' => $this->integer()->null()->comment('Срок до счёта'),
            'created_at' => $this->integer()->notNull(),
            'done_at' => $this->integer()->null()->comment('Счёт: сайт включён; уведомление: больше не нужно'),
            'undone_at' => $this->integer()->null()->comment('Счёт перестал быть оплаченным'),
        ], $this->db->driverName === 'mysql' ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : null);
        $this->createIndex('cms_ai_site_event__once', self::TABLE, ['kind', 'ref', 'cms_deal_id'], true);
        $this->createIndex('cms_ai_site_event__deal', self::TABLE, ['cms_deal_id', 'kind']);
        $this->createIndex('cms_ai_site_event__lead', self::TABLE, 'cms_lead_id');
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            $this->dropTable(self::TABLE);
        }
    }
}
