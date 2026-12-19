<?php

use yii\db\Migration;

/**
 * A run handed to the executor without holding a connection: its own lease (fences an older delivery),
 * the number of deliveries, the deadline and the time of the executor's last call; the time limit of a run
 * comes from the project (cms_ai_project.run_minutes, 60 by default, up to 120).
 */
class m261219_120000_ai_run_executor_lease extends Migration
{
    private const RUN_COLUMNS = ['lease', 'deliveries', 'delivered_at', 'deadline_at', 'contact_at', 'time_limit'];

    public function safeUp()
    {
        $run = $this->db->getTableSchema('{{%cms_ai_run}}', true);
        $columns = [
            'lease' => 'VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL',
            'deliveries' => $this->smallInteger()->notNull()->defaultValue(0),
            'delivered_at' => $this->integer(),
            'deadline_at' => $this->integer(),
            'contact_at' => $this->integer(),
            'time_limit' => $this->integer(),
        ];
        foreach ($columns as $name => $type) {
            if ($run->getColumn($name) === null) {
                $this->addColumn('{{%cms_ai_run}}', $name, $type);
            }
        }
        if ($this->db->getTableSchema('{{%cms_ai_project}}', true)->getColumn('run_minutes') === null) {
            $this->addColumn('{{%cms_ai_project}}', 'run_minutes', $this->smallInteger());
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%cms_ai_project}}', true)->getColumn('run_minutes') !== null) {
            $this->dropColumn('{{%cms_ai_project}}', 'run_minutes');
        }
        $run = $this->db->getTableSchema('{{%cms_ai_run}}', true);
        foreach (array_reverse(self::RUN_COLUMNS) as $name) {
            if ($run->getColumn($name) !== null) {
                $this->dropColumn('{{%cms_ai_run}}', $name);
            }
        }
    }
}
