<?php
/**
 * Projects of SkeekS AI (platform-plan crm/ai-projects.md, step П1), in process on the local stand: the API of projects,
 * the rights of section 4 at every operation of the service — another person's project number and chat number given to
 * each of them —, chats without a project apart from everybody, who pays, and a chat's move to another project with every
 * answer of the executor (done, busy, no room, no answer and the later end of it).
 *
 * People: an administrator (user 1) and three employees with the SkeekS AI right given inside the transaction — the
 * author, a member and a stranger. The executor is a fake transport of ExecutorClient with a store of its own. Everything
 * is written in one transaction that is rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/projects-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ChatMove;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\ProjectRulesStore;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\RunJobHandler;
use skeeks\cms\ai\service\StorageSync;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitGate;
use skeeks\cms\ai\service\Workspace;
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
    Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-' . ENV, 'params', 'params-web-' . ENV),
], 'params-web-' . ENV);
$settings = $config->get($config->has('web-' . ENV) ? 'web-' . ENV : 'web');
$settings['components']['request']['scriptFile'] = '/app/frontend/web/index.php';
$settings['components']['request']['scriptUrl'] = '/index.php';
$settings['components']['request']['hostInfo'] = 'http://localhost:8080';
$settings['components']['user']['enableSession'] = false;
new yii\web\Application($settings);
Yii::$app->errorHandler->unregister();
Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne(1));
if (!AiAccess::configured() || !in_array('codex', ChatApi::engines(1), true)) {
    throw new RuntimeException('User 1 needs SkeekS AI with the codex engine on this stand (params cmsAi, rbac/init).');
}

$params = &Yii::$app->params['cmsAi'];
$params['executorUrl'] = 'http://127.0.0.1:18794';
$params['limits'] = [];
$params['models']['units-test'] = ['title' => 'Проверка юнитов', 'engine' => 'codex', 'input' => 2, 'cached' => 0.1, 'output' => 10];
$params['engineModels']['codex'] = 'units-test';
$params['units'] = ['enabled' => false];
Yii::$app->set('jobs', new class extends yii\base\Component {
    public int $n = 0;
    public function push(string $type, array $payload, array $options = []): object
    {
        return (object)['id' => 970000000 + getmypid() % 10000 * 1000 + ++$this->n];
    }
    public function cancel($job, $userId = null): void
    {
    }
});

// ---------- the fake executor: a store by keys, moves of chats, a trash; $mode decides its next answers to a move ----------
$store = $calls = $answers = $trash = [];
$mode = 'ok';
$json = static fn(int $status, array $data): array => [$status, ['content-type' => 'application/json'], json_encode($data, JSON_UNESCAPED_UNICODE)];
ExecutorClient::$transport = static function (string $method, string $path, array $headers, ?string $body) use (&$store, &$calls, &$answers, &$trash, &$mode, $json): array {
    $data = json_decode((string)$body, true);
    $calls[] = [$method . ' ' . $path, $data];
    foreach ($answers as $pattern => $answer) {
        if (preg_match($pattern, "$method $path")) {
            return $json(...$answer);
        }
    }
    if ($method === 'PUT' && preg_match('~^/store/(\d+)$~', $path, $m)) {
        $sha = hash('sha256', (string)$body);
        $store["$m[1]/$sha"] = (string)$body;
        return $json(200, ['key' => "$m[1]/$sha", 'sha256' => $sha, 'size' => strlen((string)$body)]);
    }
    if ($method === 'GET' && preg_match('~^/store/(\d+/[0-9a-f]{64})$~', $path, $m)) {
        return isset($store[$m[1]]) ? [200, ['content-type' => 'application/octet-stream'], $store[$m[1]]] : $json(404, ['error' => 'Файл не найден.']);
    }
    if (preg_match('~^/workspaces/(\d+)/chats/(\d+)/move$~', $path, $m)) {
        if ($mode === 'down') {
            return [0, [], null];
        }
        if ($mode === 'busy') {
            return $json(409, ['error' => 'В этом чате сейчас выполняется поручение.', 'reason' => 'busy']);
        }
        if ($mode === 'full') {
            return $json(507, ['error' => 'В проекте занято 2 ГБ из 2 ГБ.', 'reason' => 'quota']);
        }
        foreach ($data['attachments'] as $sha) {
            $store[$data['project'] . '/' . $sha] = $store[$m[1] . '/' . $sha];
        }
        if ($mode === 'lost') {
            return [0, [], null]; // done, but the answer did not arrive
        }
        return $json(200, ['state' => 'moved', 'project' => $data['project'], 'replaced' => ['index.html'], 'aside' => ['docs' => 'from-chat/docs'], 'notDeleted' => [],
            'draft' => ['base' => str_repeat('a', 40), 'head' => str_repeat('b', 40), 'changed' => 3, 'state' => 'active']]);
    }
    if ($method === 'POST' && preg_match('~^/workspaces/(\d+)/trash$~', $path, $m)) {
        $now = time() * 1000 + count($calls);
        $trash[$m[1]] = ['id' => $m[1] . '-' . $now, 'project' => (int)$m[1], 'trashedAt' => $now, 'purgeAt' => $now + 30 * 86400000, 'chats' => [], 'bytes' => 10];
        return $json(200, ['state' => 'trashed', 'trash' => $trash[$m[1]]]);
    }
    if ($method === 'GET' && str_starts_with($path, '/trash')) {
        return $json(200, ['items' => array_values($trash)]);
    }
    if ($method === 'POST' && preg_match('~^/trash/(\d+)-\d+/restore$~', $path, $m)) {
        unset($trash[$m[1]]);
        return $json(200, ['state' => 'restored']);
    }
    if (preg_match('~/usage~', $path)) {
        return $json(200, ['used' => 1, 'quota' => 100, 'percent' => 1, 'parts' => ['repo' => 1], 'chats' => [], 'measuredAt' => time() * 1000]);
    }
    if ($method === 'GET' && preg_match('~^/workspaces/(\d+)(/chats/\d+)?/index$~', $path)) {
        return $json(200, ['main' => str_repeat('c', 40), 'head' => str_repeat('c', 40), 'files' => [['path' => 'secret.txt', 'type' => 'file', 'size' => 3, 'sha' => str_repeat('d', 40), 'kind' => 'text']]]);
    }
    if ($method === 'GET' && str_contains($path, '/files?path=')) {
        return [200, ['content-type' => 'application/octet-stream', 'x-skeeks-ai-sha' => str_repeat('d', 40)], 'тайна'];
    }
    return $json(200, ['state' => 'transferred', 'scope' => 'project', 'changes' => [], 'main' => str_repeat('c', 40), 'draft' => ['changed' => 0]]);
};

$db = Yii::$app->db;
$auth = Yii::$app->authManager;
$site = (int)Yii::$app->skeeks->site->id;
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
/** HTTP status of a refusal, 200 when there was none. */
$code = static function (callable $call): int {
    try {
        $call();
    } catch (yii\web\HttpException $e) {
        return $e->statusCode;
    }
    return 200;
};
$as = static function (int $user): void {
    Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne($user));
};
$key = static fn(): string => 'projects-' . bin2hex(random_bytes(10));
$send = static fn(array $data, array $files = []): array => ChatApi::send($data + ['message' => 'Поручение', 'clientKey' => $key()] + (isset($data['chatId']) ? [] : ['engine' => 'codex']), $files);
$row = static fn(int $chat): array => (new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->one();
$bridge = static function (string $op, int $run, array $fields = []) use ($db, $row): array {
    $db->createCommand()->update(ChatApi::RUN, ['lease' => str_repeat('p', 40), 'deliveries' => 1], ['id' => $run])->execute();
    $r = ChatApi::findRun($run);
    // The number is the test's own: a job of the stand that has it by chance is put aside for the transaction.
    $db->createCommand()->delete('{{%cms_job_run}}', ['and', ['id' => $r['job_run_id']], ['<>', 'job_type', ChatApi::JOB_TYPE]])->execute();
    $db->createCommand()->upsert('{{%cms_job_run}}', $GLOBALS['jobRow']((int)$r['job_run_id']), false)->execute();
    return RunBridge::handle($op, $row((int)$r['chat_id']), ['run' => $run, 'lease' => str_repeat('p', 40)] + $fields);
};
$jobColumns = $db->getTableSchema('{{%cms_job_run}}', true)->columns;
$jobRow = static function (int $id) use ($jobColumns): array {
    $values = ['id' => $id, 'job_type' => ChatApi::JOB_TYPE, 'status' => 'running', 'created_at' => time()];
    foreach ($jobColumns as $name => $column) {
        if (!isset($values[$name]) && !$column->allowNull && $column->defaultValue === null && !$column->autoIncrement) {
            $values[$name] = $column->phpType === 'integer' ? 0 : substr(bin2hex(random_bytes(16)), 0, $column->size ?: 32);
        }
    }
    return $values;
};
/** The run's end without the engine. */
$finish = static function (int $run, string $status = 'succeeded') use ($db): void {
    $db->createCommand()->update(ChatApi::RUN, ['status' => $status, 'finished_at' => time(), 'deliveries' => 1], ['id' => $run])->execute();
};
$asked = static fn(): int => count($GLOBALS['calls']);

$transaction = $db->beginTransaction();
$exit = 0;
try {
    $people = [];
    foreach ((new Query())->from('{{%cms_user}}')->where(['is_active' => 1])->andWhere(['>', 'id', 1])->select('id')->orderBy('id')->limit(500)->column() as $id) {
        if (!$auth->checkAccess((int)$id, AiAccess::PERMISSION) && !$auth->checkAccess((int)$id, 'cms/admin-tree/index') && count($people) < 4) {
            $people[] = (int)$id;
        }
    }
    [$author, $member, $stranger, $outsider] = $people;
    foreach ([$author, $member, $stranger] as $id) {
        $auth->assign($auth->getPermission(AiAccess::PERMISSION), $id);
        $auth->assign($auth->getPermission(AiAccess::enginePermission('codex')), $id);
    }
    $auth->invalidateCache();
    // The former project of the site: hidden, as on production.
    if (!$db->createCommand()->update(Projects::TABLE, ['kind' => 'common', 'state' => 'active', 'state_at' => time()], ['id' => $site])->execute()) {
        $db->createCommand()->insert(Projects::TABLE, ['id' => $site, 'site_id' => $site, 'kind' => 'common', 'name' => 'Сайт', 'created_at' => time(), 'instructions' => '', 'skills' => '', 'revision' => 0])->execute();
    }

    // ---------- creation, list, change ----------
    $as($author);
    $ok(Projects::list() === [] && Projects::siteProject() === null, 'nothing yet: no project in the list, the hidden project of the site is not one');
    $creation = $key();
    $made = Projects::create(['name' => "  Лендинг\nпекарни ", 'description' => 'Описание', 'members' => [$member], 'key' => $creation]);
    $p = $made['id'];
    $ok($p >= 1000000 && $made['name'] === 'Лендинг пекарни' && $made['role'] === 'owner' && $made['canManage'] && array_column($made['members'], 'role', 'id') === [$author => 'owner', $member => 'member'],
        'a project: a number far above the sites, its author and a member');
    $ok(Projects::create(['name' => 'Другое название', 'key' => $creation])['id'] === $p && count(Projects::list()) === 1, 'the same key again: the same project, nothing new');
    foreach (['' => 400, str_repeat('я', 121) => 400] as $name => $status) {
        $ok($code(fn() => Projects::create(['name' => (string)$name])) === $status, 'a name of ' . mb_strlen((string)$name) . ' characters is refused');
    }
    $ok($code(fn() => Projects::create(['name' => 'x', 'members' => [$outsider]])) === 400 && count(Projects::list()) === 1, 'somebody without the SkeekS AI right cannot be a member: nothing is created');
    $as($stranger);
    $other = Projects::create(['name' => 'Чужой', 'key' => $creation]);
    $ok($other['id'] !== $p, 'another person with the same key gets a project of his own, not the first one');
    $x = $other['id'];
    $shared = Projects::create(['name' => 'Быстрый сайт'], 'quick-site:15');
    $as($author);
    $ok($code(fn() => Projects::create(['name' => 'Быстрый сайт'], 'quick-site:15')) === 409, 'a project of the same CRM record led by somebody else: 409, no second one');
    $ok(array_column(Projects::list(), 'id') === [$p], 'the list holds only one\'s own projects');
    $u = Projects::update($p, ['name' => 'Пекарня', 'description' => 'Новое', 'runMinutes' => 90]);
    $ok($u['name'] === 'Пекарня' && $u['description'] === 'Новое' && $u['runMinutes'] === 90, 'the author changes the name, the description, the time limit');
    $as(1);
    $ok(array_intersect([$p, $x], array_column(Projects::list(), 'id')) === [$p, $x] || !array_diff([$p, $x], array_column(Projects::list(), 'id')), 'an administrator sees every project');
    $ok(Projects::get($p)['role'] === 'admin', 'as an administrator, not as a member');

    // ---------- chats and files to be guarded ----------
    $as($author);
    ProjectRulesStore::save($p, $author, 0, 'Правило пекарни', "## Навык\nТекст");
    $mine = $send(['project' => $p], [['name' => 'brief.txt', 'bytes' => 'бриф']]);
    $chat = (int)$mine['chatId'];
    $file = (int)(new Query())->from(['a' => ChatApi::ATTACHMENT])->innerJoin(['m' => ChatApi::MESSAGE], 'm.id = a.message_id')->where(['m.chat_id' => $chat])->select('a.id')->scalar();
    $ok((int)$row($chat)['ai_project_id'] === $p && isset($store[$p . '/' . hash('sha256', 'бриф')]), 'a chat in the project: its attachment is stored under the project');
    $start = $bridge('agentStart', (int)$mine['id']);
    $ok($start['project'] === ['id' => $p, 'name' => 'Пекарня', 'description' => 'Новое', 'links' => []] && $start['knowledge']['projectRules'] === 'Правило пекарни' && (int)ChatApi::findRun((int)$mine['id'])['time_limit'] === 5400,
        'the run gets the project\'s name, description, rules and time limit');
    $finish((int)$mine['id']);

    // Every operation with a project number and with a chat number: [what, call, is a change].
    $byProject = static fn(int $n): array => [
        'get' => fn() => Projects::get($n), 'members' => fn() => Projects::members($n), 'settings' => fn() => Projects::settings($n),
        'files list' => fn() => Workspace::listing(null, $n), 'file' => fn() => Workspace::read(null, 'secret.txt', $n),
        'archive' => fn() => Workspace::archive(null, '', tempnam(sys_get_temp_dir(), 'ai'), $n),
        'upload' => fn() => Workspace::upload(null, 'a.txt', 'x', null, $n), 'delete file' => fn() => Workspace::delete(null, 'a.txt', $n),
        'save settings' => fn() => Projects::saveSettings($n, ['revision' => ProjectRulesStore::get($n)['revision'], 'instructions' => 'x', 'skills' => '']),
        'new chat' => fn() => $send(['project' => $n]), 'new chat with a file' => fn() => $send(['project' => $n], [['name' => 'a.txt', 'bytes' => 'x']]),
    ];
    $manage = static fn(int $n): array => [
        'update' => fn() => Projects::update($n, ['name' => 'Угнан']), 'archive project' => fn() => Projects::archive($n), 'unarchive' => fn() => Projects::unarchive($n),
        'delete project' => fn() => Projects::delete($n, 'Пекарня'), 'restore project' => fn() => Projects::restore($n), 'add member' => fn() => Projects::addMember($n, $stranger),
        'remove member' => fn() => Projects::removeMember($n, $author === Yii::$app->user->id ? $member : $author), 'candidates' => fn() => Projects::candidates($n),
        'trash list' => fn() => Workspace::trashList($n), 'delete files' => fn() => Workspace::trashProject('Пекарня', $n),
        'time limit' => fn() => Projects::saveSettings($n, ['runMinutes' => 30, 'revision' => 1, 'instructions' => '', 'skills' => '']),
    ];
    $byChat = static fn(int $c): array => [
        'open' => fn() => ChatApi::chat($c), 'events' => fn() => ChatApi::events($c, 0), 'attachment' => fn() => ChatApi::file($c, $file), 'usage' => fn() => ChatApi::usage($c),
        'message' => fn() => $send(['chatId' => $c]), 'confirm' => fn() => ChatApi::confirm($c, 'x'), 'reject' => fn() => ChatApi::reject($c, 'x'), 'cancel' => fn() => ChatApi::cancel($c, 1),
        'steer' => fn() => ChatApi::steer($c, 1, 'x'), 'rename' => fn() => ChatApi::rename($c, 'x'), 'delete chat' => fn() => ChatApi::delete($c), 'move' => fn() => ChatApi::move($c, null),
        'draft list' => fn() => Workspace::listing($c), 'draft file' => fn() => Workspace::read($c, 'secret.txt'), 'draft archive' => fn() => Workspace::archive($c, '', tempnam(sys_get_temp_dir(), 'ai')),
        'draft upload' => fn() => Workspace::upload($c, 'a.txt', 'x', null), 'draft delete' => fn() => Workspace::delete($c, 'a.txt'), 'diff' => fn() => Workspace::diff($c, null),
        'transfer' => fn() => Workspace::transfer($c, [], []), 'refresh' => fn() => Workspace::refresh($c, []), 'dismiss' => fn() => Workspace::dismissProposal($c),
        'save attachment' => fn() => Workspace::saveAttachment($c, $file, 'b.txt'),
    ];
    $statuses = static fn(array $operations): array => array_map($code, $operations);
    $all = static fn(array $operations, int $status): bool => array_unique(array_values($statuses($operations))) === [$status];

    // ---------- a stranger: another person's project and chat by number ----------
    $as($stranger);
    $before = $asked();
    foreach ($byProject($p) + $manage($p) as $what => $call) {
        $ok($code($call) === 404, "a stranger, the project's number: «{$what}» — not found");
    }
    foreach ($byChat($chat) as $what => $call) {
        $ok($code($call) === 404, "a stranger, the chat's number: «{$what}» — not found");
    }
    $ok($asked() === $before, 'the executor was not asked once');
    $ok($code(fn() => $send(['project' => $p, 'message' => 'x'])) === 404 && $code(fn() => ChatApi::move((int)$send([])['chatId'], $p)) === 404, 'no chat of his own gets into the project: neither a new one nor a moved one');
    foreach ([$site => 'the hidden project of the site', Projects::personal($site, $author) => 'the hidden project of another person\'s chats', 999999999 => 'no project', 0 => 'zero', -1 => 'a negative number'] as $n => $what) {
        $ok($all($byProject($n) + $manage($n), 404), "$what: every operation — not found");
    }
    $as(1);
    $ok($all(array_diff_key($byProject($site) + $manage($site), []), 404) && $all($byProject(Projects::personal($site, $author)), 404), 'hidden projects are closed to an administrator as well');
    $ok($all($byChat($chat), 404), 'an administrator does not get another person\'s chat by any operation');

    // ---------- a member: works, does not manage ----------
    $as($member);
    $ok($statuses(array_diff_key($byProject($p), ['save settings' => 1])) === array_fill_keys(array_keys(array_diff_key($byProject($p), ['save settings' => 1])), 200), 'a member: files, memory, chats of the project');
    $saved = Projects::saveSettings($p, ['revision' => 1, 'instructions' => 'Правило участника', 'skills' => '', 'runMinutes' => 90]);
    $ok($saved['revision'] === 2 && $saved['instructions'] === 'Правило участника' && $saved['canEdit'] && !$saved['canManage'], 'a member edits the memory (the time limit unchanged is not a change)');
    foreach ($manage($p) as $what => $call) {
        $ok($code($call) === 403, "a member: «{$what}» — refused");
    }
    $ok($all($byChat($chat), 404), 'a member does not get another member\'s chat by any operation');
    $ok(!$auth->checkAccess($member, 'cms/admin-tree/index'), 'and all of it without the right on the site\'s sections');
    $own = $send(['project' => $p], [['name' => 'own.txt', 'bytes' => 'своё']]);
    $ownChat = (int)$own['chatId'];
    $ownFile = (int)(new Query())->from(['a' => ChatApi::ATTACHMENT])->innerJoin(['m' => ChatApi::MESSAGE], 'm.id = a.message_id')->where(['m.chat_id' => $ownChat])->select('a.id')->scalar();
    $state = ChatApi::chat($ownChat);
    $ok($state['project']['id'] === $p && $state['workspace']['canTransfer'] && $state['workspace']['canRead'] && !$state['workspace']['canAdmin'], 'the window\'s state: the project, what a member may do');

    // ---------- the member is removed while his run is going ----------
    $as($author);
    Projects::removeMember($p, $member);
    $as($member);
    $ok($all($byProject($p) + $manage($p), 404), 'removed: the project is not found by any operation');
    $state = ChatApi::chat($ownChat);
    $ok($state['project'] === null && str_contains((string)$state['projectNotice'], 'больше не участник') && count($state['history']) === 1 && !$state['workspace']['canRead'], 'his chat stays as history, with the reason');
    $before = $asked();
    foreach (['attachment' => fn() => ChatApi::file($ownChat, $ownFile), 'message' => fn() => $send(['chatId' => $ownChat], [['name' => 'a.txt', 'bytes' => 'y']]), 'confirm' => fn() => ChatApi::confirm($ownChat, 'x'),
        'steer' => fn() => ChatApi::steer($ownChat, (int)$own['id'], 'x'), 'move' => fn() => ChatApi::move($ownChat, null)] + array_filter($byChat($ownChat), static fn($k) => str_starts_with($k, 'draft') || in_array($k, ['diff', 'transfer', 'refresh', 'save attachment'], true), ARRAY_FILTER_USE_KEY) as $what => $call) {
        $ok($code($call) === 403, "his own chat of the closed project: «{$what}» — refused");
    }
    $ok($asked() === $before, 'the executor was not asked for any of it');
    $ok($code(fn() => $bridge('agentHeartbeat', (int)$own['id'])) === 403 && $code(fn() => $bridge('agentStart', (int)$own['id'])) === 403, 'the executor\'s calls for his run are refused: the engine stops');
    $db->createCommand()->update(ChatApi::RUN, ['lease' => null, 'deliveries' => 0], ['id' => $own['id']])->execute();
    $ok(Projects::chatRefusal($row($ownChat)) !== null, 'the observer sees the same refusal without a signed-in user');
    $as($author);
    Projects::addMember($p, $member);
    $as($member);
    $ok(ChatApi::file($ownChat, $ownFile)['content'] === 'своё' && ChatApi::chat($ownChat)['projectNotice'] === null, 'added again: everything is back');
    $ok($code(fn() => Projects::removeMember($p, $member)) === 200 && $code(fn() => Projects::get($p)) === 404, 'a member may leave by himself');
    $as($author);
    $ok($code(fn() => Projects::removeMember($p, $author)) === 409, 'the author cannot be removed');
    Projects::addMember($p, $member);
    Projects::addMember($p, $member);
    $ok(count(Projects::members($p)) === 2, 'the same member twice is one member');
    $ok(in_array($stranger, array_column(Projects::candidates($p), 'id'), true) && !array_intersect([$author, $member, $outsider], array_column(Projects::candidates($p), 'id')), 'candidates: with the right, not in the project yet');
    $finish((int)$own['id']);

    // ---------- chats without a project ----------
    $as($author);
    $loose = $send([], [['name' => 'l.txt', 'bytes' => 'личное']]);
    $looseChat = (int)$loose['chatId'];
    $personal = (int)$row($looseChat)['ai_project_id'];
    $finish((int)$loose['id']);
    $as($member);
    $theirs = (int)$row((int)$send([])['chatId'])['ai_project_id'];
    $ok($personal !== $theirs && Projects::row($personal)['kind'] === 'personal' && !in_array($personal, array_column(Projects::list(), 'id'), true), 'chats without a project: everybody in a hidden project of his own');
    $as($author);
    $ok((int)$row((int)$send([])['chatId'])['ai_project_id'] === $personal, 'the next one goes to the same place');
    $start = $bridge('agentStart', (int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $looseChat])->max('id'));
    $ok(isset($start['done']) || ($start['project'] === null && $start['knowledge']['projectRules'] === ''), 'no project data');
    $fresh = $send([]);
    $start = $bridge('agentStart', (int)$fresh['id']);
    $ok($start['project'] === null && $start['knowledge']['projectRules'] === '' && $start['knowledge']['projectSkills'] === '', 'a run without a project gets no rules and no name of any project');
    $db->createCommand()->update(Projects::TABLE, ['instructions' => 'Чужая память'], ['id' => $personal])->execute();
    $ok(ProjectRulesStore::forRun($personal)['projectRules'] === '', 'even if something was written there');
    $finish((int)$fresh['id']);
    $ok($code(fn() => Workspace::transfer($looseChat, [], [])) === 409 && $code(fn() => Workspace::refresh($looseChat, [])) === 409 && $code(fn() => Workspace::saveAttachment($looseChat, 1, 'a.txt')) === 404,
        'nothing to transfer its files to');
    $ok(ChatApi::chat($looseChat)['project'] === null && ChatApi::chat($looseChat)['workspace']['canRead'] && !ChatApi::chat($looseChat)['workspace']['canTransfer'], 'the window: no project, its own files only');

    // ---------- archive ----------
    Projects::archive($p);
    $ok(Projects::list() === [] && array_column(Projects::list('archived'), 'id') === [$p], 'archived: out of the list, in the archive');
    $ok($code(fn() => Projects::get($p)) === 200 && $code(fn() => Workspace::listing(null, $p)) === 200 && $code(fn() => ChatApi::file($chat, $file)) === 200, 'reading is as before');
    $before = $asked();
    foreach (['upload' => 409, 'delete file' => 409, 'save settings' => 409, 'new chat' => 409, 'new chat with a file' => 409] as $what => $status) {
        $ok($code($byProject($p)[$what]) === $status, "an archived project: «{$what}» — refused");
    }
    foreach (['message', 'confirm', 'draft upload', 'draft delete', 'transfer', 'refresh', 'save attachment'] as $what) {
        $was = $asked();
        $ok($code($byChat($chat)[$what]) === 409, "a chat of an archived project: «{$what}» — refused");
    }
    $ok($code(fn() => ChatApi::move($looseChat, $p)) === 409 && $code(fn() => Projects::addMember($p, $stranger)) === 409, 'no chat is moved into it, no member added');
    Projects::unarchive($p);
    $ok($code(fn() => $send(['chatId' => $chat])) === 200, 'back from the archive: work goes on');

    // ---------- the trash ----------
    $ok($code(fn() => Projects::delete($p, 'Пекарня')) === 409 && Projects::row($p)['state'] === 'active', 'a run is going: not deleted');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['chat_id' => (new Query())->from(ChatApi::CHAT)->where(['ai_project_id' => $p])->select('id'), 'status' => ChatApi::ACTIVE])->execute();
    $ok($code(fn() => Projects::delete($p, 'не то')) === 400, 'the name is typed to confirm');
    $answers['~^POST /workspaces/' . $p . '/trash~'] = [503, ['error' => 'x', 'reason' => 'draining']];
    $ok($code(fn() => Projects::delete($p, 'пекарня')) === 503 && Projects::row($p)['state'] === 'active', 'the executor unavailable: the project stays as it was');
    unset($answers['~^POST /workspaces/' . $p . '/trash~']);
    $gone = Projects::delete($p, 'пекарня');
    $ok($gone['state'] === 'deleted' && Projects::list() === [] && Projects::list('deleted')[0]['until'] > time() + 29 * 86400, 'in the trash: until when it can come back');
    $as($member);
    $ok($code(fn() => Projects::get($p)) === 404 && Projects::list('deleted') === [], 'a member no longer sees it');
    $entry = (int)(new Query())->from(Workspace::TRASH)->where(['ai_project_id' => $p])->max('id');
    $ok($code(fn() => Workspace::restoreProject($entry)) === 404, 'and cannot bring it back by the number of the trash entry');
    $as($stranger);
    $ok($code(fn() => Workspace::restoreProject($entry)) === 404, 'a stranger does not find the entry');
    $as($author);
    $ok($code(fn() => $send(['chatId' => $chat])) === 409 && $code(fn() => $send(['project' => $p])) === 409 && $code(fn() => Projects::update($p, ['name' => 'x'])) === 409, 'nothing is done in a deleted project');
    $sync = StorageSync::projects();
    $before = $asked();
    StorageSync::run();
    $ok(in_array($p, $sync, true) && !array_filter(array_slice($calls, $before), static fn($c) => str_contains($c[0], '/workspaces/' . $p . '/') || str_contains($c[0], '/store/' . $p . '/')),
        'the daily reconciliation leaves a deleted project alone: no new folder is opened');
    $ok(Projects::restore($p)['state'] === 'active' && $code(fn() => $send(['chatId' => $chat])) === 200, 'back with its files');
    $finish((int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $chat])->max('id'));
    $ok(Workspace::trashProject('Пекарня', $p)['state'] === 'trashed' && Projects::row($p)['state'] === 'active', 'only the files to the trash: the project stays');
    $filesEntry = (int)(new Query())->from(Workspace::TRASH)->where(['ai_project_id' => $p])->max('id');
    $as($member);
    $ok($code(fn() => Workspace::restoreProject($filesEntry)) === 403, 'a member does not bring the files back');
    $as($stranger);
    $ok($code(fn() => Workspace::restoreProject($filesEntry)) === 404, 'a stranger does not find this entry either');
    $as($author);
    $ok(Workspace::restoreProject($filesEntry)['state'] === 'restored', 'the author does');
    $send(['chatId' => $chat]);
    $finish((int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $chat])->max('id'));
    // Cut off between the record and the executor: the daily reconciliation takes the files to the trash.
    $db->createCommand()->update(Projects::TABLE, ['state' => 'deleted', 'state_at' => time()], ['id' => $p])->execute();
    $was = $asked();
    StorageSync::run();
    $ok(in_array('POST /workspaces/' . $p . '/trash', array_column(array_slice($calls, $was), 0), true) && Projects::trashEntry($p)['state'] === 'trashed', 'a deletion cut off half-way is finished by the reconciliation');
    $trash = [];
    $ok($code(fn() => Projects::restore($p)) === 410 && Projects::row($p)['state'] === 'deleted', 'the term is over at the executor: 410, it stays deleted');
    $db->createCommand()->update(Projects::TABLE, ['state' => 'active'], ['id' => $p])->execute();
    $db->createCommand()->delete(Workspace::TRASH, ['ai_project_id' => $p])->execute();

    // ---------- a chat to another project ----------
    $sha = hash('sha256', 'личное');
    $looseFile = (int)(new Query())->from(ChatApi::ATTACHMENT)->where(['store_key' => $personal . '/' . $sha])->select('id')->scalar();
    $db->createCommand()->update(ChatApi::CHAT, ['account_id' => 5, 'transfer_proposal' => '{"files":[]}'], ['id' => $looseChat])->execute();
    $running = $send(['chatId' => $looseChat]);
    $ok($code(fn() => ChatApi::move($looseChat, $p)) === 409 && (int)$row($looseChat)['ai_project_id'] === $personal && $row($looseChat)['move_project_id'] === null, 'during a run: refused, nothing begun');
    $finish((int)$running['id']);
    foreach (['busy' => 409, 'full' => 507] as $mode => $status) {
        $ok($code(fn() => ChatApi::move($looseChat, $p)) === $status && $row($looseChat)['move_project_id'] === null && (int)$row($looseChat)['ai_project_id'] === $personal
            && ChatApi::file($looseChat, $looseFile)['content'] === 'личное', "the executor refuses ($mode): the chat stays whole where it was");
    }
    $mode = 'ok';
    $ok($code(fn() => ChatApi::move($looseChat, $x)) === 404, 'not into a project closed to him');
    $result = ChatApi::move($looseChat, $p);
    $now = $row($looseChat);
    $ok($result['state'] === 'moved' && $result['replaced'] === ['index.html'] && (array)$result['aside'] === ['docs' => 'from-chat/docs'] && (int)$now['ai_project_id'] === $p && $now['move_project_id'] === null
        && $now['account_id'] === null && $now['transfer_proposal'] === null && (int)$now['workspace_changed'] === 3, 'moved: the project, a new account, the draft\'s state, no old proposal');
    $call = end($calls);
    $ok($call[0] === "POST /workspaces/$personal/chats/$looseChat/move" && $call[1]['project'] === $p && $call[1]['attachments'] === [$sha], 'the executor was told both projects and the attachments');
    $ok(ChatApi::file($looseChat, $looseFile)['content'] === 'личное' && (new Query())->from(ChatApi::ATTACHMENT)->where(['id' => $looseFile])->select('store_key')->scalar() === $p . '/' . $sha, 'the attachment opens by its new key');
    $ok(ChatApi::move($looseChat, $p) === ['state' => 'same'], 'the same project: nothing to do');
    // No answer: the chat waits, nothing is lost, the next use finishes it.
    $mode = 'lost';
    $wait = ChatApi::move($looseChat, null);
    $now = $row($looseChat);
    $ok($wait['state'] === 'moving' && (int)$now['ai_project_id'] === $p && (int)$now['move_project_id'] === $personal && ChatApi::chat($looseChat)['moving'] === true, 'no answer from the executor: «moving», the chat keeps its project until the end');
    $mode = 'down';
    $ok($code(fn() => $send(['chatId' => $looseChat])) === 503 && $code(fn() => Workspace::upload($looseChat, 'a.txt', 'x', null)) === 503 && $code(fn() => ChatApi::move($looseChat, $x)) === 404
        && $code(fn() => ChatApi::move($looseChat, $p)) === 409, 'meanwhile: no runs, no changes, no other move');
    $mode = 'ok';
    $sent = $send(['chatId' => $looseChat]);
    $ok((int)$row($looseChat)['ai_project_id'] === $personal && $row($looseChat)['move_project_id'] === null && ChatApi::file($looseChat, $looseFile)['content'] === 'личное', 'the next message finishes the move first');
    $finish((int)$sent['id']);
    $mode = 'lost';
    ChatApi::move($looseChat, $p);
    $mode = 'busy';
    $ok($code(fn() => Workspace::listing($looseChat)) === 409 && (int)$row($looseChat)['move_project_id'] === $p, 'busy at the executor when a begun move is finished: it is not given up');
    $mode = 'ok';
    $summary = StorageSync::run();
    $ok($summary['chatsMoved'] === 1 && (int)$row($looseChat)['ai_project_id'] === $p, 'the daily reconciliation finishes it');
    $empty = (int)$send([])['chatId'];
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['chat_id' => $empty])->execute();
    $before = $asked();
    $ok(ChatApi::move($empty, $p)['state'] === 'moved' && $asked() === $before && (int)$row($empty)['ai_project_id'] === $p, 'a chat with nothing at the executor: moved at once, the executor is not asked');
    $db->createCommand()->update(ChatApi::CHAT, ['workspace_state' => 'removed'], ['id' => $empty])->execute();
    $ok($code(fn() => ChatApi::move($empty, null)) === 409, 'a chat whose files are in the trash is not moved');

    // ---------- who pays ----------
    $template = (new Query())->from('{{%cms_deal}}')->orderBy(['id' => SORT_ASC])->one();
    $newAccount = static function (string $name) use ($db, $template): int {
        $db->createCommand()->insert('{{%cms_deal}}', ['name' => $name, 'end_at' => time() + 20 * 86400, 'is_active' => 1] + array_diff_key($template, ['id' => 1, 'name' => 1, 'end_at' => 1, 'is_active' => 1]))->execute();
        $account = UnitAccount::open((int)$db->lastInsertID, 1);
        UnitAccount::grant($account, 10000000, UnitAccount::formKey(), ['termEnd' => time() + 20 * 86400, 'tariff' => 'test', 'userId' => 1]);
        return $account;
    };
    $common = $newAccount('Услуга установки');
    $own = $newAccount('Услуга проекта');
    $db->createCommand()->delete(UnitAccount::PROJECT, ['site_id' => $site])->execute();
    UnitAccount::bindProject($common, $site, 1);
    $params['units']['enabled'] = true;
    $account = static fn(int $run): int => (int)ChatApi::findRun($run)['account_id'];
    $work = static function (int $run) use ($bridge): void {
        $bridge('agentStart', $run);
        $bridge('agentFinish', $run, ['text' => 'Готово', 'usage' => ['input' => 10000, 'cached' => 0, 'output' => 1000, 'calls' => 1, 'tools' => 0, 'model' => '']]);
    };
    $one = $send(['project' => $p]);
    $payChat = (int)$one['chatId'];
    $ok($account((int)$one['id']) === $common, 'the installation pays by default');
    $ok($code(fn() => Projects::update($p, ['account' => $own])) === 403 && Projects::payers() === [], 'the author does not manage the service: he cannot choose it');
    $as(1);
    $set = Projects::update($p, ['account' => $own]);
    $ok($set['account']['id'] === $own && $set['account']['name'] === 'Услуга проекта' && in_array($own, array_column(Projects::payers(), 'id'), true), 'an administrator chooses the service that pays');
    $as($author);
    $ok(Projects::get($p)['account'] === ['id' => $own, 'name' => null], 'the author sees that there is one, not the name of a service closed to him');
    $work((int)$one['id']);
    $ok(UnitAccount::entry($common, 'run:' . $one['id']) !== null && UnitAccount::entry($own, 'run:' . $one['id']) === null, 'the run going at the change is debited where it was accepted');
    $two = $send(['chatId' => $payChat]);
    $work((int)$two['id']);
    $entry = UnitAccount::entry($own, 'run:' . $two['id']);
    $ok($row($payChat)['account_id'] !== null && (int)$row($payChat)['account_id'] === $common, 'the chat remembers the installation\'s account, not the payer of its project');
    $ok($account((int)$two['id']) === $own && (int)$entry['amount'] === -30000 && (int)$entry['ai_project_id'] === $p && (int)$entry['site_id'] === $site, 'the next one — from the project\'s service, with the project in the journal');
    ChatApi::move($payChat, null);
    $three = $send(['chatId' => $payChat]);
    $ok($account((int)$three['id']) === $common, 'the chat moved out of the project spends from the installation again');
    $work((int)$three['id']);
    $as(1);
    Projects::update($p, ['account' => null]);
    $as($author);
    ChatApi::move($payChat, $p);
    $four = $send(['chatId' => $payChat]);
    $ok($account((int)$four['id']) === $common, 'the payer taken away: the installation');
    $work((int)$four['id']);
    $ok(UnitAccount::reconcile($common) === [] && UnitAccount::reconcile($own) === [], 'both journals add up');
    $usage = ChatApi::usage($payChat);
    $rows = array_column($usage['mineByProject'], 'units', 'project');
    $ok(isset($rows['Пекарня'], $rows['']) && $rows['Пекарня'] >= 60000, '«Расход» by projects of SkeekS AI, chats without one together');
    $as($stranger);
    $parts = array_column(UnitCrm::breakdown($common, null)['projects'], 'units', 'label');
    $ok(isset($parts['Проект №' . $p]) && !isset($parts['Пекарня']), 'a report read by somebody outside the project does not name it');
    $as($author);
    $ok(isset(array_column(UnitCrm::breakdown($common, null)['projects'], 'units', 'label')['Пекарня']), 'for its member it does');
    $params['units']['enabled'] = false;

    // ---------- the author hands over ----------
    $ok($code(fn() => Projects::update($p, ['owner' => $member])) === 403, 'the author himself does not hand the project over');
    $as(1);
    $ok($code(fn() => Projects::update($p, ['owner' => $outsider])) === 400, 'not to somebody without the SkeekS AI right');
    $roles = array_column(Projects::update($p, ['owner' => $member])['members'], 'role', 'id');
    $ok($roles === [$member => 'owner', $author => 'member'], 'an administrator does: the former author stays as a member');
    $auth->revoke($auth->getPermission(AiAccess::PERMISSION), $member);
    $auth->invalidateCache();
    $as($member);
    $ok($all($byProject($p) + $manage($p) + $byChat($ownChat), 403), 'without the SkeekS AI right even the author gets nothing by any operation');
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
    $auth->invalidateCache();
}
if ($exit === 0) {
    echo "OK: $checks checks — projects: creation with a repeat key, list, members, archive, trash; every operation by another person's project and chat number; a removed member; chats without a project; "
        . "a move with every answer of the executor; who pays; the author handed over.\n";
}
exit($exit);
