<?php
/**
 * Targets of projects and runs (platform-plan crm/ai-quick-sites.md, step З7-1), in process on the local stand: the site of a
 * project — who may see, give and take it, one project of a site, creation at once with the site; the key of the site — asked
 * for at the hand-over, encrypted, reused by a repeat, withdrawn whatever way the run ends, a platform that does not answer;
 * the body of POST /runs; a confirmed action bound to its site. The executor and the platform are test doubles; everything is
 * written in one transaction that is rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/targets-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\ProjectTargets;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\RunCredentials;
use skeeks\cms\ai\service\RunTargets;
use skeeks\cms\ai\service\TargetKind;
use skeeks\cms\job\models\CmsJobRun;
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
$as = static function (int $user): void {
    Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne($user));
};
$as(1);
if (!AiAccess::configured() || !in_array('codex', ChatApi::engines(1), true)) {
    throw new RuntimeException('User 1 needs SkeekS AI with the codex engine on this stand (params cmsAi, rbac/init).');
}
require_once __DIR__ . '/support/site-kind.php';
Yii::$app->params['cmsAiTargets'] = ['kinds' => ['quick_site' => ['class' => TestSiteTarget::class], 'gone_kind' => false]];

// ---------- a fake executor that keeps what it is given ----------
$dir = sys_get_temp_dir() . '/skeeks-ai-targets-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
file_put_contents("$dir/router.php", <<<'PHP'
<?php
$dir = getenv('FAKE_DIR');
$mode = (string)@file_get_contents("$dir/mode");
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['state' => 'unknown']); return true; }
file_put_contents("$dir/log.jsonl", json_encode(['bearer' => substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', 7), 'body' => json_decode((string)file_get_contents('php://input'), true)]) . "\n", FILE_APPEND);
http_response_code($mode === 'busy' ? 429 : 202);
echo '{"accepted":true}';
return true;
PHP);
$port = 18796;
$server = proc_open(['php', '-S', "127.0.0.1:$port", "$dir/router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_DIR' => $dir, 'PATH' => getenv('PATH')]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$params = &Yii::$app->params['cmsAi'];
$params['executorUrl'] = "http://127.0.0.1:$port";
$params['runTiming'] = ['observeSeconds' => 3600];
$params['limits'] = [];
$params['units'] = ['enabled' => false];
// Operations on folders (the trash of a project) are not the subject here.
ExecutorClient::$transport = static function (string $method, string $path): array {
    $data = str_ends_with($path, '/trash') && $method === 'POST' ? ['state' => 'trashed', 'trash' => ['id' => '1-' . time() . '000', 'trashedAt' => time() * 1000, 'purgeAt' => (time() + 86400) * 1000, 'chats' => [], 'bytes' => 0]]
        : (str_starts_with($path, '/trash') ? ['items' => []] : ['state' => 'moved']);
    return [200, ['content-type' => 'application/json'], json_encode($data)];
};
$log = static fn(): array => is_file("$dir/log.jsonl") ? array_map(static fn($l) => json_decode($l, true), file("$dir/log.jsonl", FILE_IGNORE_NEW_LINES)) : [];
$mode = static fn(string $m) => file_put_contents("$dir/mode", $m);

$db = Yii::$app->db;
$auth = Yii::$app->authManager;
$transaction = $db->beginTransaction();
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$text = '';
$code = static function (callable $call) use (&$text): int {
    try {
        $call();
    } catch (yii\web\HttpException $e) {
        $text = $e->getMessage();
        return $e->statusCode;
    }
    return 200;
};
$run = static fn(int $id): array => ChatApi::findRun($id);
$keys = static fn(int $run): array => (new Query())->from(RunTargets::TABLE)->where(['run_id' => $run])->orderBy('id')->all();
$perform = static function (int $job) use ($db): string {
    $db->createCommand()->update('{{%cms_job_run}}', ['available_at' => time() - 1], ['id' => $job])->execute();
    return (string)Yii::$app->jobRunner->execute($job);
};
$execute = static fn(int $id): string => $perform((int)$run($id)['job_run_id']);
/** Jobs that withdraw the keys of a run, the latest first. */
$revokeJobs = static fn(int $id): array => array_values(array_filter(CmsJobRun::find()->where(['job_type' => RunTargets::JOB_TYPE])->orderBy(['id' => SORT_DESC])->limit(50)->all(), static fn($j) => (int)($j->getPayload()['run'] ?? 0) === $id));
$bridge = static function (string $op, int $id, array $fields = []) use ($run): array {
    $r = $run($id);
    ChatApi::lock((int)$r['chat_id']);
    return RunBridge::handle($op, (new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->one(), $fields + ['run' => $id, 'lease' => $r['lease']]);
};
$send = static fn(array $data): int => (int)ChatApi::send($data + ['message' => 'Поправь сайт', 'clientKey' => 'targets-' . bin2hex(random_bytes(8)), 'engine' => 'codex'], [])['id'];
$last = static fn(int $id): string => (string)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $run($id)['chat_id'], 'role' => 'assistant'])->orderBy(['id' => SORT_DESC])->select('text')->scalar();
$finish = static function (int $id, array $answer = []) use ($bridge): array {
    $bridge('agentStart', $id);
    return $bridge('agentFinish', $id, $answer + ['text' => 'Ответ.']);
};
$exit = 0;
try {
    // People: 1 — an administrator; `with` — a member with the right to the site, `without` — a member without it, a stranger with it.
    $people = [];
    foreach ((new Query())->from('{{%cms_user}}')->where(['is_active' => 1])->andWhere(['>', 'id', 1])->select('id')->orderBy('id')->limit(500)->column() as $id) {
        if (!$auth->checkAccess((int)$id, AiAccess::PERMISSION) && count($people) < 3) {
            $people[] = (int)$id;
        }
    }
    [$with, $without, $stranger] = $people;
    foreach ($people as $id) {
        foreach ([AiAccess::PERMISSION, AiAccess::enginePermission('codex')] as $name) {
            $auth->getAssignment($name, $id) || $auth->assign($auth->getPermission($name), $id);
        }
        $db->createCommand()->update('{{%cms_user}}', ['last_name' => 'Работников', 'first_name' => 'Номер' . $id], ['id' => $id])->execute();
    }
    $auth->invalidateCache();
    $site = static fn(string $code, array $more = []): array => $more + ['code' => $code, 'name' => 'Сайт ' . $code, 'url' => 'https://' . $code . '.example', 'address' => 'https://' . $code . '.sites.example', 'users' => [1, $with, $stranger]];
    $sites = &TestSiteTarget::$sites;
    $sites = [1 => $site('rosa'), 2 => $site('mak'), 3 => $site('new', ['state' => 'closed', 'status' => 'Создаётся', 'reason' => 'Сайт ещё создаётся.']), 4 => $site('spare')];

    // ---------- the target of a project ----------
    $p = Projects::create(['name' => 'Роза', 'members' => [$with, $without]])['id'];
    $ok(Projects::get($p)['target'] === null && ProjectTargets::get($p) === null, 'a project without a site');
    $view = ProjectTargets::set($p, 'quick_site:1');
    $ok($view === ['closed' => null, 'canRemove' => true, 'kind' => 'quick_site', 'title' => 'Быстрый сайт', 'record' => 1, 'name' => 'Сайт rosa', 'url' => 'https://rosa.example', 'card' => null, 'status' => 'Работает']
        && Projects::get($p)['target'] === $view && ProjectTargets::set($p, 'quick_site:1') === $view && ProjectTargets::projectOf('quick_site:1') === $p, 'the site is given, the same one again changes nothing');
    $ok(!str_contains(json_encode($view), 'sites.example'), 'the technical address does not go to the window');
    $ok($code(fn() => ProjectTargets::set($p, 'quick_site:2')) === 409 && str_contains($text, 'уже есть сайт'), 'a second site for a project: refused');
    foreach (['quick_site:99' => 404, 'other:1' => 404, 'quick_site' => 400, 'quick_site:0' => 400, "quick_site:1' OR 1" => 400] as $record => $expected) {
        $ok($code(fn() => ProjectTargets::set($p, $record)) === $expected, "a record «{$record}»: $expected");
    }
    $as($without);
    $ok(ProjectTargets::get($p) === ['closed' => ProjectTargets::NO_RIGHT, 'canRemove' => false], 'a member without the right to the site: closed, nothing of the site');
    $ok($code(fn() => ProjectTargets::remove($p)) === 403 && $code(fn() => Projects::create(['name' => 'x', 'target' => 'quick_site:2'])) === 404, 'he neither takes it away nor makes a project for a site closed to him');
    $as($stranger);
    $ok($code(fn() => ProjectTargets::get($p)) === 404 && $code(fn() => ProjectTargets::set($p, 'quick_site:4')) === 404 && $code(fn() => ProjectTargets::remove($p)) === 404, 'the right to the site gives nothing in a project he is not in');
    $own = Projects::create(['name' => 'Своя'])['id'];
    $ok($code(fn() => ProjectTargets::set($own, 'quick_site:1')) === 409 && str_contains($text, 'другой проект') && !str_contains($text, 'Роза'), 'one working project of a site; the name of a closed project is not told');
    $ok($code(fn() => Projects::create(['name' => 'Вторая', 'target' => 'quick_site:1'])) === 409 && str_contains($text, 'его ведёт'), 'a project for a site that has one: who leads it');
    $as($with);
    $ok(Projects::create(['name' => 'Вторая', 'target' => 'quick_site:1', 'key' => str_repeat('k', 16)])['id'] === $p, 'a member of it gets that very project');
    $as(1);
    $key = ['name' => 'Мак', 'target' => 'quick_site:2', 'key' => str_repeat('m', 20)];
    $mak = Projects::create($key);
    $ok($mak['target']['record'] === 2 && Projects::create($key)['id'] === $mak['id'] && Projects::create(['key' => str_repeat('n', 20)] + $key)['id'] === $mak['id']
        && (int)(new Query())->from(Projects::TABLE)->where(['name' => 'Мак'])->count() === 1, 'created at once with its site; a repeat and another window give the same project');
    Projects::delete($mak['id'], 'Мак');
    $again = Projects::create(['name' => 'Мак снова', 'target' => 'quick_site:2']);
    $ok($again['id'] !== $mak['id'] && ProjectTargets::projectOf('quick_site:2') === $again['id'] && Projects::restore($mak['id'])['target'] === null, 'a project in the trash gives the site up; brought back, it has none');
    $sites[2]['state'] = 'broken';
    $ok(str_contains((string)ProjectTargets::get($again['id'])['closed'], 'узнать не удалось') && Projects::get($again['id'])['id'] === $again['id'], 'a kind that breaks: the site is closed, the project opens');
    Yii::$app->params['cmsAiTargets']['kinds']['quick_site'] = false;
    $ok(ProjectTargets::get($p)['closed'] === ProjectTargets::NO_RIGHT, 'the package of the sites taken off: closed');
    Yii::$app->params['cmsAiTargets']['kinds']['quick_site'] = ['class' => TestSiteTarget::class];
    unset($sites[2]);
    ProjectTargets::remove($again['id']);
    $ok(ProjectTargets::get($again['id']) === null, 'a site deleted in the CRM: an administrator takes it off');
    $draft = Projects::create(['name' => 'Новый', 'target' => 'quick_site:3']);
    $ok($draft['target']['closed'] === 'Сайт ещё создаётся.' && $draft['target']['status'] === 'Создаётся', 'a site being made: the project is there, the site is closed with the reason');
    Projects::archive($p);
    $ok($code(fn() => ProjectTargets::remove($p)) === 409 && ProjectTargets::projectOf('quick_site:1') === $p, 'an archived project keeps its site and does not change');
    Projects::unarchive($p);

    // ---------- the key of the site at the hand-over ----------
    $one = $send(['project' => $p]);
    $ok($keys($one) === [] && !TestSiteTarget::$calls, 'a message asks the site for nothing');
    $execute($one);
    [$row] = $keys($one);
    $post = $log()[0];
    [$crmTarget, $siteTarget] = $post['body']['targets'];
    $siteKey = TestSiteTarget::$keys[$row['ref']][1];
    $ok($post['body']['version'] === 2 && $crmTarget['kind'] === 'crm' && $siteTarget === ['kind' => 'site', 'url' => 'https://rosa.sites.example', 'key' => $siteKey], 'the executor gets the CRM and the site, each with its key');
    $ok(count(array_unique([$post['bearer'], $crmTarget['key'], $siteKey, AiAccess::bridgeKey()])) === 4 && hash('sha256', $post['bearer']) === $run($one)['link_hash'], 'four different keys; the link key is kept as a hash only');
    $ok($row['state'] === 'issued' && $row['credential'] !== null && !str_contains(serialize($row), $siteKey) && RunCredentials::decrypt($row['credential']) === $siteKey, 'the key of the site is kept encrypted');
    $ok(TestSiteTarget::$calls[0][3] === 3600 + 900 && (int)$row['expires_at'] - time() <= 4500, 'it lives for the time of the run and a reserve');
    $start = $bridge('agentStart', $one);
    $ok($start['site'] === ['name' => 'Сайт rosa', 'url' => 'https://rosa.example'], 'the assistant is told the name and the address for people');
    $db->createCommand()->update(ChatApi::RUN, ['contact_at' => time() - 200], ['id' => $one])->execute();
    $execute($one);
    $second = $log()[1];
    $ok(count($keys($one)) === 1 && $second['body']['targets'][1]['key'] === $siteKey && $second['bearer'] !== $post['bearer'] && RunCredentials::linkedRun($post['bearer']) === null, 'a repeated hand-over: the same key of the site, a new link key, the former one opens nothing');
    $all = serialize([(new Query())->from(ChatApi::EVENT)->where(["run_id" => $one])->all(), $run($one), json_encode([$start, ChatApi::chat((int)$run($one)["chat_id"])])]);
    $ok(!str_contains($all, $siteKey) && !str_contains($all, $second['bearer']) && !str_contains($all, $crmTarget['key']), 'no key in the progress, the run, the answer of the bridge or the window');

    // ---------- an action on the site ----------
    $pending = ['id' => 'act-1', 'tool' => 'cms_tree_update', 'args' => ['id' => 2], 'target' => 'site', 'site' => 'https://rosa.sites.example', 'blob' => ['key' => 'x']];
    $bridge('agentFinish', $one, ['text' => 'Предлагаю.', 'pending' => $pending]);
    $chat = (int)$run($one)['chat_id'];
    $shown = ChatApi::chat($chat)['pending'];
    $kept = json_decode((new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->select('pending')->scalar(), true);
    $ok($shown === ['id' => 'act-1', 'tool' => 'cms_tree_update', 'args' => ['id' => 2], 'target' => ['kind' => 'site', 'name' => 'Сайт rosa']] && $kept['target'] === ['kind' => 'site', 'record' => 'quick_site:1', 'url' => 'https://rosa.sites.example', 'name' => 'Сайт rosa'],
        'an action remembers its site; the window gets the name');
    $ok($keys($one)[0]['state'] === 'revoking' && count($revokeJobs($one)) === 1 && isset(TestSiteTarget::$keys[$row['ref']]), 'the run is over: the key is marked, the site is asked by a job, not by the bridge');
    $perform((int)$revokeJobs($one)[0]->id);
    $ok($keys($one)[0]['state'] === 'revoked' && $keys($one)[0]['credential'] === null && !isset(TestSiteTarget::$keys[$row['ref']]), 'the job withdraws it and drops the key');
    ProjectTargets::remove($p);
    $ok($code(fn() => ChatApi::confirm($chat, 'act-1')) === 409 && $text === RunTargets::TAKEN_AWAY, 'confirmed after the site was taken away: refused, nothing is queued');
    ProjectTargets::set($p, 'quick_site:4');
    $ok($code(fn() => ChatApi::confirm($chat, 'act-1')) === 409 && $text === RunTargets::CHANGED, 'after the site was changed: refused');
    ProjectTargets::remove($p);
    ProjectTargets::set($p, 'quick_site:1');
    $sites[1]['state'] = 'closed';
    $sites[1]['reason'] = 'Сайт отключён за неуплату.';
    $ok($code(fn() => ChatApi::confirm($chat, 'act-1')) === 409 && str_starts_with($text, 'Сайт отключён за неуплату.'), 'after it was switched off: refused with the reason');
    $sites[1]['state'] = 'ready';
    $sites[1]['address'] = 'https://other.sites.example';
    $ok($code(fn() => ChatApi::confirm($chat, 'act-1')) === 409 && $text === RunTargets::CHANGED, 'the same site at another address: refused');
    $sites[1]['address'] = 'https://rosa.sites.example';
    $two = (int)ChatApi::confirm($chat, 'act-1')['id'];
    $execute($two);
    $start = $bridge('agentStart', $two);
    $ok($start['confirmed']['target']['url'] === 'https://rosa.sites.example' && $start['confirmed']['blob'] === ['key' => 'x'] && count($keys($two)) === 1, 'in its place again: the action goes to a new run with a key of its own');
    $sites[1]['state'] = 'closed';
    $claim = $bridge('agentClaimWrite', $two);
    $ok($claim['claimed'] === false && str_contains($claim['refused'], 'неуплату') && empty(json_decode($run($two)['state'], true)['claimed']), 'the last look before the write: closed meanwhile — not claimed');
    $sites[1]['state'] = 'ready';
    $ok(!empty($bridge('agentClaimWrite', $two)['claimed']) && $bridge('agentClaimWrite', $two) === ['claimed' => false], 'open — claimed once');
    $bridge('agentFinish', $two, ['text' => 'Сделано.', 'record' => ['target' => 'site', 'tool' => 'cms_tree_update', 'path' => '/about', 'id' => 2]]);
    $ok(str_ends_with($last($two), '[Открыть страницу сайта](https://rosa.example/about)'), 'a link to the page on the address for people');
    foreach (['//evil.example/x', 'https://evil.example', '/a)(b', "/a\nb", 5] as $path) {
        $bad = $send(['chatId' => $chat]);
        $execute($bad);
        $finish($bad, ['record' => ['target' => 'site', 'path' => $path]]);
        $ok($last($bad) === 'Ответ.', 'a wrong path of the page gives no link: ' . json_encode($path));
    }
    // Sites confirmed for a run that lost its site between the button and the hand-over.
    $three = $send(['chatId' => $chat]);
    $execute($three);
    $finish($three, ['pending' => ['id' => 'act-3'] + $pending]);
    $four = (int)ChatApi::confirm($chat, 'act-3')['id'];
    ProjectTargets::remove($p);
    $posts = count($log());
    $execute($four);
    $ok($run($four)['status'] === 'failed' && $last($four) === RunTargets::TAKEN_AWAY && count($log()) === $posts, 'the site taken away between the button and the hand-over: closed with the reason, the executor gets nothing');
    ProjectTargets::set($p, 'quick_site:1');

    // ---------- the site goes away in the middle ----------
    $five = $send(['chatId' => $chat]);
    $execute($five);
    ProjectTargets::remove($p);
    $ok($keys($five)[0]['state'] === 'revoking' && count($revokeJobs($five)) === 1, 'taken away while a run is going: its key is withdrawn at once');
    $finish($five, ['pending' => ['id' => 'act-5'] + $pending]);
    $ok($run($five)['status'] === 'succeeded' && ChatApi::chat($chat)['pending'] === null && str_contains($last($five), 'Действие на сайте не предложено'), 'the answer is saved, an action for the lost site is not offered');
    ProjectTargets::set($p, 'quick_site:1');

    // ---------- who has no site ----------
    $as($without);
    $six = $send(['project' => $p]);
    $execute($six);
    $body = $log()[count($log()) - 1]['body'];
    $ok(array_column($body['targets'], 'kind') === ['crm'] && $keys($six) === [] && $bridge('agentStart', $six)['site'] === ['closed' => ProjectTargets::NO_RIGHT]
        && in_array('Сайт проекта закрыт: ' . ProjectTargets::NO_RIGHT, (new Query())->from(ChatApi::EVENT)->where(['run_id' => $six])->select('text')->column(), true), 'a member without the right: the run goes on without the site, the reason is in the progress');
    $finish($six);
    $as(1);
    $loose = $send([]);
    $execute($loose);
    $ok(array_column($log()[count($log()) - 1]['body']['targets'], 'kind') === ['crm'] && $bridge('agentStart', $loose)['site'] === null && $keys($loose) === [], 'a chat without a project: as before');
    $finish($loose);
    $nothing = $send([]);
    $db->createCommand()->update(ChatApi::RUN, ['credential' => null], ['id' => $nothing])->execute();
    $execute($nothing);
    $ok($log()[count($log()) - 1]['body']['targets'] === [] && $run($nothing)['lease'] !== null, 'a run without a CRM token: an empty list of targets');
    $finish($nothing);

    // ---------- a site that does not answer, refuses, answers too late ----------
    TestSiteTarget::$issue = 'late';
    $seven = $send(['chatId' => $chat]);
    $posts = count($log());
    $execute($seven);
    $first = $keys($seven)[0];
    $ok($run($seven)['status'] === 'queued' && $run($seven)['lease'] === null && count($log()) === $posts && $first['state'] === 'revoking' && !str_contains((string)$first['error'], 'Bearer'), 'the answer with the key is lost: the run waits, the key is withdrawn by our name for it');
    $perform((int)$revokeJobs($seven)[0]->id);
    $ok(!isset(TestSiteTarget::$keys[$first['ref']]) && $keys($seven)[0]['state'] === 'revoking', 'withdrawn, and once more later: the request could still be on its way');
    $db->createCommand()->update(RunTargets::TABLE, ['created_at' => time() - 300], ['id' => $first['id']])->execute();
    $perform((int)$revokeJobs($seven)[0]->id);
    $ok($keys($seven)[0]['state'] === 'revoked', 'the second time is the last');
    TestSiteTarget::$issue = 'silent';
    $execute($seven);
    $ok(in_array($run($seven)['status'], ChatApi::ACTIVE, true), 'the second try');
    $execute($seven);
    $ok($run($seven)['status'] === 'failed' && str_contains($last($seven), 'не отвечает, поручение остановлено') && count($keys($seven)) === RunTargets::ATTEMPTS && count($log()) === $posts, 'after ' . RunTargets::ATTEMPTS . ' tries: «' . $last($seven) . '», no endless repeats');
    TestSiteTarget::$issue = 'silent';
    $eight = $send(['chatId' => $chat]);
    $execute($eight);
    TestSiteTarget::$issue = 'ok';
    $execute($eight);
    $ok($run($eight)['lease'] !== null && array_column($keys($eight), 'state') === ['revoking', 'issued'], 'the site is back at the second try: the run goes');
    $finish($eight);
    TestSiteTarget::$issue = 'closed';
    $nine = $send(['chatId' => $chat]);
    $execute($nine);
    $ok(array_column($log()[count($log()) - 1]['body']['targets'], 'kind') === ['crm'] && $bridge('agentStart', $nine)['site'] === ['closed' => 'Сайт отключён за неуплату.'], 'the platform itself refuses: the run goes on without the site');
    $finish($nine);
    TestSiteTarget::$issue = 'ok';

    // ---------- a busy executor and a stop: no second key, none left ----------
    $mode('busy');
    $ten = $send(['chatId' => $chat]);
    $execute($ten);
    $execute($ten);
    $ok(count($keys($ten)) === 1 && $run($ten)['lease'] === null, 'a busy executor asked twice: one key');
    ChatApi::cancel($chat, $ten);
    $ok($run($ten)['status'] === 'canceled' && $keys($ten)[0]['state'] === 'revoking' && count($revokeJobs($ten)) === 1, 'stopped before it began: the key is withdrawn');
    $mode('accept');
    $eleven = $send(['chatId' => $chat]);
    TestSiteTarget::$during = static function () use ($chat, $eleven): void {
        ChatApi::cancel($chat, $eleven);
        RunTargets::revoke($eleven);
    };
    $posts = count($log());
    $execute($eleven);
    TestSiteTarget::$during = null;
    $row = $keys($eleven)[0];
    $ok($run($eleven)['status'] === 'canceled' && count($log()) === $posts && isset(TestSiteTarget::$keys[$row['ref']]) && $row['state'] === 'revoking' && $row['credential'] === null, 'stopped while the site was making the key: not handed over, the late key is withdrawn too');
    RunTargets::revoke($eleven);
    $ok($keys($eleven)[0]['state'] === 'revoked' && !isset(TestSiteTarget::$keys[$row['ref']]), 'and is gone');

    $params['runTiming']['slowSeconds'] = 0;
    $slow = $send(['chatId' => $chat]);
    TestSiteTarget::$during = static fn() => sleep(1);
    $posts = count($log());
    $execute($slow);
    $ok(count($log()) === $posts && $run($slow)['lease'] === null && $keys($slow)[0]['state'] === 'issued' && CmsJobRun::findOne((int)$run($slow)['job_run_id'])->status === 'queued', 'a slow site: the key is kept, the hand-over is left to the next pass of the job');
    TestSiteTarget::$during = null;
    $execute($slow);
    $ok(count($log()) === $posts + 1 && count($keys($slow)) === 1, 'the next pass hands over with the same key');
    $finish($slow);
    unset($params['runTiming']['slowSeconds']);

    // ---------- the withdrawal is not answered ----------
    $twelve = $send(['chatId' => $chat]);
    $execute($twelve);
    $finish($twelve);
    TestSiteTarget::$revoke = 'silent';
    $job = (int)$revokeJobs($twelve)[0]->id;
    $perform($job);
    $perform($job);
    $row = $keys($twelve)[0];
    $wait = CmsJobRun::findOne($job)->available_at - time();
    $ok($row['state'] === 'revoking' && (int)$row['attempts'] === 2 && $wait > 20 && $wait <= 30 && CmsJobRun::findOne($job)->status === 'queued', 'the site is silent: asked again after a growing pause (' . $wait . ' s)');
    $db->createCommand()->update(RunTargets::TABLE, ['expires_at' => time() - 100], ['id' => $row['id']])->execute();
    $perform($job);
    $ok($keys($twelve)[0]['state'] === 'expired' && $keys($twelve)[0]['credential'] === null && CmsJobRun::findOne($job)->status === 'succeeded', 'the time of the key is over: the end of the repeats');
    TestSiteTarget::$revoke = 'ok';
    $db->createCommand()->update(RunTargets::TABLE, ['state' => 'issued', 'expires_at' => time() + 600], ['id' => $row['id']])->execute();
    $jobs = count($revokeJobs($twelve));
    $ok(RunTargets::sweep() === 1 && count($revokeJobs($twelve)) === $jobs + 1 && $keys($twelve)[0]['state'] === 'revoking', 'a key left by a lost job is found by the daily check');
    RunTargets::revoke($twelve);

    // ---------- the member leaves, the chat goes ----------
    $as($with);
    $gone = $send(['project' => $p]);
    $execute($gone);
    $as(1);
    Projects::removeMember($p, $with);
    $db->createCommand()->update(ChatApi::RUN, ['contact_at' => time() - 1], ['id' => $gone])->execute();
    $execute($gone);
    $ok($run($gone)['status'] === 'failed' && $keys($gone)[0]['state'] === 'revoking', 'a member removed during a run: the run is closed, the key is withdrawn');
    ChatApi::delete($chat);
    $ok((int)(new Query())->from(RunTargets::TABLE)->where(['state' => ['issuing', 'issued']])->count() === 0 && $keys($twelve) !== [], 'a chat deleted: the rows of its keys stay until they are withdrawn');
    foreach ((new Query())->from(RunTargets::TABLE)->where(['state' => 'revoking'])->select('run_id')->distinct()->column() as $left) {
        $db->createCommand()->update(RunTargets::TABLE, ['created_at' => time() - 300], ['run_id' => $left])->execute();
        RunTargets::revoke((int)$left);
    }
    $ok(TestSiteTarget::$keys === [] && (int)(new Query())->from(RunTargets::TABLE)->where(['not', ['credential' => null]])->count() === 0, 'at the end: not one living key at the platform, not one kept here');
    echo "OK: $checks checks — the site of a project, its key for a run, an action bound to its site, a silent platform, withdrawal.\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n" . substr($error->getTraceAsString(), 0, 1200) . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob("$dir/*") ?: []);
    @rmdir($dir);
}
exit($exit);
