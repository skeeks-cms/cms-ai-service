<?php

use yii\db\Migration;

/**
 * Several executors (Servers): where a client's service lives and which server a run is on — NULL is the first one, so nothing is moved — and what was last heard of each.
 */
class m270114_100000_ai_servers extends Migration
{
    private const ACCOUNT = '{{%cms_ai_account}}';
    private const RUN = '{{%cms_ai_run}}';
    private const SERVER = '{{%cms_ai_server}}';
    private const CODE = 'VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin';

    public function safeUp()
    {
        foreach ([self::ACCOUNT => 'Server of the service, null — main, empty — none yet', self::RUN => 'Server the run is on, null — main'] as $table => $what) {
            if ($this->db->getTableSchema($table, true)->getColumn('server') === null) {
                $this->addColumn($table, 'server', self::CODE . " NULL DEFAULT NULL COMMENT '$what'");
            }
        }
        if ($this->db->getTableSchema(self::ACCOUNT, true)->getColumn('country') === null) {
            $this->addColumn(self::ACCOUNT, 'country', "CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL COMMENT 'Country the service is kept in, ISO 3166; null — not said'");
        }
        if ($this->db->getTableSchema(self::SERVER, true) === null) {
            $time = fn(string $what) => $this->integer()->unsigned()->notNull()->defaultValue(0)->comment($what);
            $this->createTable(self::SERVER, [
                'code' => self::CODE . ' NOT NULL PRIMARY KEY',
                'checked_at' => $time('The last check'),
                'answered_at' => $time('The last good answer to a check'),
                'failed_since' => $time('Silent since, 0 — answers'),
                'silent_until' => $time('Nobody waits for it before'),
                'facts' => $this->text()->comment('What it told: version, runs, disk, backup (JSON)'),
                'told' => $this->text()->comment('Troubles the administrators know of (JSON)'),
            ], 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB');
        }
    }

    public function safeDown()
    {
        // Files of these services are on another machine: without the column they would be looked for on the first one.
        foreach ([self::ACCOUNT, self::RUN] as $table) {
            if ((new \yii\db\Query())->from($table)->where(['not', ['server' => null]])->andWhere(['not in', 'server', ['', 'main']])->exists($this->db)) {
                echo "Some services or runs are on another server than main: move them back first.\n";
                return false;
            }
        }
        $this->dropTable(self::SERVER);
        $this->dropColumn(self::RUN, 'server');
        $this->dropColumn(self::ACCOUNT, 'country');
        $this->dropColumn(self::ACCOUNT, 'server');
    }
}
