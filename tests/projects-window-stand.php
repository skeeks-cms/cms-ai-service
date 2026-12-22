<?php
/**
 * What the window of SkeekS AI gets for its lists and pages (platform-plan crm/ai-projects.md, step П2), in process on the
 * local stand: the column on the left, the search, the page of a project, a chat not started yet, the archive and the trash
 * — who sees what in each of them, where a chat of a closed project is shown, and that the number of queries does not
 * depend on how many projects and chats there are (50 projects, 500 chats).
 *
 * People: an administrator (user 1) and three employees with the SkeekS AI right only, given inside the transaction. The
 * executor is a fake transport. Everything is written in one transaction that is rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/projects-window-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ChatList;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\Projects;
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
$params['units'] = ['enabled' => false];

// The executor: the trash, and a move whose answer is $move.
$json = static fn(int $status, array $data): array => [$status, ['content-type' => 'application/json'], json_encode($data)];
$trash = [];
$move = 'ok';
ExecutorClient::$transport = static function (string $method, string $path) use (&$trash, &$move, $json): array {
    if ($method === 'POST' && preg_match('~^/workspaces/(\d+)/trash$~', $path, $m)) {
        $now = time() * 1000 + count($trash);
        $trash[$m[1]] = ['id' => $m[1] . '-' . $now, 'project' => (int)$m[1], 'trashedAt' => $now, 'purgeAt' => $now + 30 * 86400000, 'chats' => [], 'bytes' => 10];
        return $json(200, ['state' => 'trashed', 'trash' => $trash[$m[1]]]);
    }
    if ($method === 'GET' && str_starts_with($path, '/trash')) {
        return $json(200, ['items' => array_values($trash)]);
    }
    if (str_ends_with($path, '/move')) {
        return $move === 'down' ? [0, [], null] : $json(200, ['state' => 'moved', 'replaced' => ['index.html'], 'aside' => ['docs' => 'from-chat/docs'], 'notDeleted' => ['old.txt'],
            'draft' => ['base' => str_repeat('a', 40), 'head' => str_repeat('b', 40), 'changed' => 1, 'state' => 'active']]);
    }
    return $json(200, ['state' => 'restored']);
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
/** Queries of a call and its time, ms. */
$measure = static function (callable $call): array {
    $logger = Yii::getLogger();
    $logger->flushInterval = 1000000;
    $logger->messages = [];
    $start = microtime(true);
    $result = $call();
    $time = (microtime(true) - $start) * 1000;
    $n = count(array_filter($logger->messages, static fn($m) => $m[1] === yii\log\Logger::LEVEL_PROFILE_BEGIN && str_starts_with((string)$m[2], 'yii\db\Command::')));
    $logger->messages = [];
    return [$n, $time, $result];
};
$db->enableProfiling = true;
$clock = time();
$chat = static function (int $owner, string $title, ?int $project, array $fields = [], ?string $text = null) use ($db, $site, &$clock): int {
    $db->createCommand()->insert(ChatApi::CHAT, $fields + ['owner_id' => $owner, 'site_id' => $site, 'ai_project_id' => $project ?? Projects::personal($site, $owner),
        'engine' => 'codex', 'title' => $title, 'updated_at' => --$clock])->execute();
    $id = (int)$db->lastInsertID;
    if ($text !== null) {
        $db->createCommand()->insert(ChatApi::MESSAGE, ['chat_id' => $id, 'role' => 'user', 'text' => $text, 'created_at' => $clock])->execute();
    }
    return $id;
};
$titles = static fn(array $chats): array => array_column($chats, 'title');
$found = static fn(array $list, int $id): ?array => array_column($list['projects'], null, 'id')[$id] ?? null;

$transaction = $db->beginTransaction();
$exit = 0;
try {
    $people = [];
    foreach ((new Query())->from('{{%cms_user}}')->where(['is_active' => 1])->andWhere(['>', 'id', 1])->select('id')->orderBy('id')->limit(500)->column() as $id) {
        if (!$auth->checkAccess((int)$id, AiAccess::PERMISSION) && !$auth->checkAccess((int)$id, 'cms/admin-tree/index') && count($people) < 3) {
            $people[] = (int)$id;
        }
    }
    [$author, $member, $stranger] = $people;
    foreach ($people as $id) {
        $auth->assign($auth->getPermission(AiAccess::PERMISSION), $id);
        $auth->assign($auth->getPermission(AiAccess::enginePermission('codex')), $id);
    }
    $auth->invalidateCache();
    $ok(!$auth->checkAccess($author, 'cms/admin-company'), 'the employees have no right on the CRM (control)');

    // ---------- an empty window ----------
    $as($author);
    $list = ChatList::sidebar();
    $ok($list === ['pinned' => [], 'projects' => [], 'recent' => [], 'recentMore' => false, 'closed' => ['archived' => 0, 'deleted' => 0]], 'nothing yet: every part is empty');
    $new = ChatApi::chat(null);
    $ok($new['chatId'] === null && $new['project'] === null && $new === ChatApi::blank(), 'the first opening: a new chat without a project');

    // ---------- the column ----------
    $p = Projects::create(['name' => 'Пекарня «Зерно»', 'members' => [$member]])['id'];
    $q = Projects::create(['name' => 'Архивная работа'])['id'];
    $d = Projects::create(['name' => 'Лишнее'])['id'];
    $as($stranger);
    $x = Projects::create(['name' => 'Чужая пекарня'])['id'];
    $theirs = $chat($stranger, 'Тайна пекарни', $x, [], 'тайна');
    $as($member);
    $other = $chat($member, 'Чат участника', $p, [], 'булка участника');
    $as($author);
    $mine = [];
    for ($i = 1; $i <= 7; $i++) {
        $mine[] = $chat($author, "Чат $i", $p, [], $i === 7 ? 'особенная булка' : null);
    }
    $pin = $chat($author, 'Закреплённый', $p, ['is_pinned' => 1]);
    $loose = $chat($author, 'Без проекта', null, ['pending' => '{"id":"x"}', 'workspace_changed' => 2]);
    $filed = $chat($author, 'Чат архива', $q);
    $filedPin = $chat($author, 'Закреплённый в архиве', $q, ['is_pinned' => 1]);
    $gone = $chat($author, 'Чат корзины', $d);
    $db->createCommand()->insert(ChatApi::RUN, ['chat_id' => $mine[0], 'request_key' => str_repeat('w', 64), 'status' => 'running', 'message_id' => 0, 'engine' => 'codex', 'state' => '{}',
        'created_by' => $author, 'created_at' => time(), 'updated_at' => time()])->execute();
    Projects::archive($q);
    Projects::delete($d, 'лишнее');
    $list = ChatList::sidebar();
    $one = $found($list, $p);
    $ok(array_column($list['projects'], 'id') === [$p] && $titles($one['chats']) === ['Чат 1', 'Чат 2', 'Чат 3', 'Чат 4', 'Чат 5'] && $one['more'] && $one['total'] === 8, 'a project: its last five chats, the number of all');
    $ok($one['canManage'] && $one['canEdit'] && !isset($one['last']) && !isset($one['description']), 'what the row needs and nothing else');
    $ok($titles($list['pinned']) === ['Закреплённый'] && $list['pinned'][0]['project']['name'] === 'Пекарня «Зерно»', 'pinned ones apart, with their project; one of an archived project is not there');
    $ok($titles($list['recent']) === ['Без проекта'] && $list['recent'][0]['project'] === null && $list['recent'][0]['waiting'] && $list['recent'][0]['draft'] === 2, '«Недавние»: only chats without a project, none of the archive or the trash');
    $ok($one['chats'][0]['working'] && !$one['chats'][1]['working'], 'a chat at work is marked');
    $ok($list['closed'] === ['archived' => 1, 'deleted' => 1], 'how many projects the archive and the trash hold');
    ChatApi::pin($mine[1], true);
    $ok(count(ChatList::sidebar()['pinned']) === 2 && $code(static fn() => ChatApi::pin($theirs, true)) === 404, 'one\'s own chat is pinned, another person\'s is not found');
    ChatApi::pin($mine[1], false);
    $page = ChatList::ofProject($p);
    $ok($page['total'] === 8 && !$page['more'] && !in_array('Чат участника', $titles($page['chats']), true), 'the page of the project: all of one\'s own chats, no one else\'s');

    // ---------- the archive and the trash ----------
    $ok(array_column(Projects::list('archived'), 'id') === [$q] && Projects::list('archived')[0]['stateAt'] >= time() - 5, 'the archive: since when');
    $ok(array_column(Projects::list('deleted'), 'until', 'id')[$d] > time() + 29 * 86400, 'the trash: until when it can come back');
    $ok($titles(ChatList::ofProject($q)['chats']) === ['Чат архива', 'Закреплённый в архиве'] && $titles(ChatList::ofProject($d)['chats']) === ['Чат корзины'], 'their chats are on the pages of the projects');
    $as($member);
    $ok($code(static fn() => ChatList::ofProject($d)) === 404 && Projects::list('deleted') === [] && ChatList::sidebar()['closed'] === ['archived' => 0, 'deleted' => 0], 'somebody else sees neither');
    $as($author);

    // ---------- the search ----------
    $result = ChatList::search('ПЕКАРН');
    $ok(array_column($result['projects'], 'id') === [$p] && $result['chats'] === [], 'projects by a part of the name in any case; another person\'s project and chat are not found');
    $result = ChatList::search('особенная');
    $ok($titles($result['chats']) === ['Чат 7'] && $result['chats'][0]['project']['id'] === $p, 'a chat by the text of its messages, with its project');
    $result = ChatList::search('архив');
    $ok(array_column($result['projects'], 'state') === ['archived'] && count($result['chats']) === 2 && $result['chats'][0]['project']['state'] === 'archived', 'an archived project and its chats are found and marked');
    $ok(ChatList::search('корзины')['chats'][0]['project']['state'] === 'deleted', 'a chat of a project in the trash as well');
    $ok(ChatList::search('булка участника')['chats'] === [] && ChatList::search('100%_') === ['projects' => [], 'chats' => [], 'more' => false], 'another member\'s messages are not searched, signs of LIKE are plain text');
    $ok($code(static fn() => ChatList::search(str_repeat('я', 201))) === 400, 'a too long query is refused');

    // ---------- somebody outside, an administrator ----------
    $as($stranger);
    $list = ChatList::sidebar();
    $ok(array_column($list['projects'], 'id') === [$x] && ChatList::search('зерно')['projects'] === [], 'a stranger: the project is neither in the column nor in the search');
    foreach (['its page' => static fn() => Projects::get($p), 'its chats' => static fn() => ChatList::ofProject($p), 'a new chat in it' => static fn() => ChatApi::blank($p)] as $what => $call) {
        $ok($code($call) === 404, "a stranger, by the number: $what — not found");
    }
    $as(1);
    $list = ChatList::sidebar();
    $ok($found($list, $p)['role'] === 'admin' && $found($list, $p)['chats'] === [] && $found($list, $p)['total'] === 0 && $found($list, $x) !== null, 'an administrator: every project, no chats of other people');
    $ok(ChatList::ofProject($p)['chats'] === [] && ChatList::search('особенная')['chats'] === [] && $code(static fn() => ChatApi::chat($mine[0])) === 404, 'neither on the page, nor in the search, nor by the number');
    $own = Projects::create(['name' => 'Своя работа администратора'])['id'];
    $order = array_column(ChatList::sidebar()['projects'], 'id');
    $ok(array_search($own, $order, true) < array_search($p, $order, true), 'his own projects come before the ones he only looks after');
    $page = Projects::get($p);
    $ok($page['isAdmin'] && array_filter($page['members'], static fn($m) => $m['me']) === [], 'may hand it over, not a member himself');

    // ---------- a member who left ----------
    $as($member);
    $ok($titles($found(ChatList::sidebar(), $p)['chats']) === ['Чат участника'] && array_column(Projects::get($p)['members'], 'me', 'id')[$member] && !Projects::get($p)['isAdmin'], 'a member: the project with his own chats');
    Projects::removeMember($p, $member);
    $list = ChatList::sidebar();
    $ok($list['projects'] === [] && $list['recent'][0]['id'] === $other && $list['recent'][0]['closed'] && $list['recent'][0]['project'] === null, 'left: his chat is among the latest ones, marked, without the name of the project');
    $ok(ChatList::search('булка')['chats'][0]['closed'] === true && $code(static fn() => ChatList::ofProject($p)) === 404, 'the search finds it without the name as well');
    $as($author);
    Projects::archive($p);
    $as($member);
    $ok(ChatList::sidebar()['recent'] === [], 'and when the project is archived it is not among chats without a project');
    $as($author);
    Projects::unarchive($p);

    // ---------- a chat not started yet, a move ----------
    $blank = ChatApi::blank($p);
    $ok($blank['chatId'] === null && $blank['project']['id'] === $p && $blank['workspace']['canTransfer'] && $blank['engines'] === ['codex'], 'a new chat in the project');
    $ok($code(static fn() => ChatApi::blank($x)) === 404 && $code(static fn() => ChatApi::blank($site)) === 404 && ChatApi::blank($q)['project']['state'] === 'archived', 'not in a closed one; an archived one says so');
    $db->createCommand()->update(ChatApi::RUN, ['deliveries' => 1, 'status' => 'succeeded'], ['chat_id' => $mine[0]])->execute();
    $db->createCommand()->insert(ChatApi::RUN, ['chat_id' => $loose, 'request_key' => str_repeat('l', 64), 'status' => 'succeeded', 'deliveries' => 1, 'message_id' => 0, 'engine' => 'codex', 'state' => '{}',
        'created_by' => $author, 'created_at' => time(), 'updated_at' => time()])->execute();
    $move = 'down';
    $ok(ChatApi::move($loose, $p)['state'] === 'moving', 'the executor is silent: the move is not finished');
    $state = ChatApi::chat($loose);
    $ok($state['moving'] === true && $state['movingTo'] === ['id' => $p, 'name' => 'Пекарня «Зерно»'] && $state['project'] === null, 'the open chat says where it is going');
    $ok(in_array('Без проекта', $titles($found(ChatList::sidebar(), $p)['chats']), true) || $found(ChatList::sidebar(), $p)['total'] === 9, 'the column shows it where it is going');
    $move = 'ok';
    $again = ChatApi::move($loose, $p);
    $ok($again['state'] === 'moved' && $again['replaced'] === ['index.html'] && (array)$again['aside'] === ['docs' => 'from-chat/docs'] && $again['notDeleted'] === ['old.txt'], 'the same move again finishes it and tells about the files');
    $ok(ChatApi::chat($loose)['movingTo'] === null && ChatApi::chat($loose)['project']['id'] === $p, 'nothing is moving any more');
    $move = 'down';
    ChatApi::move($loose, null);
    $ok(ChatApi::chat($loose)['movingTo'] === ['id' => null, 'name' => null], 'out of the project: no number, no name');

    // ---------- the trash is over ----------
    $db->createCommand()->update(Workspace::TRASH, ['state' => 'purged'], ['ai_project_id' => $d])->execute();
    $ok(Projects::list('deleted') === [] && ChatList::sidebar()['closed']['deleted'] === 0 && ChatList::search('корзины')['chats'][0]['project'] === null, 'its term is over: not in the trash any more, the chat is still found');
    $ok(Projects::payers() === [], 'without the account of units there is nothing to choose a payer from');

    // ---------- 50 projects, 500 chats: the same queries as for a few ----------
    ChatList::sidebar();
    [$few] = $measure(static fn() => ChatList::sidebar());
    [$fewSearch] = $measure(static fn() => ChatList::search('чат'));
    [$fewPage] = $measure(static fn() => ChatList::ofProject($p));
    [$fewArchive] = $measure(static fn() => Projects::list('archived'));
    [$fewTrash] = $measure(static fn() => Projects::list('deleted'));
    $rows = $messages = [];
    $many = [];
    for ($i = 1; $i <= 50; $i++) {
        $many[] = Projects::create(['name' => "Проект $i"])['id'];
    }
    foreach ($many as $i => $project) {
        for ($n = 1; $n <= 9; $n++) {
            $rows[] = [$author, $site, $project, 'codex', "Чат $n проекта $i", $clock - $n * 60 - $i];
        }
    }
    $personal = Projects::personal($site, $author);
    for ($i = 1; $i <= 50; $i++) {
        $rows[] = [$author, $site, $personal, 'codex', "Отдельный чат $i", $clock - $i];
    }
    $db->createCommand()->batchInsert(ChatApi::CHAT, ['owner_id', 'site_id', 'ai_project_id', 'engine', 'title', 'updated_at'], $rows)->execute();
    foreach (array_slice($many, 40) as $i => $project) {
        $i < 5 ? Projects::archive($project) : Projects::delete($project, 'Проект ' . ($i + 41));
    }
    foreach (['sidebar' => [$few, static fn() => ChatList::sidebar()], 'search' => [$fewSearch, static fn() => ChatList::search('чат')], 'page of a project' => [$fewPage, static fn() => ChatList::ofProject($many[0])],
        'archive' => [$fewArchive, static fn() => Projects::list('archived')], 'trash' => [$fewTrash, static fn() => Projects::list('deleted')]] as $what => [$before, $call]) {
        [$n, $time, $result] = $measure($call);
        printf("   %s: queries %d (a few projects — %d), %.0f ms, %d KB\n", $what, $n, $before, $time, strlen(json_encode($result)) / 1024);
        $ok($n <= $before + 1 && $n <= 12, "50 projects and 500 chats, $what: no query for each project or chat");
    }
    $list = ChatList::sidebar();
    $ok(count($list['projects']) === 41 && count($list['recent']) === ChatList::RECENT && $list['recentMore'] && $list['closed'] === ['archived' => 6, 'deleted' => 5], 'the column: active projects, the latest chats without a project and that there are more');
    $ok(!ChatList::sidebar(80)['recentMore'] && count(ChatList::sidebar(80)['recent']) >= 50, 'the rest on request');
    $result = ChatList::search('Чат');
    $ok(count($result['chats']) === ChatList::FOUND && $result['more'], 'the search gives the first fifty and says there are more');
    $big = Projects::create(['name' => 'Большой'])['id'];
    $db->createCommand()->batchInsert(ChatApi::CHAT, ['owner_id', 'site_id', 'ai_project_id', 'engine', 'title', 'updated_at'],
        array_map(static fn($n) => [$author, $site, $big, 'codex', "Чат $n", $clock - $n], range(1, 120)))->execute();
    $ids = [];
    for ($offset = 0; ; $offset += ChatList::PAGE) {
        $page = ChatList::ofProject($big, $offset);
        array_push($ids, ...array_column($page['chats'], 'id'));
        if (!$page['more']) {
            break;
        }
    }
    $ok(count($ids) === 120 && count(array_unique($ids)) === 120 && $page['total'] === 120, 'a hundred and twenty chats by pages: each once');
    $auth->revoke($auth->getPermission(AiAccess::PERMISSION), $author);
    $auth->invalidateCache();
    $as($author);
    $ok(array_map($code, [static fn() => ChatList::sidebar(), static fn() => ChatList::search('чат'), static fn() => ChatList::ofProject($p), static fn() => ChatApi::blank(), static fn() => ChatApi::pin($mine[0], true), static fn() => Projects::visible()])
        === array_fill(0, 6, 403), 'without the SkeekS AI right — none of it');
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
    $auth->invalidateCache();
}
if ($exit === 0) {
    echo "OK: $checks checks — the lists of the window: the column, the search, the page of a project, the archive and the trash; who sees what; 50 projects and 500 chats.\n";
}
exit($exit);
