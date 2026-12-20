<?php
/**
 * Migrations of SkeekS AI on a clean database and on the stand database.
 *
 * Clean database: a separate MariaDB database of the stand (default skeeks_release_migration_test)
 * gets only the table the migrations refer to (cms_project, structure copied from the stand), then
 * all migrations of the package up, a repeated up with nothing to do, all down, and up again. The
 * schema of every cms_ai_* table after a clean run must equal the stand's (the stand got the same
 * migrations one by one since November 2026). Stand database: no pending migration of the package.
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
$fail = static function (string $what) {
    throw new RuntimeException($what);
};
$aiTables = static fn(yii\db\Connection $db): array => $db->createCommand("SHOW TABLES LIKE 'cms\\_ai\\_%'")->queryColumn();
$schemaOf = static function (yii\db\Connection $db, string $table): string {
    $sql = (string)$db->createCommand("SHOW CREATE TABLE `$table`")->queryOne()['Create Table'];
    return preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql);
};
$migrate = static function (string $action, array $args = []) use ($path, $history): int {
    ob_start();
    try {
        return (int)Yii::$app->runAction('migrate/' . $action, array_merge($args, [
            'migrationPath' => [$path], 'migrationNamespaces' => [], 'db' => 'aiTestDb',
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
    $applied = (int)(new yii\db\Query())->from($history)->where(['like', 'version', 'm26'])->count('*', $test);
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
    // The removal of the old files in the database (step З1в-7) refuses while anything is not moved to the executor.
    if ($migrate('down', [1]) !== 0 || $test->getTableSchema('{{%cms_ai_project_file}}', true) === null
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

    // Stand database: every migration of the package is in its history.
    $standHistory = (new yii\db\Query())->from('{{%migration}}')->select('version')->column($stand);
    $files = array_map(static fn($f) => basename($f, '.php'), glob(Yii::getAlias($path) . '/m*.php'));
    $pending = array_diff($files, $standHistory);
    $checks++;
    if ($pending) {
        $fail('Pending on the stand: ' . implode(', ', $pending));
    }
    echo "OK: $checks checks — $count migrations up on a clean database, schema of " . count($cleanTables)
        . " tables equal to the stand, repeated up empty, the legacy drop refuses until attachments and files are moved, all down, up again; none pending on the stand.\n";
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
