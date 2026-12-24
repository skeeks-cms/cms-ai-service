<?php
/**
 * The migration of clients' spaces (m261226_100000, platform-plan crm/ai-client.md, step К1-1) on a copy of the stand's own
 * SkeekS AI tables with all their rows, on a separate MariaDB database: down, up, down, up — every former row and column stays as it
 * was, every row belongs to the studio; the up and the down stopped before each statement and finished by the next one. The stand
 * database is only read.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-migration-db.php
 */

declare(strict_types=1);

use yii\db\Query;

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
$db = new yii\db\Connection(['dsn' => preg_replace('/dbname=[^;]+/', 'dbname=' . $testName, $stand->dsn), 'username' => $stand->username,
    'password' => $stand->password, 'charset' => $stand->charset, 'tablePrefix' => $stand->tablePrefix]);
$class = 'm261226_100000_ai_client_spaces';
$harness = require Yii::getAlias('@skeeks/cms') . '/../tests/support/migration-interrupt.php';
require_once Yii::getAlias('@skeeks/cms/ai/service/migrations') . '/' . $class . '.php';

$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$tables = static fn(yii\db\Connection $on): array => $on->createCommand("SHOW TABLES LIKE 'cms\\_ai\\_%'")->queryColumn();
$cleanup = static function () use ($db, $tables): void {
    $db->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    foreach ($tables($db) as $table) {
        $db->createCommand("DROP TABLE `$table`")->execute();
    }
    $db->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
};
$exit = 0;
try {
    $cleanup();
    foreach ($tables($stand) as $table) {
        $db->createCommand("CREATE TABLE `$table` LIKE `$standName`.`$table`")->execute();
        $db->createCommand("INSERT INTO `$table` SELECT * FROM `$standName`.`$table`")->execute();
    }
    $run = static fn(string $method, int $limit = 0): ?string => $harness->run($db, $class, $method, $limit);
    $schema = static fn(): array => $harness->snapshot($db, $tables($db));
    if ($db->getTableSchema('cms_ai_chat', true)->getColumn('space_deal_id') !== null && ($error = $run('safeDown')) !== null) {
        throw new RuntimeException('The stand has data of clients, the test needs one without them: ' . $error);
    }
    $before = $schema();
    $columns = [];
    foreach ($tables($db) as $table) {
        $columns[$table] = $db->getTableSchema($table, true)->getColumnNames();
    }
    /** A fingerprint of every former column of every former row. */
    $rows = static function () use ($db, $columns): array {
        $result = [];
        foreach ($columns as $table => $names) {
            $lines = array_map('serialize', (new Query())->from($table)->select($names)->all($db));
            sort($lines);
            $result[$table] = count($lines) . ':' . hash('sha256', implode("\n", $lines));
        }
        return $result;
    };
    $former = $rows();
    $studio = static fn(): bool => !array_filter(['cms_ai_project', 'cms_ai_chat', 'cms_ai_run'], static fn(string $t): bool => (new Query())->from($t)->where(['not', ['space_deal_id' => null]])->exists($db))
        && !(new Query())->from('cms_ai_account')->where(['<>', 'client_people', 'all'])->exists($db);
    $ok((int)$former['cms_ai_chat'] > 0 && (int)$former['cms_ai_run'] > 0, 'there is something to keep: chats ' . (int)$former['cms_ai_chat'] . ', runs ' . (int)$former['cms_ai_run']);
    $ok($run('safeUp') === null && $rows() === $former && $studio(), 'the up: every former row as it was, all of them the studio\'s');
    $after = $schema();
    $ok($run('safeUp') === null && $schema() === $after && $rows() === $former, 'the up again changes nothing');
    $ok($run('safeDown') === null && $schema() === $before && $rows() === $former, 'the down: the former schema, every row as it was');
    $ok($run('safeUp') === null && $schema() === $after && $rows() === $former && $studio(), 'up again');
    $run('safeDown');
    foreach (['safeUp', 'safeDown'] as $method) {
        for ($limit = 1; $limit < 60; $limit++) {
            $stopped = $run($method, $limit);
            if ($stopped !== null && $stopped !== 'interrupted') {
                throw new RuntimeException("$method stopped before $limit: $stopped");
            }
            $error = $stopped === null ? null : $run($method);
            if ($error !== null || $schema() !== ($method === 'safeUp' ? $after : $before) || $rows() !== $former) {
                throw new RuntimeException("FAILED: $method stopped before statement $limit and finished: " . $error);
            }
            if ($stopped === null) {
                break;
            }
            $run($method === 'safeUp' ? 'safeDown' : 'safeUp');
        }
        $ok($limit > 5 && $limit < 60, $method . ' stopped before each of ' . ($limit - 1) . ' statements and finished by the next one');
        $method === 'safeUp' || $run('safeUp');
    }
    // ---------- trial access (m261227_100000) ----------
    $class = 'm261227_100000_ai_client_invites';
    require_once Yii::getAlias('@skeeks/cms/ai/service/migrations') . '/' . $class . '.php';
    $run = static fn(string $method, int $limit = 0): ?string => $harness->run($db, $class, $method, $limit);
    $table = 'cms_ai_client_invite';
    $db->createCommand("DROP TABLE IF EXISTS `$table`")->execute();
    $without = $schema();
    $ok($run('safeUp') === null && ($with = $schema()) !== $without && $run('safeUp') === null && $schema() === $with, 'the list of trial access: up, again — nothing more');
    $db->createCommand()->insert($table, ['user_id' => 1, 'created_at' => 1])->execute();
    $twice = false;
    try {
        $db->createCommand()->insert($table, ['user_id' => 1, 'created_at' => 2])->execute();
    } catch (yii\db\IntegrityException $e) {
        $twice = true;
    }
    $db->createCommand()->update($table, ['current' => null], ['user_id' => 1])->execute();
    $db->createCommand()->insert($table, ['user_id' => 1, 'created_at' => 3])->execute();
    $db->createCommand()->update($table, ['current' => null], ['user_id' => 1])->execute();
    $ok($twice && (int)(new Query())->from($table)->where(['user_id' => 1])->count('*', $db) === 2, 'one access of a person at a time, any number of former ones');
    $ok($run('safeDown') !== null && $schema() === $with, 'the down is refused while the list has rows');
    $db->createCommand()->delete($table)->execute();
    $ok($run('safeDown') === null && $schema() === $without && $run('safeDown') === null, 'empty: taken away');
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    $exit = 1;
} finally {
    $cleanup();
}
echo $exit ? "FAILED\n" : "OK: $checks checks\n";
exit($exit);
