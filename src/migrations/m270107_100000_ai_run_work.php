<?php

use yii\db\Migration;

/**
 * Two marks of the common tables a special work of a project needs (RunWork): the run the mode «Подтверждать за меня» is given for, and who pays for a run. They came with
 * migrations that have moved to the package of that work (names unchanged): an installation that had them applied has the columns and gets nothing here.
 */
class m270107_100000_ai_run_work extends Migration
{
    private const CHAT = '{{%cms_ai_chat}}';
    private const RUN = '{{%cms_ai_run}}';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::CHAT, true)->getColumn('approval_run') === null) {
            $this->addColumn(self::CHAT, 'approval_run', $this->integer()->comment('The mode is for this run only'));
        }
        if ($this->db->getTableSchema(self::RUN, true)->getColumn('free') === null) {
            $this->addColumn(self::RUN, 'free', 'VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin');
        }
    }

    public function safeDown()
    {
        // While the tables of that work are here, the columns are of its own migrations and go with them.
        if ($this->db->getTableSchema('{{%cms_ai_site_brief}}', true) === null && $this->db->getTableSchema(self::CHAT, true)->getColumn('approval_run') !== null) {
            // Given for one run: older code would take it for the choice of the person.
            $this->update(self::CHAT, ['approval' => null, 'approval_record' => null], ['not', ['approval_run' => null]]);
            $this->dropColumn(self::CHAT, 'approval_run');
        }
        if ($this->db->getTableSchema('{{%cms_ai_site_build}}', true) === null && $this->db->getTableSchema(self::RUN, true)->getColumn('free') !== null) {
            $this->dropColumn(self::RUN, 'free');
        }
    }
}
