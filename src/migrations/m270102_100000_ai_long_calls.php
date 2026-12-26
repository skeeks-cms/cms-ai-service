<?php

use yii\db\Migration;

/**
 * Calls of a model so long that its supplier counts them at another price (ModelCatalog::long): their part of the run's tokens, for its cost and units;
 * `compact` — the employee asked to fold the history of the chat up before this run.
 */
class m270102_100000_ai_long_calls extends Migration
{
    private const RUN = '{{%cms_ai_run}}';

    public function safeUp()
    {
        $columns = $this->db->getTableSchema(self::RUN, true)->columns;
        foreach ($this->added() as $name => $type) {
            isset($columns[$name]) || $this->addColumn(self::RUN, $name, $type);
        }
    }

    public function safeDown()
    {
        $columns = $this->db->getTableSchema(self::RUN, true)->columns;
        foreach (array_keys($this->added()) as $name) {
            isset($columns[$name]) && $this->dropColumn(self::RUN, $name);
        }
    }

    private function added(): array
    {
        return [
            'long_calls' => $this->integer()->notNull()->defaultValue(0),
            'long_input' => $this->bigInteger()->notNull()->defaultValue(0),
            'long_cached' => $this->bigInteger()->notNull()->defaultValue(0),
            'long_output' => $this->bigInteger()->notNull()->defaultValue(0),
            'compact' => $this->boolean()->notNull()->defaultValue(0),
        ];
    }
}
