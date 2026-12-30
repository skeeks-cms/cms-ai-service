<?php
/**
 * Migrations of SkeekS AI on a clean database and on the stand database.
 *
 * Clean database: a separate MariaDB database of the stand (default skeeks_release_migration_test)
 * gets only the table the migrations refer to (cms_project, structure copied from the stand), then
 * all migrations of the package up, a repeated up with nothing to do, all down, and up again. The
 * schema of every cms_ai_* table after a clean run must equal the stand's (the stand got the same
 * migrations one by one since November 2026). The units (m261221_180000): the down refuses while an account holds rows
 * (the pictures of runs, m261221_220000, and the units of runs, m261221_200000, go down before it and drop images of runs
 * and account_id of chats and runs),
 * an up stopped after its first statement is finished by the next one. Stand database: no pending migration of the package.
 * The test removes the tables it created in the separate database; the stand database is only read.
 * The migrate tool prints its progress to STDOUT; the verdict is the last line.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/migrations-db.php
 */

declare(strict_types=1);

if (getenv('SKEEKS_AI_TEST') !== 'local') {
    throw new RuntimeException('Set SKEEKS_AI_TEST=local.');
}
define('ROOT_DIR', '/app');
require ROOT_DIR . '/vendor/skeeks/cms/bootstrap.php';
if (!defined('SKEEKS_LOCAL_STAND') || SKEEKS_LOCAL_STAND !== true) {
    throw new RuntimeException('Local stand required.');
}
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [
    Yiisoft\Config\Modifier\RecursiveMerge::groups('console', 'console-' . ENV, 'params', 'params-console-' . ENV),
], 'params-console-' . ENV);
new yii\console\Application($config->get('console-' . ENV));

$stand = Yii::$app->db;
$standName = (string)$stand->createCommand('SELECT DATABASE()')->queryScalar();
$testName = getenv('SKEEKS_AI_TEST_DB') ?: 'skeeks_release_migration_test';
if ($testName === $standName || !preg_match('/^[a-z0-9_]+$/D', $testName)) {
    throw new RuntimeException('A separate test database is required.');
}
$stand->createCommand("CREATE DATABASE IF NOT EXISTS `$testName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")->execute();
Yii::$app->set('aiTestDb', [
    'class' => yii\db\Connection::class,
    'dsn' => preg_replace('/dbname=[^;]+/', 'dbname=' . $testName, $stand->dsn),
    'username' => $stand->username, 'password' => $stand->password, 'charset' => $stand->charset,
    'tablePrefix' => $stand->tablePrefix,
]);
$test = Yii::$app->aiTestDb;
$path = '@skeeks/cms/ai/service/migrations';
$history = '{{%migration_cms_ai_test}}';
$count = count(glob(Yii::getAlias($path) . '/m*.php'));
$checks = 0;
/** How many migrations are to go down for this one to go too. */
$since = static fn(string $name): int => count(array_filter(glob(Yii::getAlias($path) . '/m*.php'), static fn(string $file): bool => basename($file) >= $name));
$fail = static function (string $what) {
    throw new RuntimeException($what);
};
$aiTables = static fn(yii\db\Connection $db): array => $db->createCommand("SHOW TABLES LIKE 'cms\\_ai\\_%'")->queryColumn();
$schemaOf = static function (yii\db\Connection $db, string $table): string {
    $sql = (string)$db->createCommand("SHOW CREATE TABLE `$table`")->queryOne()['Create Table'];
    // The order of columns depends on when each was added; a package that extends this one may have columns of its own here (cms-skeeks-site: site_set).
    $lines = array_filter(array_map(static fn(string $l): string => rtrim(trim($l), ','), explode("\n", preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql))), static fn(string $l): bool => !str_starts_with($l, '`site_set`'));
    sort($lines);
    return implode("\n", $lines);
};
$migrate = static function (string $action, array $args = [], string $db = 'aiTestDb') use ($path, $history): int {
    ob_start();
    try {
        return (int)Yii::$app->runAction('migrate/' . $action, array_merge($args, [
            'migrationPath' => [$path], 'migrationNamespaces' => [], 'db' => $db,
            'migrationTable' => $history, 'interactive' => 0,
        ]));
    } finally {
        $GLOBALS['migrateOutput'] = ob_get_clean();
    }
};
$cleanup = static function () use ($test, $aiTables, $history) {
    $test->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    foreach ($aiTables($test) as $table) {
        $test->createCommand()->dropTable($table)->execute();
    }
    if ($test->getTableSchema($history, true)) {
        $test->createCommand()->dropTable($history)->execute();
    }
    $test->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
};

/*
 * A database whose default character set is utf8, as on skeeks.com production (21.12.2026): the early migrations
 * created their tables without options there and an emoji in an engine's answer was refused. A fresh install must
 * come out utf8mb4 (explicit table options); a database left in utf8 by the old migrations is converted by
 * m261221_120000 column by column — type, NULL, DEFAULT, COMMENT kept, ascii columns untouched — to the same schema
 * as a fresh install, and a second run of it does nothing. Texts with emoji go into messages, the run's progress and
 * chats.
 */
$utf8Database = static function () use ($stand, $test, $testName, $migrate, $cleanup, $schemaOf, $aiTables, $fail, $since): int {
    // The same test database with utf8 as its default for the time of this part (the stand's user may not create
    // databases); the tables of the clean run are removed first, cms_project and cms_site stay (utf8mb4 copies).
    $checks = 0;
    $cleanup();
    $test->createCommand("ALTER DATABASE `$testName` CHARACTER SET utf8 COLLATE utf8_general_ci")->execute();
    $db = $test;
    $prefix = $db->tablePrefix;
    try {
        $utf8Columns = static fn(): array => $db->createCommand("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'cms\\_ai\\_%' AND CHARACTER_SET_NAME IN ('utf8', 'utf8mb3')")->queryColumn();
        $utf8Tables = static fn(): array => $db->createCommand("SELECT TABLE_NAME FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'cms\\_ai\\_%' AND TABLE_COLLATION NOT LIKE 'utf8mb4%'")->queryColumn();
        $sameAsStand = static function (string $when) use ($db, $stand, $aiTables, $schemaOf, $fail, &$checks) {
            foreach ($aiTables($db) as $table) {
                $checks++;
                if ($schemaOf($db, $table) !== $schemaOf($stand, $table)) {
                    $fail("utf8 database, $when: schema of $table differs from the stand.\nhere: " . $schemaOf($db, $table)
                        . "\nstand: " . $schemaOf($stand, $table));
                }
            }
        };
        $emoji = 'Готово 👍🚀';
        $writeEmoji = static function () use ($db, $emoji): array {
            $now = time();
            $project = $db->getTableSchema('{{%cms_ai_chat}}', true)->getColumn('ai_project_id') !== null ? ['ai_project_id' => 1] : [];
            $db->createCommand()->insert('{{%cms_ai_chat}}', $project + ['owner_id' => 1, 'site_id' => 1, 'title' => $emoji, 'updated_at' => $now])->execute();
            $chat = (int)$db->lastInsertID;
            $db->createCommand()->insert('{{%cms_ai_chat_message}}', ['chat_id' => $chat, 'role' => 'assistant', 'text' => $emoji, 'created_at' => $now])->execute();
            $message = (int)$db->lastInsertID;
            $db->createCommand()->insert('{{%cms_ai_run}}', ['chat_id' => $chat, 'message_id' => $message, 'request_key' => str_repeat('a', 64),
                'engine' => 'test', 'status' => 'done', 'state' => '{}', 'error' => $emoji, 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now])->execute();
            $run = (int)$db->lastInsertID;
            $db->createCommand()->insert('{{%cms_ai_run_event}}', ['run_id' => $run, 'chat_id' => $chat, 'type' => 'progress', 'text' => $emoji,
                'data' => json_encode(['text' => $emoji], JSON_UNESCAPED_UNICODE), 'created_at' => $now])->execute();
            $read = [
                (string)(new yii\db\Query())->from('{{%cms_ai_chat}}')->select('title')->where(['id' => $chat])->scalar($db),
                (string)(new yii\db\Query())->from('{{%cms_ai_chat_message}}')->select('text')->where(['id' => $message])->scalar($db),
                (string)(new yii\db\Query())->from('{{%cms_ai_run}}')->select('error')->where(['id' => $run])->scalar($db),
                (string)(new yii\db\Query())->from('{{%cms_ai_run_event}}')->select('text')->where(['run_id' => $run])->scalar($db),
            ];
            $db->createCommand()->delete('{{%cms_ai_chat}}', ['id' => $chat])->execute();
            return $read;
        };

        // A fresh install on the utf8 database: every table and text column utf8mb4, the same schema as the stand.
        if ($migrate('up') !== 0) {
            $fail("utf8 database: up failed:\n" . $GLOBALS['migrateOutput']);
        }
        $checks++;
        if ($utf8Columns() || $utf8Tables()) {
            $fail('utf8 database, fresh install: still utf8 — ' . implode(', ', array_merge($utf8Tables(), $utf8Columns())));
        }
        $sameAsStand('fresh install');
        $checks++;
        if ($writeEmoji() !== array_fill(0, 4, $emoji)) {
            $fail('utf8 database, fresh install: emoji not kept.');
        }

        // The state the old migrations left: the tables they created without options are utf8 except the columns
        // declared explicitly (ascii keys, utf8mb4_bin paths and sessions). Down 14: the brief of a site (m261229_100000), the proposal for the memory (m261228_100000), the limits of connections (m261227_120000), the spaces of clients (m261226_100000), the modes of confirmation (m261225_100000), the targets (m261224_100000), the record of a chat (m261223_100000), the projects (m261222_200000), the section of units (m261222_120000, m261222_130000), the pictures of runs (m261221_220000),
        // the units of runs (m261221_200000) and the units (m261221_180000, its tables did not exist then), then the conversion.
        if ($migrate('down', [$since('m261221_120000')]) !== 0) {
            $fail("utf8 database: down of the conversion failed:\n" . $GLOBALS['migrateOutput']);
        }
        $old = ['cms_ai_task_request', 'cms_ai_chat', 'cms_ai_chat_message', 'cms_ai_project', 'cms_ai_attachment',
            'cms_ai_engine_session', 'cms_ai_draft_job', 'cms_ai_run', 'cms_ai_run_event'];
        foreach ($old as $table) {
            $parts = ['DEFAULT CHARACTER SET utf8 COLLATE utf8_general_ci'];
            $columns = $db->createCommand("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLLATION_NAME = 'utf8mb4_unicode_ci'", [':t' => $prefix . $table])->queryAll();
            foreach ($columns as $c) {
                $parts[] = "MODIFY `{$c['COLUMN_NAME']}` {$c['COLUMN_TYPE']} CHARACTER SET utf8 COLLATE utf8_general_ci "
                    . ($c['IS_NULLABLE'] === 'YES' ? 'NULL' : 'NOT NULL')
                    . ($c['COLUMN_DEFAULT'] !== null && $c['COLUMN_DEFAULT'] !== 'NULL' ? ' DEFAULT ' . $c['COLUMN_DEFAULT'] : '')
                    . ($c['COLUMN_COMMENT'] !== '' ? ' COMMENT ' . $db->quoteValue($c['COLUMN_COMMENT']) : '');
            }
            $db->createCommand("ALTER TABLE `$prefix$table` " . implode(', ', $parts))->execute();
        }
        $db->createCommand("ALTER TABLE `{$prefix}cms_ai_run_event` MODIFY `text` varchar(1000) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL DEFAULT '' COMMENT 'Проверка комментария'")->execute();
        $before = count($utf8Columns());
        $checks++;
        try {
            $writeEmoji();
            $fail('utf8 database, old state: emoji were accepted — the old state is not reproduced.');
        } catch (yii\db\Exception $refused) {
            if (stripos($refused->getMessage(), 'Incorrect string value') === false) {
                throw $refused;
            }
        }

        // The conversion: only the utf8 columns and the table defaults; the result is the fresh install's schema.
        if ($migrate('up') !== 0) {
            $fail("utf8 database: the conversion failed:\n" . $GLOBALS['migrateOutput']);
        }
        $converted = substr_count((string)$GLOBALS['migrateOutput'], 'utf8 column(s) to utf8mb4');
        $checks++;
        if ($before === 0 || $converted !== count($old) || $utf8Columns() || $utf8Tables()) {
            $fail("utf8 database: conversion incomplete ($before columns, $converted tables): " . implode(', ', array_merge($utf8Tables(), $utf8Columns())));
        }
        $checks++;
        $comment = $db->createCommand("SELECT COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = :t AND COLUMN_NAME = 'text'", [':t' => $prefix . 'cms_ai_run_event'])->queryScalar();
        if ($comment !== 'Проверка комментария') {
            $fail("utf8 database: the column comment was not kept ($comment).");
        }
        $db->createCommand("ALTER TABLE `{$prefix}cms_ai_run_event` MODIFY `text` varchar(1000) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''")->execute();
        $sameAsStand('after the conversion');
        $checks++;
        if ($writeEmoji() !== array_fill(0, 4, $emoji)) {
            $fail('utf8 database, after the conversion: emoji not kept.');
        }

        // Fixed by hand or converted already: the migration does nothing.
        $snapshot = array_map(static fn($t) => $schemaOf($db, $t), $aiTables($db));
        if ($migrate('down', [$since('m261221_120000')]) !== 0 || $migrate('up') !== 0) {
            $fail("utf8 database: the repeated conversion failed:\n" . $GLOBALS['migrateOutput']);
        }
        $checks++;
        if (str_contains((string)$GLOBALS['migrateOutput'], 'utf8 column(s) to utf8mb4')
            || array_map(static fn($t) => $schemaOf($db, $t), $aiTables($db)) !== $snapshot) {
            $fail("utf8 database: the repeated conversion changed something:\n" . $GLOBALS['migrateOutput']);
        }
    } finally {
        $cleanup();
        $test->createCommand("ALTER DATABASE `$testName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")->execute();
    }

    return $checks;
};

$createdProject = false;
$exit = 0;
try {
    $cleanup();
    if (!$test->getTableSchema('{{%cms_project}}', true)) {
        $test->createCommand("CREATE TABLE `{$test->tablePrefix}cms_project` LIKE `$standName`.`{$stand->tablePrefix}cms_project`")->execute();
        $createdProject = true;
    }
    // The sites the legacy drop checks files against (step З1в-7): one site; the stand's pilot folders imported by
    // m261124_180000 belong to a site absent here and are not «to move».
    $createdSite = false;
    if (!$test->getTableSchema('{{%cms_site}}', true)) {
        $test->createCommand("CREATE TABLE `{$test->tablePrefix}cms_site` LIKE `$standName`.`{$stand->tablePrefix}cms_site`")->execute();
        $test->createCommand()->insert('{{%cms_site}}', ['id' => 1, 'name' => 'Проверка'])->execute();
        $createdSite = true;
    }

    // Clean database: all up.
    if ($migrate('up') !== 0) {
        $fail("up failed:\n" . $GLOBALS['migrateOutput']);
    }
    $applied = (int)(new yii\db\Query())->from($history)->where(['like', 'version', 'm2'])->count('*', $test);
    $checks++;
    if ($applied !== $count) {
        $fail("Applied $applied of $count migrations.");
    }
    // The same schema as the stand's tables.
    $standTables = $aiTables($stand);
    $cleanTables = $aiTables($test);
    sort($standTables);
    sort($cleanTables);
    $checks++;
    // The stand may have other packages with tables of their own (cms-skeeks-site, cms-ai-client); none of them is made here.
    $standTables = array_values(array_filter($standTables, static fn(string $table): bool => in_array($table, $cleanTables, true) || !preg_match('/cms_ai_(site_|client_session)/', $table)));
    if ($standTables !== $cleanTables) {
        $fail('Tables differ: stand ' . implode(',', $standTables) . ' / clean ' . implode(',', $cleanTables));
    }
    foreach ($cleanTables as $table) {
        $checks++;
        if ($schemaOf($test, $table) !== $schemaOf($stand, $table)) {
            $fail("Schema of $table differs from the stand.\nclean: " . $schemaOf($test, $table) . "\nstand: " . $schemaOf($stand, $table));
        }
    }
    // A repeated up has nothing to do (the migrate tool prints to STDOUT: count the history).
    $rows = (int)(new yii\db\Query())->from($history)->count('*', $test);
    $checks++;
    if ($migrate('up') !== 0 || (int)(new yii\db\Query())->from($history)->count('*', $test) !== $rows) {
        $fail('Repeated up was not empty.');
    }
    // Checks of connections (m261231_150000): a table and an index of runs, down and up again; figures of a check are not kept for the down.
    $test->createCommand()->insert('{{%cms_ai_engine_check}}', ['engine' => 'codex', 'status' => 'ok', 'checked_at' => 1])->execute();
    $check = static fn(): array => [$test->getTableSchema('{{%cms_ai_engine_check}}', true) !== null, (bool)$test->createCommand("SHOW INDEX FROM {{%cms_ai_run}} WHERE Key_name = 'ai_run_engine_finished'")->queryOne()];
    $checks++;
    if ($check() !== [true, true] || $migrate('down', [$since('m261231_150000')]) !== 0 || $check() !== [false, false] || $migrate('up') !== 0 || $check() !== [true, true]) {
        $fail("The down of the checks of connections:\n" . $GLOBALS['migrateOutput']);
    }
    // Marks of a special work (m270107_100000): without the tables of the package of that work they go with this migration; the mode given for one run goes with its mark, or
    // older code would take it for the choice of the person.
    $test->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    foreach ([[901, null], [902, 5]] as [$id, $run]) {
        $test->createCommand()->insert('{{%cms_ai_chat}}', ['id' => $id, 'owner_id' => 1, 'site_id' => 1, 'ai_project_id' => 1, 'engine' => 'codex', 'title' => 'x', 'updated_at' => 1, 'approval' => 'auto', 'approval_record' => 'quick_site:1', 'approval_run' => $run])->execute();
    }
    $checks++;
    $modes = static fn(): array => (new yii\db\Query())->from('{{%cms_ai_chat}}')->where(['id' => [901, 902]])->select('approval')->orderBy('id')->column($test);
    if ($migrate('down', [$since('m270107_100000')]) !== 0 || $test->getTableSchema('{{%cms_ai_chat}}', true)->getColumn('approval_run') !== null || $test->getTableSchema('{{%cms_ai_run}}', true)->getColumn('free') !== null || $modes() !== ['auto', null]) {
        $fail("The down of the marks of a special work:\n" . $GLOBALS['migrateOutput']);
    }
    if ($migrate('down', [$since('m261228_100001') - $since('m270107_100000')]) !== 0) {
        $fail("The down to the proposal for the memory:\n" . $GLOBALS['migrateOutput']);
    }
    $test->createCommand()->delete('{{%cms_ai_chat}}', ['id' => [901, 902]])->execute();
    $test->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
    // A proposal for the memory (m261228_100000): two columns, up twice and down twice.
    $checks++;
    $columns = static fn(): array => [$test->getTableSchema('{{%cms_ai_chat}}', true)->getColumn('memory_proposal') !== null, $test->getTableSchema('{{%cms_ai_project_rules_edition}}', true)->getColumn('chat_id') !== null];
    if ($columns() !== [true, true] || $migrate('down', [1]) !== 0 || $columns() !== [false, false]) {
        $fail("The down of the proposal for the memory:\n" . $GLOBALS['migrateOutput']);
    }
    // Limits of connections (m261227_120000): what the executor reported, nothing to keep; one row for a period of a connection.
    $limit = ['engine' => 'codex', 'period' => 300, 'used_percent' => 41.5, 'received_at' => 1];
    $test->createCommand()->insert('{{%cms_ai_engine_limit}}', $limit)->execute();
    $checks++;
    try {
        $test->createCommand()->insert('{{%cms_ai_engine_limit}}', $limit)->execute();
        $fail('Two rows for one period of a connection.');
    } catch (yii\db\IntegrityException $e) {
    }
    $checks++;
    if ($migrate('down', [1]) !== 0 || $test->getTableSchema('{{%cms_ai_engine_limit}}', true) !== null || $test->getTableSchema('{{%cms_ai_engine_limit_log}}', true) !== null) {
        $fail("The down of limits:\n" . $GLOBALS['migrateOutput']);
    }
    // Spaces of clients (m261226_100000): the down is refused while a client has a chat, a project, a gift or a line of the journal —
    // older code would take his chats for the studio's; the studio's own rows do not hold it. It stays down here, the modes go next.
    $test->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    $test->createCommand()->insert('{{%cms_ai_chat}}', ['owner_id' => 1, 'site_id' => 1, 'ai_project_id' => 1, 'engine' => 'codex', 'title' => 'x', 'updated_at' => 1])->execute();
    $studioChat = (int)$test->lastInsertID;
    $client = [
        'cms_ai_chat' => ['owner_id' => 1, 'site_id' => 1, 'ai_project_id' => 1, 'space_deal_id' => 7, 'engine' => 'codex', 'title' => 'x', 'updated_at' => 1],
        'cms_ai_project' => ['site_id' => 1, 'space_deal_id' => 7, 'kind' => 'project', 'name' => 'x', 'created_at' => 1, 'instructions' => '', 'skills' => '', 'revision' => 0],
        'cms_ai_space_site' => ['cms_deal_id' => 7, 'kind' => 'quick_site', 'record_id' => 1, 'created_at' => 1],
        'cms_ai_gift' => ['phone_hash' => str_repeat('a', 64), 'user_id' => 1, 'cms_deal_id' => 7, 'units' => 1, 'created_at' => 1],
        'cms_ai_client_view' => ['user_id' => 1, 'cms_deal_id' => 7, 'what' => 'chat', 'created_at' => 1],
    ];
    foreach ($client as $table => $row) {
        $test->createCommand()->insert('{{%' . $table . '}}', $row)->execute();
        $checks++;
        if ($migrate('down', [1]) === 0 || !str_contains((string)$GLOBALS['migrateOutput'], 'Откат отменён') || $test->getTableSchema('{{%cms_ai_client_view}}', true) === null) {
            $fail("The down of spaces did not refuse with $table:\n" . $GLOBALS['migrateOutput']);
        }
        $test->createCommand()->delete('{{%' . $table . '}}', $table === 'cms_ai_chat' ? ['space_deal_id' => 7] : [])->execute();
    }
    $checks++;
    if ($migrate('down', [1]) !== 0 || $test->getTableSchema('{{%cms_ai_gift}}', true) !== null || $test->getTableSchema('{{%cms_ai_account}}', true)->getColumn('client_people') !== null
        || array_filter(['cms_ai_project', 'cms_ai_chat', 'cms_ai_run'], static fn($t) => $test->getTableSchema('{{%' . $t . '}}', true)->getColumn('space_deal_id') !== null)) {
        $fail("The down of spaces:\n" . $GLOBALS['migrateOutput']);
    }
    $test->createCommand()->delete('{{%cms_ai_chat}}', ['id' => $studioChat])->execute();
    $test->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
    // Modes of confirmation (m261225_100000): the down waits for the runs that have no key of the CRM — the code before it does not
    // know them; ordinary runs do not hold it. It stays down here: the targets go next, the up below brings both.
    $test->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    foreach (['auto', null] as $i => $mode) {
        $test->createCommand()->insert('{{%cms_ai_run}}', ['chat_id' => 1, 'message_id' => 1, 'request_key' => hash('sha256', 'mode' . $i), 'engine' => 'codex', 'status' => 'running', 'state' => '{}', 'approval' => $mode, 'created_by' => 1, 'created_at' => 1, 'updated_at' => 1])->execute();
    }
    // «Вернуть как было» holds it while it goes, and leaves with it when it is over: older code would count it as an order.
    foreach (['running', 'succeeded'] as $status) {
        $test->createCommand()->insert('{{%cms_ai_run}}', ['chat_id' => 1, 'message_id' => 1, 'kind' => 'revert', 'request_key' => hash('sha256', 'back' . $status), 'engine' => 'codex', 'status' => $status, 'state' => '{}', 'created_by' => 1, 'created_at' => 1, 'updated_at' => 1])->execute();
    }
    $test->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
    $checks++;
    if ($migrate('down', [1]) === 0 || !str_contains((string)$GLOBALS['migrateOutput'], 'ещё идут поручения в режиме «Подтверждать за меня» или возврат прежнего (2)') || $test->getTableSchema('{{%cms_ai_action}}', true) === null) {
        $fail("The down of the modes did not wait for a run:\n" . $GLOBALS['migrateOutput']);
    }
    $test->createCommand()->update('{{%cms_ai_run}}', ['status' => 'succeeded'], ['or', ['approval' => 'auto'], ['kind' => 'revert']])->execute();
    $checks++;
    if ($migrate('down', [1]) !== 0 || (int)$test->createCommand('SELECT COUNT(*) FROM {{%cms_ai_run}}')->queryScalar() !== 2 || $test->getTableSchema('{{%cms_ai_run}}', true)->getColumn('kind') !== null || $test->getTableSchema('{{%cms_ai_action}}', true) !== null || array_filter(['cms_ai_chat', 'cms_ai_run', 'cms_ai_chat_message'],
        static fn($t) => $test->getTableSchema('{{%' . $t . '}}', true)->getColumn('approval') !== null) || $test->getTableSchema('{{%cms_ai_chat}}', true)->getColumn('approval_record') !== null) {
        $fail("The down of the modes:\n" . $GLOBALS['migrateOutput']);
    }
    $test->createCommand()->delete('{{%cms_ai_run}}')->execute();
    // Targets (m261224_100000): the down waits for the keys of sites and drops confirmations of actions on a site, which the
    // code before it would do in the CRM; the others stay.
    $key = ['run_id' => 1, 'kind' => 'quick_site', 'record_id' => 1, 'ref' => 'r1', 'state' => 'issued', 'expires_at' => time() + 600, 'created_at' => time(), 'updated_at' => time()];
    $test->createCommand()->insert('{{%cms_ai_run_target}}', $key)->execute();
    $test->createCommand()->insert('{{%cms_ai_project}}', ['site_id' => 1, 'kind' => 'project', 'name' => 'x', 'created_at' => 1, 'instructions' => '', 'skills' => '', 'revision' => 0])->execute();
    $testProject = (int)$test->lastInsertID;
    $testChats = [];
    foreach (['{"target":{"kind":"site","record":"quick_site:1"},"id":"a"}', '{"target":{"kind":"crm"},"id":"b"}', '{"id":"c","tool":"cms_task_create"}'] as $pending) {
        $test->createCommand()->insert('{{%cms_ai_chat}}', ['owner_id' => 1, 'site_id' => 1, 'ai_project_id' => $testProject, 'engine' => 'codex', 'title' => 'x', 'updated_at' => 1, 'pending' => $pending])->execute();
        $testChats[] = (int)$test->lastInsertID;
    }
    $checks++;
    if ($migrate('down', [1]) === 0 || !str_contains((string)$GLOBALS['migrateOutput'], 'ещё не отозваны ключи сайтов (1)') || $test->getTableSchema('{{%cms_ai_run}}', true)->getColumn('link_hash') === null) {
        $fail("The down of targets did not wait for a key:\n" . $GLOBALS['migrateOutput']);
    }
    $test->createCommand()->update('{{%cms_ai_run_target}}', ['state' => 'revoked'])->execute();
    $checks++;
    if ($migrate('down', [1]) !== 0 || $test->getTableSchema('{{%cms_ai_project_target}}', true) !== null || $test->getTableSchema('{{%cms_ai_run}}', true)->getColumn('link_hash') !== null
        || array_map('boolval', (new yii\db\Query())->from('{{%cms_ai_chat}}')->where(['id' => $testChats])->orderBy('id')->select('pending')->column($test)) !== [false, true, true]) {
        $fail("The down of targets:\n" . $GLOBALS['migrateOutput']);
    }
    $test->createCommand()->delete('{{%cms_ai_chat}}', ['id' => $testChats])->execute();
    $test->createCommand()->delete('{{%cms_ai_project}}', ['id' => $testProject])->execute();
    $checks++;
    if ($migrate('up') !== 0) {
        $fail("The up of targets again:\n" . $GLOBALS['migrateOutput']);
    }
    foreach (['cms_ai_run', 'cms_ai_run_target', 'cms_ai_project_target', 'cms_ai_chat', 'cms_ai_chat_message', 'cms_ai_action'] as $table) {
        $checks++;
        if ($schemaOf($test, $table) !== $schemaOf($stand, $table)) {
            $fail("Targets again: schema of $table differs from the stand.\nclean: " . $schemaOf($test, $table));
        }
    }

    // Units (m261221_180000): the down refuses while an account holds rows (the pictures of runs, m261221_220000, and the
    // units of runs, m261221_200000, the section of units, the projects, the record of a chat and the targets, m261222_*, m261223_*, m261224_*, the modes of confirmation, m261225_*, the spaces of clients, m261226_*, the limits of connections, m261227_*, the proposal for the memory, m261228_*, and the brief of a site, m261229_*, go down first: down 12); a run stopped after its first statements (the units column added, the tables not yet) is finished
    // by the next up to the stand's schema, the units of runs with it.
    $test->createCommand()->insert('{{%cms_ai_account}}', ['cms_deal_id' => 1, 'balance' => 5, 'created_at' => time(), 'updated_at' => time()])->execute();
    $checks++;
    if ($migrate('down', [$since('m261221_180000')]) === 0 || $test->getTableSchema('{{%cms_ai_account}}', true) === null
        || !str_contains((string)$GLOBALS['migrateOutput'], 'Откат невозможен')
        || $test->getTableSchema('{{%cms_ai_run}}', true)->getColumn('account_id') !== null
        || $test->getTableSchema('{{%cms_ai_chat}}', true)->getColumn('account_id') !== null
        || $test->getTableSchema('{{%cms_ai_run}}', true)->getColumn('images') !== null) {
        $fail("The units down did not refuse with an account:\n" . $GLOBALS['migrateOutput']);
    }
    $test->createCommand()->delete('{{%cms_ai_account}}')->execute();
    if ($migrate('down', [1]) !== 0 || $test->getTableSchema('{{%cms_ai_account}}', true) !== null
        || $test->getTableSchema('{{%cms_ai_run}}', true)->getColumn('units') !== null) {
        $fail("The units down did not remove its tables and columns:\n" . $GLOBALS['migrateOutput']);
    }
    $test->createCommand()->addColumn('{{%cms_ai_run}}', 'units', 'bigint')->execute();
    $checks++;
    if ($migrate('up') !== 0) {
        $fail("The units up after an interrupted run failed:\n" . $GLOBALS['migrateOutput']);
    }
    foreach (['cms_ai_run', 'cms_ai_chat', 'cms_ai_account', 'cms_ai_unit_entry', 'cms_ai_account_project'] as $table) {
        $checks++;
        if ($schemaOf($test, $table) !== $schemaOf($stand, $table)) {
            $fail("Units after an interrupted run: schema of $table differs from the stand.\nclean: " . $schemaOf($test, $table));
        }
    }

    // The removal of the old files in the database (step З1в-7) refuses while anything is not moved to the executor
    // (down 15 with it: the brief of a site, the proposal for the memory, the limits of connections, the spaces of clients, the modes, the targets, the record of a chat, the projects, the section of units, the pictures of runs, the units of runs, the units and the utf8mb4 conversion after it, then the removal itself).
    if ($migrate('down', [$since('m261220_210000')]) !== 0 || $test->getTableSchema('{{%cms_ai_project_file}}', true) === null
        || $test->getTableSchema('{{%cms_ai_attachment}}', true)->getColumn('content') === null) {
        $fail("down of the legacy drop did not bring the structure back:\n" . $GLOBALS['migrateOutput']);
    }
    $checks++;
    $test->createCommand()->insert('{{%cms_ai_chat}}', ['owner_id' => 1, 'site_id' => 1, 'title' => 'Проверка', 'updated_at' => time()])->execute();
    $testChat = (int)$test->lastInsertID;
    $test->createCommand()->insert('{{%cms_ai_chat_message}}', ['chat_id' => $testChat, 'role' => 'user', 'text' => 'x', 'created_at' => time()])->execute();
    $test->createCommand()->insert('{{%cms_ai_attachment}}', ['message_id' => (int)$test->lastInsertID, 'name' => 'old.txt', 'size' => 3, 'content' => 'old'])->execute();
    $testAttachment = (int)$test->lastInsertID;
    $checks++;
    if ($migrate('up') === 0 || $test->getTableSchema('{{%cms_ai_attachment}}', true)->getColumn('content') === null) {
        $fail('The legacy drop was applied with an attachment not moved to the store.');
    }
    $test->createCommand()->update('{{%cms_ai_attachment}}', ['store_key' => '1/' . hash('sha256', 'old'), 'sha256' => hash('sha256', 'old')], ['id' => $testAttachment])->execute();
    $test->createCommand()->insert('{{%cms_ai_project_blob}}', ['revision' => hash('sha256', 'f'), 'size' => 1, 'content' => 'f', 'created_at' => time()])->execute();
    $test->createCommand()->insert('{{%cms_ai_project_file}}', ['site_id' => 1, 'path' => 'a.txt', 'revision' => hash('sha256', 'f'), 'size' => 1, 'updated_at' => time()])->execute();
    $checks++;
    if ($migrate('up') === 0 || $test->getTableSchema('{{%cms_ai_project_file}}', true) === null) {
        $fail('The legacy drop was applied with a project file not moved to the executor.');
    }
    $test->createCommand()->insert('{{%cms_ai_project_file_log}}', ['site_id' => 1, 'path' => 'a.txt', 'action' => 'moved', 'revision' => hash('sha256', 'f'), 'created_at' => time()])->execute();
    $checks++;
    if ($migrate('up') !== 0 || $test->getTableSchema('{{%cms_ai_project_file}}', true) !== null || $test->getTableSchema('{{%cms_ai_project_blob}}', true) !== null
        || $test->getTableSchema('{{%cms_ai_attachment}}', true)->getColumn('content') !== null || $test->getTableSchema('{{%cms_ai_project_file_log}}', true) === null) {
        $fail("The legacy drop did not remove the moved data:\n" . $GLOBALS['migrateOutput']);
    }
    $test->createCommand()->delete('{{%cms_ai_chat}}', ['id' => $testChat])->execute();
    $test->createCommand()->delete('{{%cms_ai_project_file_log}}')->execute();

    // All down, then up again.
    if ($migrate('down', ['all']) !== 0) {
        $fail("down failed:\n" . $GLOBALS['migrateOutput']);
    }
    $checks++;
    if ($aiTables($test) !== []) {
        $fail('Tables left after down: ' . implode(',', $aiTables($test)));
    }
    if ($migrate('up') !== 0 || count($aiTables($test)) !== count($standTables)) {
        $fail("Second up failed:\n" . $GLOBALS['migrateOutput']);
    }
    $checks++;

    // A database whose default is utf8 (skeeks.com production, 21.12.2026): emoji in texts.
    $checks += $utf8Database();

    // Stand database: every migration of the package is in its history.
    $standHistory = (new yii\db\Query())->from('{{%migration}}')->select('version')->column($stand);
    $files = array_map(static fn($f) => basename($f, '.php'), glob(Yii::getAlias($path) . '/m*.php'));
    $pending = array_diff($files, $standHistory);
    $checks++;
    if ($pending) {
        $fail('Pending on the stand: ' . implode(', ', $pending));
    }
    echo "OK: $checks checks — $count migrations up on a clean database, schema of " . count($cleanTables)
        . " tables equal to the stand, repeated up empty, the units down refuses with an account and an interrupted up is finished, the legacy drop refuses until attachments and files are moved, all down, up again; on a utf8 database a fresh install and the conversion of the old tables keep emoji, a second conversion does nothing; none pending on the stand.\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n");
    $exit = 1;
} finally {
    $cleanup();
    if ($createdProject) {
        $test->createCommand()->dropTable('{{%cms_project}}')->execute();
    }
    if (!empty($createdSite)) {
        $test->createCommand()->dropTable('{{%cms_site}}')->execute();
    }
}
exit($exit);
