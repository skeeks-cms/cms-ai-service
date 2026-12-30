<?php
/**
 * The migration of projects (m261222_200000, platform-plan crm/ai-projects.md, section 6) with data, on a separate MariaDB
 * database: an empty site with chats, drafts and attachments, a site with rules, one with files, one whose only file is
 * the service .gitignore, one with files in the trash, a site already deleted, chats with a CRM project; units with their
 * journal. The up, a second up after people have changed things, the up stopped before every statement and finished by the
 * next one, the down with the former data back row by row, the down stopped and finished, every refusal of the down. The
 * executor is never asked (its transport throws). The stand database is only read (structure of two tables).
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/projects-migration-db.php
 *
 * SKEEKS_AI_SHARE=1/4 — only every 4th interruption point from the first (with SKEEKS_AI_TEST_DB of its own), to run the
 * shares in parallel.
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ExecutorClient;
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
ExecutorClient::$transport = static function (): array {
    throw new LogicException('The migration asked the executor.');
};

$stand = Yii::$app->db;
$standName = (string)$stand->createCommand('SELECT DATABASE()')->queryScalar();
$testName = getenv('SKEEKS_AI_TEST_DB') ?: 'skeeks_release_migration_test';
if ($testName === $standName || !preg_match('/^[a-z0-9_]+$/D', $testName)) {
    throw new RuntimeException('A separate test database is required.');
}
$stand->createCommand("CREATE DATABASE IF NOT EXISTS `$testName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")->execute();
$db = new yii\db\Connection(['dsn' => preg_replace('/dbname=[^;]+/', 'dbname=' . $testName, $stand->dsn), 'username' => $stand->username,
    'password' => $stand->password, 'charset' => $stand->charset, 'tablePrefix' => $stand->tablePrefix]);
Yii::$app->set('aiTestDb', $db);
$path = '@skeeks/cms/ai/service/migrations';
$class = 'm261222_200000_ai_projects';
$harness = require Yii::getAlias('@skeeks/cms') . '/../tests/support/migration-interrupt.php';
require_once Yii::getAlias($path) . '/' . $class . '.php';

$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$tables = static fn(): array => $db->createCommand("SHOW TABLES LIKE 'cms\\_ai\\_%'")->queryColumn();
/** Every row of every table of the package; $without — columns and rows that differ by nature (times, own numbers). */
$dump = static function (bool $clean = false) use ($db, $tables): array {
    $result = [];
    foreach ($tables() as $table) {
        $rows = (new Query())->from($table)->all($db);
        if ($clean) {
            $rows = array_map(static fn(array $r) => array_diff_key($r, in_array($table, ['cms_ai_project', 'cms_ai_project_member', 'cms_ai_project_link'], true)
                ? ['created_at' => 1] + ($table === 'cms_ai_project' ? [] : ['id' => 1]) : []), $rows);
        }
        $rows = array_map(static fn(array $r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rows);
        sort($rows);
        $result[$table] = $rows;
    }
    return $result;
};
$cleanup = static function () use ($db, $tables): void {
    $db->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    foreach (array_merge($tables(), ['cms_project', 'cms_site', 'migration_cms_ai_test']) as $table) {
        $db->createCommand("DROP TABLE IF EXISTS `$table`")->execute();
    }
    $db->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
};
$migrate = static function (string $action, array $args = []) use ($path): void {
    ob_start();
    try {
        $code = (int)Yii::$app->runAction('migrate/' . $action, array_merge($args, ['migrationPath' => [$path], 'migrationNamespaces' => [], 'db' => 'aiTestDb',
            'migrationTable' => 'migration_cms_ai_test', 'interactive' => 0]));
    } finally {
        $output = ob_get_clean();
    }
    if ($code !== 0) {
        throw new RuntimeException("migrate/$action failed:\n$output");
    }
};
$insert = static function (string $table, array $row) use ($db): int {
    $db->createCommand()->insert($table, $row)->execute();
    return (int)$db->lastInsertID;
};
$one = static fn(string $table, array $where): ?array => (new Query())->from($table)->where($where)->one($db) ?: null;
$column = static fn(string $table, string $name, array $where = []): array => (new Query())->from($table)->where($where)->select($name)->orderBy($name)->column($db);

$exit = 0;
try {
    $cleanup();
    foreach (['cms_project', 'cms_site'] as $table) {
        $db->createCommand("CREATE TABLE `$table` LIKE `$standName`.`$table`")->execute();
    }
    $migrate('up');
    // Above it: the record of a chat (m261223_100000), with its own part at the end, the targets (m261224_100000) and the modes of confirmation (m261225_100000), the limits of connections (m261227_120000), the proposal for the memory (m261228_100000) and the brief of a site (m261229_100000), all in migrations-db.php.
    $migrate('down', [count(array_filter(glob(dirname(__DIR__) . '/src/migrations/m*.php'), static fn(string $file): bool => basename($file) >= 'm261222_200000'))]);
    if ($db->getTableSchema('cms_ai_chat', true)->getColumn('ai_project_id') !== null) {
        throw new RuntimeException('The migration of projects must take its column away.');
    }

    // ---------- the former data ----------
    $db->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    foreach ([1 => 'Пустой сайт', 2 => 'Сайт с правилами', 3 => 'Только служебный файл', 4 => 'Сайт с файлами', 5 => 'Файлы в корзине', 8 => 'Без SkeekS AI'] as $id => $name) {
        $insert('cms_site', ['id' => $id, 'name' => $name]);
    }
    $insert('cms_project', ['id' => 10, 'name' => 'Проект CRM']);
    $db->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
    $now = time();
    $sha = static fn(string $s): string => hash('sha256', $s);
    $run = 0;
    $chat = static function (int $site, int $owner, array $more = [], bool $delivered = false, ?string $file = null) use ($insert, $now, $sha, &$run): int {
        $id = $insert('cms_ai_chat', ['site_id' => $site, 'owner_id' => $owner, 'title' => 'Чат', 'updated_at' => $now] + $more);
        $message = $insert('cms_ai_chat_message', ['chat_id' => $id, 'role' => 'user', 'text' => 'x', 'created_at' => $now]);
        $insert('cms_ai_run', ['chat_id' => $id, 'message_id' => $message, 'request_key' => $sha('r' . ++$run), 'engine' => 'codex', 'status' => 'succeeded', 'state' => '{}',
            'created_by' => $owner, 'created_at' => $now, 'updated_at' => $now, 'deliveries' => $delivered ? 1 : 0]);
        if ($file !== null) {
            $insert('cms_ai_attachment', ['message_id' => $message, 'name' => 'a.txt', 'size' => 1, 'kind' => 'file', 'store_key' => $site . '/' . $sha($file), 'sha256' => $sha($file)]);
        }
        return $id;
    };
    $draft = ['workspace_base' => str_repeat('a', 40), 'workspace_head' => str_repeat('b', 40), 'workspace_changed' => 2, 'workspace_state' => 'active'];
    $c = [
        'draft' => $chat(1, 5, $draft, true, 'one'), 'second' => $chat(1, 6),
        'crm draft' => $chat(1, 5, $draft + ['project_id' => 10], true, 'two'), 'crm fresh' => $chat(1, 6, ['project_id' => 10]),
        'crm file' => $chat(1, 6, ['project_id' => 10], false, 'three'), 'crm removed' => $chat(1, 7, ['project_id' => 10, 'workspace_state' => 'removed'], true),
        'rules a' => $chat(2, 5, $draft, true), 'rules b' => $chat(2, 7), 'gitignore' => $chat(3, 5), 'files' => $chat(4, 6), 'trash' => $chat(5, 6), 'gone' => $chat(9, 5),
    ];
    $insert('cms_ai_project', ['site_id' => 1, 'instructions' => '', 'skills' => '  ', 'revision' => 4, 'run_minutes' => 90]);
    $insert('cms_ai_project', ['site_id' => 2, 'instructions' => 'Правило', 'skills' => '', 'revision' => 1]);
    $insert('cms_ai_project_rules_edition', ['site_id' => 2, 'revision' => 1, 'instructions' => 'Правило', 'skills' => '', 'created_at' => $now]);
    foreach ([1, 2, 3, 4, 5] as $site) {
        $insert('cms_ai_workspace', ['site_id' => $site, 'created_at' => $now, 'updated_at' => $now]);
        $insert('cms_ai_workspace_file', ['site_id' => $site, 'path' => '.gitignore', 'size' => 48, 'updated_at' => $now]);
    }
    $insert('cms_ai_workspace_file', ['site_id' => 4, 'path' => 'site/index.html', 'size' => 5, 'updated_at' => $now]);
    $insert('cms_ai_workspace_trash', ['site_id' => 5, 'trash_id' => '5-1797000000000', 'trashed_at' => $now, 'purge_at' => $now + 86400, 'updated_at' => $now]);
    $insert('cms_ai_workspace_trash', ['site_id' => 1, 'trash_id' => '1-1797000000000', 'state' => 'restored', 'trashed_at' => $now, 'purge_at' => $now, 'updated_at' => $now]);
    $account = $insert('cms_ai_account', ['cms_deal_id' => 1, 'balance' => 70, 'granted' => 100, 'created_at' => $now, 'updated_at' => $now]);
    $insert('cms_ai_unit_entry', ['account_id' => $account, 'kind' => 'grant', 'amount' => 100, 'balance_after' => 100, 'source' => 'form:1', 'created_at' => $now]);
    $insert('cms_ai_unit_entry', ['account_id' => $account, 'kind' => 'debit', 'amount' => -30, 'balance_after' => 70, 'source' => 'run:1', 'run_id' => 1, 'site_id' => 1, 'created_at' => $now]);
    $insert('cms_ai_account_project', ['account_id' => $account, 'site_id' => 1, 'created_at' => $now]);
    $former = $dump();
    $schema = $harness->snapshot($db, $tables());

    [$share, $shares] = array_map('intval', explode('/', getenv('SKEEKS_AI_SHARE') ?: '1/1'));
    // ---------- the up ----------
    $error = $harness->run($db, $class, 'safeUp');
    $ok($error === null, 'the up' . ($error ? " — $error" : ''));
    $after = $dump(true);
    $schemaAfter = $harness->snapshot($db, $tables());
    if ($share === 1) {
        $kinds = (new Query())->from('cms_ai_project')->where('id = site_id')->select(['kind', 'id'])->indexBy('id')->column($db);
        $ok($kinds == [1 => 'common', 2 => 'project', 3 => 'common', 4 => 'project', 5 => 'project', 9 => 'common'],
            'sites: empty and with .gitignore only — hidden; rules, files, files in the trash — ordinary; a site without SkeekS AI — nothing');
        $ok($one('cms_ai_project', ['id' => 2])['name'] === 'Сайт с правилами' && $one('cms_ai_project', ['id' => 2])['instructions'] === 'Правило'
            && $one('cms_ai_project_rules_edition', ['ai_project_id' => 2])['instructions'] === 'Правило' && $one('cms_ai_project', ['id' => 9])['name'] === 'Сайт №9', 'the project keeps its number, is named after the site, its rules and their history are its own');
        $ok($column('cms_ai_project_member', 'user_id', ['ai_project_id' => 2]) == [5, 7] && $column('cms_ai_project_member', 'user_id', ['ai_project_id' => 1]) === [], 'members: everybody with a chat there; a hidden project has none');
        $ok($column('cms_ai_workspace_file', 'path', ['ai_project_id' => 4]) === ['.gitignore', 'site/index.html'], 'the files of the project are under its number');
        $crm = $one('cms_ai_project', ['source_key' => 'cms_project:10:site:1']);
        $ok($crm && (int)$crm['id'] === 1000000 && $crm['kind'] === 'project' && $crm['name'] === 'Проект CRM' && (int)$crm['owner_id'] === 5 && $column('cms_ai_project_member', 'user_id', ['ai_project_id' => $crm['id']]) == [5, 6, 7]
            && $one('cms_ai_project_link', ['ai_project_id' => $crm['id'], 'kind' => 'cms_project', 'record_id' => 10]) !== null, 'a CRM project of chats: a project of the same name, linked, with their owners; its number is far above the sites');
        $place = static fn(string $what): array => array_map(static fn($v) => $v === null ? null : (int)$v, array_intersect_key($one('cms_ai_chat', ['id' => $c[$what]]), ['ai_project_id' => 1, 'move_project_id' => 1]));
        $ok($place('draft') === ['ai_project_id' => 1, 'move_project_id' => null] && $place('second') === ['ai_project_id' => 1, 'move_project_id' => null], 'chats of the empty site stay where their drafts are');
        $ok($place('crm draft') === ['ai_project_id' => 1, 'move_project_id' => 1000000] && $place('crm file') === ['ai_project_id' => 1, 'move_project_id' => 1000000],
            'a chat with a draft or an attachment is only marked to be moved: its files are still under the former number');
        $ok($place('crm fresh') === ['ai_project_id' => 1000000, 'move_project_id' => null] && $place('crm removed') === ['ai_project_id' => 1, 'move_project_id' => null], 'a chat with nothing at the executor is there at once; one whose files are in the trash stays with them');
        $draftNow = $one('cms_ai_chat', ['id' => $c['draft']]);
        $ok(array_intersect_key($draftNow, $draft) == $draft && $one('cms_ai_attachment', ['sha256' => $sha('one')])['store_key'] === '1/' . $sha('one'), 'the draft\'s state and the attachment\'s key are untouched');
        $entry = $one('cms_ai_unit_entry', ['source' => 'run:1']);
        $ok((int)$entry['ai_project_id'] === 1 && (int)$one('cms_ai_account', ['id' => $account])['balance'] === 70 && (int)(new Query())->from('cms_ai_unit_entry')->sum('amount', $db) === 70
            && $one('cms_ai_unit_entry', ['source' => 'form:1'])['ai_project_id'] === null, 'units: the journal and the balance are the same, the debit knows its project');
        $drop = static fn(array $data): array => array_map(static fn(array $rows) => array_map(static fn(string $r) => array_diff_key(json_decode($r, true), ['ai_project_id' => 1, 'move_project_id' => 1]), $rows), $data);
        $kept = array_diff_key($former, ['cms_ai_project' => 1]);
        $ok($drop(array_intersect_key($dump(), $kept)) == $drop($kept), 'every former row and column of the other tables is as it was');

        // ---------- again, after people worked ----------
        $error = $harness->run($db, $class, 'safeUp');
        $ok($error === null && $dump(true) === $after && $harness->snapshot($db, $tables()) === $schemaAfter, 'the up again changes nothing');
        $db->createCommand()->update('cms_ai_project', ['name' => 'Переименован', 'state' => 'archived'], ['id' => 2])->execute();
        $db->createCommand()->update('cms_ai_chat', ['ai_project_id' => 2, 'move_project_id' => null], ['id' => $c['crm draft']])->execute();
        $db->createCommand()->delete('cms_ai_project_member', ['ai_project_id' => 2, 'user_id' => 7])->execute();
        $changed = $dump();
        $error = $harness->run($db, $class, 'safeUp');
        $ok($error === null && $dump() === $changed, 'and undoes nothing people did since');
        $error = $harness->run($db, $class, 'safeDown');
        $ok($error === 'returned false' && $dump() === $changed, 'the down refuses then and changes nothing');
        $db->createCommand()->update('cms_ai_project', ['name' => 'Сайт с правилами', 'state' => 'active'], ['id' => 2])->execute();
        $db->createCommand()->update('cms_ai_chat', ['ai_project_id' => 1, 'move_project_id' => 1000000], ['id' => $c['crm draft']])->execute();

        // ---------- what else the down refuses ----------
        $refuses = static function (string $what, callable $make, callable $undo) use ($harness, $db, $class, $dump, $ok): void {
            $make();
            $before = $dump();
            $error = $harness->run($db, $class, 'safeDown');
            $ok($error === 'returned false' && $dump() === $before, "the down refuses: $what; nothing is changed");
            $undo();
        };
        $new = static fn(array $more): int => $insert('cms_ai_project', $more + ['site_id' => 1, 'name' => 'Новый', 'created_at' => $now, 'instructions' => '', 'skills' => '', 'revision' => 0]);
        $refuses('a project made by an employee', static function () use ($new, &$id) { $id = $new(['kind' => 'project']); }, static function () use ($db, &$id) { $db->createCommand()->delete('cms_ai_project', ['id' => $id])->execute(); });
        $refuses('a payer chosen for a project', static fn() => $db->createCommand()->update('cms_ai_project', ['account_id' => 1], ['id' => 2])->execute(), static fn() => $db->createCommand()->update('cms_ai_project', ['account_id' => null], ['id' => 2])->execute());
        $refuses('a member added by hand', static fn() => $insert('cms_ai_project_member', ['ai_project_id' => 2, 'user_id' => 99, 'added_by' => 5, 'created_at' => $now]), static fn() => $db->createCommand()->delete('cms_ai_project_member', ['user_id' => 99])->execute());
        $refuses('a link made by hand', static fn() => $insert('cms_ai_project_link', ['ai_project_id' => 2, 'kind' => 'company', 'record_id' => 1, 'created_by' => 5, 'created_at' => $now]), static fn() => $db->createCommand()->delete('cms_ai_project_link', ['kind' => 'company'])->execute());
        $refuses('files of a chat in a new project', static function () use ($new, &$id, $db, $c) { $id = $new(['kind' => 'personal', 'owner_id' => 5, 'source_key' => 'personal:1:5']); $db->createCommand()->update('cms_ai_chat', ['ai_project_id' => $id], ['id' => $c['draft']])->execute(); },
            static function () use ($db, &$id, $c) { $db->createCommand()->update('cms_ai_chat', ['ai_project_id' => 1], ['id' => $c['draft']])->execute(); $db->createCommand()->delete('cms_ai_project', ['id' => $id])->execute(); });
        // An empty hidden project of an employee holds nothing: it does not stand in the way.
        $new(['kind' => 'personal', 'owner_id' => 5, 'source_key' => 'personal:1:5']);
    }
    $error = $harness->run($db, $class, 'safeDown');
    $ok($error === null && $dump() === $former && $harness->snapshot($db, $tables()) === $schema, 'the down: the former schema and every row as it was' . ($error ? " — $error" : ''));

    // ---------- stopped before every statement ----------
    foreach (['safeUp', 'safeDown'] as $method) {
        $points = 0;
        for ($limit = $share; ; $limit += $shares) {
            if ($method === 'safeDown' && ($error = $harness->run($db, $class, 'safeUp')) !== null) {
                throw new RuntimeException("FAILED: the up before a stopped down — $error");
            }
            $stopped = $harness->run($db, $class, $method, $limit);
            $error = $stopped === 'interrupted' ? $harness->run($db, $class, $method) : $stopped;
            $same = $method === 'safeUp' ? $dump(true) === $after && $harness->snapshot($db, $tables()) === $schemaAfter : $dump() === $former && $harness->snapshot($db, $tables()) === $schema;
            if ($error !== null || !$same) {
                throw new RuntimeException("FAILED: $method stopped before statement $limit and run again: " . ($error ?? 'another result'));
            }
            if ($method === 'safeUp' && ($error = $harness->run($db, $class, 'safeDown')) !== null) {
                throw new RuntimeException("FAILED: the down after an up stopped before statement $limit — $error");
            }
            foreach ($tables() as $table) {
                $db->createCommand("ALTER TABLE `$table` FORCE")->execute();
            }
            if ($stopped !== 'interrupted') {
                break;
            }
            $points++;
        }
        $ok($points * $shares > 20, "$method stopped before a statement ($points points" . ($shares > 1 ? ", share $share of $shares" : '') . ') and run again: the same schema and data as in one go');
    }

    // ---------- the record a chat is opened from (m261223_100000) ----------
    if ($share === 1) {
        $record = 'm261223_100000_ai_chat_record';
        require_once Yii::getAlias($path) . '/' . $record . '.php';
        $error = $harness->run($db, $class, 'safeUp');
        $db->createCommand()->update('cms_ai_chat', ['company_id' => 77], ['id' => [$c['draft'], $c['second']]])->execute();
        $before = $dump();
        $was = $harness->snapshot($db, $tables());
        $records = static fn(): array => array_map(static fn(array $r) => [(int)$r['id'], $r['record_kind'], (int)$r['record_id']], (new Query())->from('cms_ai_chat')->where(['not', ['record_kind' => null]])->orderBy('id')->all($db));
        $expected = [[$c['draft'], 'cms_company', 77], [$c['second'], 'cms_company', 77]];
        $ok($error === null && $harness->run($db, $record, 'safeUp') === null && $records() === $expected, 'a chat opened from a company keeps it as its record; the others have none');
        $ok($harness->run($db, $record, 'safeUp') === null && $records() === $expected, 'again: nothing changes');
        $db->createCommand()->update('cms_ai_chat', ['record_kind' => 'cms_deal', 'record_id' => 5], ['id' => $c['files']])->execute();
        $full = $dump();
        $ok($harness->run($db, $record, 'safeDown') === 'returned false' && $dump() === $full, 'the down refuses while a chat is about a record of another kind');
        $db->createCommand()->update('cms_ai_chat', ['record_kind' => 'cms_company', 'record_id' => 78], ['id' => $c['files']])->execute();
        $ok($harness->run($db, $record, 'safeDown') === null && $harness->snapshot($db, $tables()) === $was && (int)$one('cms_ai_chat', ['id' => $c['files']])['company_id'] === 78, 'the down: the former schema, companies in their column');
        $db->createCommand()->update('cms_ai_chat', ['company_id' => null], ['id' => $c['files']])->execute();
        $ok($dump() === $before, 'and every row as it was');
        foreach ([1, 2, 3] as $limit) {
            $harness->run($db, $record, 'safeUp', $limit);
            if ($harness->run($db, $record, 'safeUp') !== null || $records() !== $expected || $harness->run($db, $record, 'safeDown') !== null || $harness->snapshot($db, $tables()) !== $was) {
                throw new RuntimeException("FAILED: the record of a chat, stopped before statement $limit and run again");
            }
        }
        $ok(true, 'stopped before every statement and run again: the same');
    }
    echo "OK: $checks checks — three kinds of data moved, repeated, taken back, stopped at every statement; the executor was never asked.\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
    $exit = 1;
} finally {
    $cleanup();
}
exit($exit);
