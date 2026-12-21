<?php

use yii\db\Migration;

/**
 * Pictures of a run (platform-plan crm/ai-units.md, sections 3.2 and 3.5): cms_ai_run.images — how many pictures the
 * executor's shared generator made for the run (skeeks-ai-runner, agentFinish.usage.images). Units count them at
 * params cmsAi.units.perImage each (RunUnits), the debit keeps the number in its journal entry (cms_ai_unit_entry.images).
 * 0 for older runs and for an executor that does not report the number. The down drops the column; the journal keeps
 * the numbers debited.
 */
class m261221_220000_ai_run_images extends Migration
{
    private const RUN = '{{%cms_ai_run}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::RUN, true)->getColumn('images') === null) {
            $this->addColumn(self::RUN, 'images', $this->integer()->notNull()->defaultValue(0));
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema(self::RUN, true)->getColumn('images') !== null) {
            $this->dropColumn(self::RUN, 'images');
        }
    }
}
