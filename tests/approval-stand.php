<?php
/**
 * Modes of confirmation (platform-plan crm/ai-approval.md, step З8-1), in process on the local stand: who may switch «Подтверждать
 * за меня» on and when it goes off by itself, a run without the CRM, what its executor is told and what never reaches it, the
 * decision on every change of the site, the journal, a change nobody reported, former states in the store. The executor and the
 * platform are test doubles; everything is written in one transaction that is rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/approval-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\Approval;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\ProjectTargets;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunActions;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\RunCredentials;
use skeeks\cms\ai\service\RunTargets;
use skeeks\cms\ai\service\StorageSync;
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
$dir = sys_get_temp_dir() . '/skeeks-ai-approval-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
file_put_contents("$dir/router.php", <<<'PHP'
<?php
$dir = getenv('FAKE_DIR');
$mode = (string)@file_get_contents("$dir/mode");
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['state' => 'unknown']); return true; }
file_put_contents("$dir/log.jsonl", json_encode(['bearer' => substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', 7), 'body' => json_decode((string)file_get_contents('php://input'), true)]) . "\n", FILE_APPEND);
if ($mode === 'old') { http_response_code(400); echo json_encode(['error' => 'Неподдерживаемая версия договора: 3']); return true; }
http_response_code(202);
echo '{"accepted":true}';
return true;
PHP);
$port = 18797;
$server = proc_open(['php', '-S', "127.0.0.1:$port", "$dir/router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_DIR' => $dir, 'PATH' => getenv('PATH')]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$params = &Yii::$app->params['cmsAi'];
$params['executorUrl'] = "http://127.0.0.1:$port";
$params['runTiming'] = ['observeSeconds' => 3600];
$params['limits'] = [];
$params['units'] = ['enabled' => false];
$params['siteApproval'] = true;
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
$send = static fn(array $data): int => (int)ChatApi::send($data + ['message' => 'Поправь сайт', 'clientKey' => 'approval-' . bin2hex(random_bytes(8)), 'engine' => 'codex'], [])['id'];
$last = static fn(int $id): string => (string)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $run($id)['chat_id'], 'role' => 'assistant'])->orderBy(['id' => SORT_DESC])->select('text')->scalar();
$finish = static function (int $id, array $answer = []) use ($bridge): array {
    $bridge('agentStart', $id);
    return $bridge('agentFinish', $id, $answer + ['text' => 'Ответ.']);
};
$exit = 0;
/** The bridge as the executor calls it: over the controller, with the link key of the latest hand-over. */
$store = static function (string $op, int $id, array $fields = []) use ($run, $log): array {
    $r = $run($id);
    $request = Yii::$app->request;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $link = array_values(array_filter($log(), static fn($l) => $l['body']['run'] === $id));
    $request->headers->set('X-Skeeks-AI-Bridge', AiAccess::bridgeKey());
    $request->headers->set('Authorization', 'Bearer ' . end($link)['bearer']);
    $request->setRawBody(json_encode($fields + ['op' => $op, 'id' => (int)$r['chat_id'], 'run' => $id, 'lease' => $r['lease']]));
    $answer = (new skeeks\cms\ai\ChatStoreController('ai-chat-store', Yii::$app))->actionIndex();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    return json_decode(json_encode($answer), true);
};
$row = static fn(int $chat): array => (new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->one();
$events = static fn(int $id): string => implode(' | ', (new Query())->from(ChatApi::EVENT)->where(['run_id' => $id])->select('text')->orderBy('id')->column());
$sha = static fn(string $seed): string => hash('sha256', $seed);
$n = 0;
$act = static function (int $id, array $more = []) use ($bridge, &$n, $run, $row): array {
    $project = (int)$row((int)$run($id)['chat_id'])['ai_project_id'];
    return $bridge('agentAct', $id, $more + ['ref' => $ref = 'act-' . str_pad((string)++$n, 16, '0', STR_PAD_LEFT), 'tool' => 'cms_tree_update', 'args' => ['id' => 2, 'attributes' => ['description_full' => 'x']],
        'now' => ['id' => 2, 'name' => 'О нас'], 'beforeKey' => $project . '/' . hash('sha256', $ref), 'wanted' => ['description_full' => str_repeat('a', 32)]]) + ['ref' => $ref];
};
$acted = static fn(int $id, string $ref, string $state = 'done', array $more = []): array => $bridge('agentActed', $id, $more + ['ref' => $ref, 'state' => $state, 'object' => 2, 'path' => '/about', 'result' => ['description_full' => str_repeat('a', 32)]]);
$action = static fn(string $ref): array => (new Query())->from(RunActions::TABLE)->where(['ref' => $ref])->one() ?: [];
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

    // The kind of the checks: `risky` asks, `never` is refused, pages it makes are drafts, the rest is done.
    $seen = [];
    $judge = static function (array $action, array $context) use (&$seen): array {
        $seen = [$action, $context];
        $title = 'Раздел «' . ($action['now']['name'] ?? $action['args']['name'] ?? '') . '»';
        return match (true) {
            str_contains(json_encode($action['args']), 'risky') => ['decision' => 'ask', 'reason' => 'Меняется адрес страницы.', 'title' => $title, 'object' => 'tree'],
            str_contains(json_encode($action['args']), 'never') => ['decision' => 'no', 'reason' => 'Так не делают.'],
            $action['tool'] === 'cms_tree_create' => ['decision' => 'do', 'title' => 'Новый раздел «' . $action['args']['name'] . '»', 'object' => 'tree', 'patch' => ['publish' => false], 'notice' => 'Опубликуй отдельно.'],
            default => ['decision' => 'do', 'title' => $title . ': текст', 'object' => 'tree'],
        };
    };
    $company = (new Query())->from('{{%cms_company}}')->select(['id', 'name'])->orderBy(['id' => SORT_DESC])->one();
    $mark = 'МЕТКА-CRM-7391';
    $db->createCommand()->update('{{%cms_company}}', ['name' => 'Клиент ' . $mark], ['id' => $company['id']])->execute();
    $p = Projects::create(['name' => 'Роза', 'description' => 'Сайт цветочного магазина', 'members' => [$with, $without], 'target' => 'quick_site:1', 'links' => ['cms_company:' . $company['id']]])['id'];
    $bare = Projects::create(['name' => 'Без сайта'])['id'];
    $tokens = static fn(): int => (int)(new Query())->from('{{%cms_oauth_access_token}}')->count();

    // ---------- the choice ----------
    $params['siteApproval'] = false;
    $old = $send(['project' => $p, 'message' => 'Что с клиентом?']);
    $chat = (int)$run($old)['chat_id'];
    $ok(ChatApi::blank($p)['approval'] === null && ChatApi::chat($chat)['approval'] === null && $code(fn() => Approval::set($chat, 'auto')) === 409 && $code(fn() => $send(['project' => $p, 'approval' => 'auto'])) === 409,
        'switched off for the installation (the default): nothing to choose, nothing can be switched on');
    $execute($old);
    $ok($log()[count($log()) - 1]['body']['version'] === 2, 'an ordinary run goes by contract 2');
    $params['siteApproval'] = true;
    $ok(ChatApi::blank($p)['approval'] === ['mode' => 'ask', 'site' => ['name' => 'Сайт rosa', 'url' => 'https://rosa.example'], 'closed' => null, 'refusal' => null] && ChatApi::blank($bare)['approval'] === null && ChatApi::blank()['approval'] === null,
        'the choice is there only in a project with a site; a new chat always asks');
    $ok(str_contains((string)ChatApi::chat($chat)['approval']['refusal'], 'выполняется поручение') && $code(fn() => Approval::set($chat, 'auto')) === 409, 'not while a run is going');
    $start = $store('agentStart', $old);
    $ok(str_contains(json_encode($start, JSON_UNESCAPED_UNICODE), $mark) && $start['approval'] === 'ask', 'an ordinary run is told the names of linked records');
    $bridge('agentFinish', $old, ['text' => 'Клиент ' . $mark . ', долг 5 000.', 'attachments' => [['key' => $p . '/' . $sha('report'), 'sha256' => $sha('report'), 'size' => 5, 'name' => 'Выгрузка.xlsx', 'kind' => 'file']],
        'pending' => ['id' => 'crm-1', 'tool' => 'cms_task_create', 'args' => ['name' => 'a']]]);
    $ok($code(fn() => Approval::set($chat, 'auto')) === 409 && str_contains($text, 'ждёт подтверждения'), 'not while an action waits for the button');
    ChatApi::reject($chat, 'crm-1');
    foreach (['', 'full', 'AUTO'] as $wrong) {
        $ok($code(fn() => Approval::set($chat, $wrong)) === 400, "no such mode: «{$wrong}»");
    }
    $as($with);
    $ok($code(fn() => Approval::set($chat, 'auto')) === 404 && $code(fn() => Approval::set($chat, 'ask')) === 404, 'a chat of another employee: not even by a member of the project');
    $as($without);
    $foreign = (int)$run($send(['project' => $p]))['chat_id'];
    ChatApi::cancel($foreign, (int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $foreign])->select('id')->scalar());
    $ok(ChatApi::chat($foreign)['approval'] === null && $code(fn() => Approval::set($foreign, 'auto')) === 409 && $code(fn() => $send(['project' => $p, 'approval' => 'auto'])) === 409 && !str_contains($text, 'rosa'), 'a member without the right to the site: no choice, the site is not named');
    $as(1);
    $ok($code(fn() => $send(['project' => $bare, 'approval' => 'auto'])) === 409 && (int)(new Query())->from(ChatApi::CHAT)->where(['ai_project_id' => $bare])->count() === 0, 'a project without a site: refused, no chat is made');
    $ok(Approval::set($chat, 'auto')['approval']['mode'] === 'auto' && $row($chat)['approval_record'] === 'quick_site:1' && ChatApi::chat($chat)['approval']['mode'] === 'auto' && Approval::set($chat, 'auto')['approval']['refusal'] === null, 'the owner switches it on; again — nothing changes');

    // ---------- a run without the CRM ----------
    $before = $tokens();
    TestSiteTarget::$judge = $judge;
    $one = $send(['chatId' => $chat, 'message' => 'Поправь страницу «О нас»']);
    $ok($run($one)['approval'] === 'auto' && $run($one)['credential'] === null && $tokens() === $before, 'the run keeps the mode; a key of the CRM is not made at all');
    $execute($one);
    $post = $log()[count($log()) - 1]['body'];
    $ok($post['version'] === 3 && $post['approval'] === 'auto' && array_column($post['targets'], 'kind') === ['site'], 'contract 3, the only target is the site');
    $start = $store('agentStart', $one);
    $ok($start['approval'] === 'auto' && $start['project'] === ['id' => $p, 'name' => 'Роза', 'description' => 'Сайт цветочного магазина', 'links' => []] && $start['record'] === null && !str_contains(json_encode($start, JSON_UNESCAPED_UNICODE), $mark), 'of the project only its name and description: no linked records');
    $get = $store('get', $one);
    $ok(!str_contains(json_encode($get, JSON_UNESCAPED_UNICODE), $mark) && array_column($get['history'], 'text') === ['Что с клиентом?', 'Поправь страницу «О нас»'] && $get['files'] === [] && !isset($get['title']) && !isset($get['pending']) && !isset($get['thread_id']),
        'the executor gets the words of the employee, not the answers of the ordinary mode, not their files');
    $file = (int)(new Query())->from(ChatApi::ATTACHMENT)->where(['store_key' => $p . '/' . $sha('report')])->select('id')->scalar();
    $ok($file > 0 && $code(fn() => $store('file', $one, ['fileId' => $file])) === 404, 'a file of an ordinary answer is not given by its number');
    $ok($store('bindEngine', $one, ['engine' => 'codex', 'session' => '00000000-0000-0000-0000-000000000001']) === ['ok' => true] && $row($chat)['thread_id'] === null && !(new Query())->from('{{%cms_ai_engine_session}}')->where(['chat_id' => $chat])->exists(), 'the session of this mode does not become the session of the chat');
    $ok($code(fn() => $store('previewTree', $one, ['treeId' => 1])) === 400, 'no pages of the CRM either');

    // ---------- every change is decided by the service ----------
    $a = $act($one);
    $kept = $action($a['ref']);
    $ok($a['decision'] === 'do' && $a['title'] === 'Раздел «О нас»: текст' && $kept['state'] === 'doing' && $kept['record'] === 'quick_site:1' && $kept['before_key'] === $p . '/' . $sha($a['ref']) && (int)$kept['object_id'] === 2 && (int)$kept['expires_at'] > time() + 29 * 86400,
        'an ordinary change: allowed, written to the journal with the key of the former state');
    $ok($seen[1] === ['url' => 'https://rosa.example', 'address' => 'https://rosa.sites.example', 'made' => []] && $seen[0]['now'] === ['id' => 2, 'name' => 'О нас'], 'the kind of the site judges by the record and the addresses');
    $second = $act($one);
    $ok($second['decision'] === 'no' && str_contains($second['reason'], 'ещё не закончено') && !$action($second['ref']), 'a second one at the same time is not given');
    $again = $bridge('agentAct', $one, ['ref' => $a['ref'], 'tool' => 'cms_tree_update', 'args' => ['id' => 2], 'beforeKey' => null]);
    $ok($again['decision'] === 'no' && $again['repeat'] === 'doing', 'the same one is never given twice');
    $acted($one, $a['ref']);
    $kept = $action($a['ref']);
    $ok($kept['state'] === 'done' && $kept['path'] === '/about' && $kept['result'] === json_encode(['description_full' => str_repeat('a', 32)]) && str_contains($events($one), 'Сделано на сайте: Раздел «О нас»: текст'), 'the result: state, path, fingerprints, a line of the progress');
    $ok($acted($one, $a['ref'], 'failed') === ['saved' => false] && $action($a['ref'])['state'] === 'done', 'the first result stays');
    $made = $act($one, ['tool' => 'cms_tree_create', 'args' => ['parent_id' => 1, 'name' => 'Акция', 'publish' => true], 'now' => null]);
    $ok($made['patch'] === ['publish' => false] && $made['notice'] === 'Опубликуй отдельно.', 'the kind puts the arguments right and says so');
    $acted($one, $made['ref'], 'done', ['object' => 77, 'path' => '/akciya']);
    $x = $act($one);
    $ok($seen[1]['made'] === ['tree:77'], 'the kind knows what was made in this chat');
    $acted($one, $x['ref'], 'failed', ['reason' => 'Поля: name — пусто']);
    $ok($action($x['ref'])['before_key'] === null && str_contains($events($one), 'Сайт не выполнил: Раздел «О нас»: текст. Поля: name — пусто'), 'refused by the site: nothing to go back to, the reason is told');
    $bad = $act($one, ['args' => ['id' => 2, 'x' => 'never']]);
    $ok($bad['decision'] === 'no' && $bad['reason'] === 'Так не делают.' && $action($bad['ref'])['state'] === 'refused', 'never: refused');
    TestSiteTarget::$judge = null;
    $ok($act($one)['decision'] === 'ask', 'a kind without a list always asks');
    TestSiteTarget::$judge = static fn() => throw new RuntimeException('broken');
    $ok($act($one)['decision'] === 'ask', 'a list that breaks asks');
    foreach ([[], ['decision' => 'yes'], ['decision' => true], ['decision' => 'DO']] as $say) {
        TestSiteTarget::$judge = static fn() => $say;
        $ok($act($one)['decision'] === 'ask', 'an unknown decision asks: ' . json_encode($say));
    }
    TestSiteTarget::$judge = $judge;
    foreach (['ref' => 'short', 'tool' => 'x y', 'args' => 'x', 'beforeKey' => $bare . '/' . $sha('x')] as $field => $value) {
        $ok($code(fn() => $act($one, [$field => $value])) === 400, "a wrong $field is refused");
    }
    $ok($code(fn() => $bridge('agentAct', $one, ['lease' => 'x'])) === 403, 'a former hand-over decides nothing');

    // ---------- what is looked at before every change ----------
    $sites[1]['state'] = 'closed';
    $sites[1]['reason'] = 'Сайт отключён за неуплату.';
    $ok(str_starts_with($act($one)['reason'], 'Сайт отключён за неуплату.'), 'the site switched off in the middle: no');
    $sites[1]['state'] = 'ready';
    $sites[1]['users'] = [$with];
    $ok($act($one)['decision'] === 'no', 'the right taken from the employee in the middle: no');
    $sites[1]['users'] = [1, $with, $stranger];
    $sites[1]['address'] = 'https://other.sites.example';
    $ok($act($one)['reason'] === RunTargets::CHANGED, 'the site at another address: no');
    $sites[1]['address'] = 'https://rosa.sites.example';
    $params['siteApproval'] = false;
    $ok($act($one)['decision'] === 'ask', 'switched off for the installation in the middle: asks');
    $params['siteApproval'] = true;
    $risky = $act($one, ['args' => ['id' => 2, 'attributes' => ['code' => 'risky']]]);
    $ok($risky['decision'] === 'ask' && $risky['reason'] === 'Меняется адрес страницы.' && $action($risky['ref'])['before_key'] === null && str_contains($events($one), 'Нужно ваше подтверждение: Раздел «О нас». Меняется адрес страницы.'), 'a risky one asks, with the reason');
    $bridge('agentFinish', $one, ['text' => 'Готово, жду подтверждения адреса.', 'pending' => ['id' => 'act-code', 'tool' => 'cms_tree_update', 'args' => ['id' => 2, 'attributes' => ['code' => 'risky']], 'target' => 'site', 'reason' => $risky['reason']]]);
    $shown = ChatApi::chat($chat);
    $ok($shown['pending']['reason'] === 'Меняется адрес страницы.' && $shown['pending']['target']['kind'] === 'site' && $shown['approval']['mode'] === 'auto', 'it is an ordinary confirmation in the chat');
    $list = ((array)$shown['actions'])[(int)$run($one)['message_id']];
    $ok($list === [['title' => 'Раздел «О нас»: текст', 'state' => 'done', 'url' => 'https://rosa.example/about'], ['title' => 'Новый раздел «Акция»', 'state' => 'done', 'url' => 'https://rosa.example/akciya']], 'under the answer: what was done, with links; what was not done is not there');

    // ---------- the button ----------
    $two = (int)ChatApi::confirm($chat, 'act-code')['id'];
    $ok($run($two)['approval'] === 'auto' && $run($two)['credential'] === null, 'after the button the work goes on in the same mode');
    $execute($two);
    $start = $store('agentStart', $two);
    $ok($start['confirmed']['id'] === 'act-code' && count($start['siteDone']) === 2 && $start['siteDone'][0] === ['id' => (int)$action($a['ref'])['id'], 'run' => $one, 'title' => 'Раздел «О нас»: текст', 'path' => '/about', 'number' => 2], 'the next run is told what was done');
    $args = ['args' => ['id' => 2, 'attributes' => ['code' => 'risky']]];
    $ok($act($two, $args)['decision'] === 'ask' && $act($two, $args + ['confirm' => 'act-other'])['decision'] === 'no', 'without the number of the confirmation it asks again; another number is refused');
    $sites[1]['state'] = 'closed';
    $ok($act($two, $args + ['confirm' => 'act-code'])['decision'] === 'no', 'confirmed, but the site is closed: no');
    $sites[1]['state'] = 'ready';
    $confirmed = $act($two, $args + ['confirm' => 'act-code', 'ref' => 'confirm-act-code']);
    $ok($confirmed['decision'] === 'do' && $bridge('agentAct', $two, $args + ['ref' => 'confirm-act-code', 'tool' => 'cms_tree_update', 'confirm' => 'act-code'])['repeat'] === 'doing', 'the confirmed action is given once');
    $acted($two, 'confirm-act-code');

    // ---------- off in the middle, a stop ----------
    $ok(Approval::set($chat, 'ask')['approval']['mode'] === 'ask' && $act($two)['decision'] === 'ask' && str_contains($act($two)['reason'], 'уже выключен'), 'switched off while the run is going: the next change asks');
    $refused = $code(fn() => Approval::set($chat, 'auto'));
    $ok($refused === 409, 'and on again only after it');
    $bridge('agentFinish', $two, ['text' => 'Жду.', 'pending' => ['id' => 'act-late', 'tool' => 'cms_tree_update', 'args' => ['id' => 2], 'target' => 'site']]);
    $three = (int)ChatApi::confirm($chat, 'act-late')['id'];
    $ok($run($three)['approval'] === null && $run($three)['credential'] !== null, 'confirmed in the mode switched off: an ordinary run with the CRM');
    $execute($three);
    $start = $store('agentStart', $three);
    $get = $store('get', $three);
    $ok($log()[count($log()) - 1]['body']['version'] === 2 && !isset($log()[count($log()) - 1]['body']['approval']) && count($start['siteDone']) === 3 && str_contains(json_encode($get, JSON_UNESCAPED_UNICODE), $mark)
        && array_column($get['history'], 'approval') === [null, null, null, 'auto', 'auto', 'auto'], 'the ordinary session is told what was done meanwhile, and which messages it has not seen');
    $ok($code(fn() => $act($three)) === 400, 'an ordinary run cannot write by itself, whatever it asks');
    $finish($three);
    Approval::set($chat, 'auto');
    $four = $send(['chatId' => $chat]);
    $execute($four);
    $bridge('agentStart', $four);
    $late = $act($four);
    ChatApi::cancel($chat, $four);
    $stopped = $act($four);
    $ok($stopped['decision'] === 'no' && $stopped['cancel'] === true && !$action($stopped['ref']), 'after a stop nothing new begins');
    $acted($four, $late['ref']);
    $ok($action($late['ref'])['state'] === 'done', 'a change that was going is reported');
    $finish($four, ['canceled' => true]);
    $ok($run($four)['status'] === 'canceled' && $keys($four)[0]['state'] === 'revoking', 'the key of the site is withdrawn');

    // ---------- a change nobody reported ----------
    $five = $send(['chatId' => $chat]);
    $execute($five);
    $bridge('agentStart', $five);
    $lost = $act($five);
    $ok(!isset(((array)ChatApi::chat($chat)['actions'])[(int)$run($five)['message_id']]), 'a run going now shows its progress, not the list');
    $db->createCommand()->update(ChatApi::RUN, ['lease' => null], ['id' => $five])->execute();
    $execute($five);
    $start = $store('agentStart', $five);
    $ok($start['redelivered'] && count($start['openActions']) === 1 && $start['openActions'][0]['ref'] === $lost['ref'] && $start['openActions'][0]['beforeKey'] === $p . '/' . $sha($lost['ref']) && $start['openActions'][0]['wanted'] === ['description_full' => str_repeat('a', 32)] && $start['openActions'][0]['id'] === 2,
        'a repeated hand-over gets the change without a result, to look at the site');
    $ok($act($five)['decision'] === 'no', 'nothing new until it is known');
    $acted($five, $lost['ref'], 'missed');
    $ok($action($lost['ref'])['state'] === 'missed' && $act($five)['decision'] === 'do', 'not made: known, the work goes on');
    $open = (string)(new Query())->from(RunActions::TABLE)->where(['run_id' => $five, 'state' => 'doing'])->select('ref')->scalar();
    skeeks\cms\ai\service\RunJobHandler::close($run($five), 'failed', 'Исполнитель перестал отвечать.');
    $ok(((array)ChatApi::chat($chat)['actions'])[(int)$run($five)['message_id']][0]['state'] === 'unknown', 'the run is closed without the result: the window says it is not known');
    $six = $send(['chatId' => $chat]);
    $execute($six);
    $ok($store('agentStart', $six)['openActions'][0]['ref'] === $open, 'the next run of the chat looks');
    $ok($acted($six, $open)['saved'] && $action($open)['state'] === 'done' && $bridge('agentActed', $six, ['ref' => 'act-unknown-ref-000', 'state' => 'done']) === ['saved' => false], 'and reports; an unknown one is nothing');
    $end = $act($six);
    skeeks\cms\ai\service\RunJobHandler::close($run($six), 'failed', 'Срок истёк.');
    $ok($acted($six, $end['ref']) === ['done' => true] && $action($end['ref'])['state'] === 'done', 'a result that came after the run was closed is kept');

    // ---------- the safeguard ----------
    $seven = $send(['chatId' => $chat]);
    $execute($seven);
    $bridge('agentStart', $seven);
    $copy = array_diff_key($action($a['ref']), ['id' => 1]);
    for ($i = 1; $i < RunActions::LIMIT; $i++) {
        $db->createCommand()->insert(RunActions::TABLE, ['run_id' => $seven, 'ref' => 'many-' . str_pad((string)$i, 16, '0', STR_PAD_LEFT), 'before_key' => null] + $copy)->execute();
    }
    $last300 = $act($seven);
    $acted($seven, $last300['ref']);
    $over = $act($seven);
    $ok($last300['decision'] === 'do' && $over['decision'] === 'no' && str_contains($over['reason'], '300'), 'the change number 300 is the last of a run');
    ChatApi::steer($chat, $seven, 'И подвал');
    $finish($seven);
    $follow = (int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $chat])->max('id');
    $ok($follow > $seven && $run($follow)['approval'] === 'auto' && $run($follow)['credential'] === null, 'a message added to the run starts the next one in the same mode');

    // ---------- the site is closed, the executor is old ----------
    $sites[1]['state'] = 'closed';
    $execute($follow);
    $ok($run($follow)['status'] === 'failed' && str_contains($last($follow), 'Поручение не начато: Сайт отключён за неуплату.') && str_contains($last($follow), 'работает только с сайтом проекта'), 'closed before the hand-over: the run does not begin, the reason is in the chat');
    $messages = (int)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat])->count();
    $ok($code(fn() => $send(['chatId' => $chat])) === 409 && str_contains($text, 'неуплату') && str_contains($text, 'Спрашивать разрешение') && (int)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat])->count() === $messages, 'an order is not taken: the reason and what to do, nothing is written');
    $view = ChatApi::chat($chat)['approval'];
    $ok($view['mode'] === 'auto' && $view['closed'] === 'Сайт отключён за неуплату.', 'the window sees the mode and why the site is closed');
    $sites[1]['state'] = 'ready';
    $mode('old');
    $eight = $send(['chatId' => $chat]);
    $code(fn() => $execute($eight));
    $ok($run($eight)['status'] === 'failed' && str_contains($last($eight), 'ещё не умеет работать в режиме «Подтверждать за меня»'), 'an executor from before this contract: a clear text');
    $mode('accept');

    // ---------- the site goes away, the chat moves ----------
    $nine = $send(['chatId' => $chat]);
    $execute($nine);
    $bridge('agentStart', $nine);
    ProjectTargets::remove($p);
    $ok($act($nine)['reason'] === RunTargets::TAKEN_AWAY && $row($chat)['approval'] === null && $row($chat)['approval_record'] === null, 'the site is taken from the project in the middle: no change, the chat asks again');
    $finish($nine);
    ProjectTargets::set($p, 'quick_site:4');
    $ok(ChatApi::chat($chat)['approval']['mode'] === 'ask', 'another site needs a choice of its own');
    ProjectTargets::remove($p);
    ProjectTargets::set($p, 'quick_site:1');
    Approval::set($chat, 'auto');
    $db->createCommand()->update(ProjectTargets::TABLE, ['record_id' => 4], ['ai_project_id' => $p])->execute();
    $ok(ChatApi::chat($chat)['approval']['mode'] === 'ask' && $run($ten = $send(['chatId' => $chat]))['approval'] === null, 'the site replaced past every road: the mode is not in force');
    ChatApi::cancel($chat, $ten);
    $db->createCommand()->update(ProjectTargets::TABLE, ['record_id' => 1], ['ai_project_id' => $p])->execute();
    ProjectTargets::release('quick_site:1');
    $ok($row($chat)['approval'] === null, 'the site is deleted: the chat asks again');
    ProjectTargets::set($p, 'quick_site:1');
    Approval::set($chat, 'auto');
    $live = StorageSync::liveObjects($p);
    $ok(in_array($sha($a['ref']), $live, true) && in_array($sha('report'), $live, true) && !in_array($sha($x['ref']), $live, true), 'the cleanup of the store keeps the former states');
    $to = Projects::create(['name' => 'Другой', 'target' => 'quick_site:2'])['id'];
    $calls = [];
    $transport = ExecutorClient::$transport;
    ExecutorClient::$transport = static function (string $method, string $path, ...$more) use (&$calls, $transport): array {
        $calls[] = [$path, $more];
        return $transport($method, $path);
    };
    ChatApi::move($chat, $to);
    ExecutorClient::$transport = $transport;
    $ok(str_contains(json_encode($calls), $sha($a['ref'])) && $action($a['ref'])['before_key'] === $to . '/' . $sha($a['ref']) && in_array($sha($a['ref']), StorageSync::liveObjects($to), true) && !in_array($sha($a['ref']), StorageSync::liveObjects($p), true), 'the chat moves with its former states');
    $ok($row($chat)['approval'] === null && ChatApi::chat($chat)['approval']['mode'] === 'ask', 'in another project it asks, though that one has a site too');
    $db->createCommand()->update(RunActions::TABLE, ['expires_at' => time() - 1], ['ref' => $a['ref']])->execute();
    $ok(RunActions::expire() === 1 && $action($a['ref'])['before_key'] === null && $action($a['ref'])['state'] === 'done' && !in_array($sha($a['ref']), StorageSync::liveObjects($to), true), 'after 30 days the former state is let go, the journal stays');
    $other = (int)$run($send(['project' => $p, 'approval' => 'auto', 'message' => 'Сразу в этом режиме']))['chat_id'];
    $ok($row($other)['approval'] === 'auto', 'a new chat may begin in this mode');
    ChatApi::cancel($other, (int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $other])->select('id')->scalar());
    Projects::delete($p, 'Роза');
    Projects::create(['name' => 'Роза снова', 'target' => 'quick_site:1']);
    Projects::restore($p);
    $ok($row($other)['approval'] === null, 'a project back from the trash without its site: its chats ask');
    ChatApi::delete($chat);
    $ok(!(new Query())->from(RunActions::TABLE)->where(['chat_id' => $chat])->exists(), 'a deleted chat takes its journal along');
    $all = json_encode([$post, $start, $get], JSON_UNESCAPED_UNICODE);
    $ok(!str_contains($all, AiAccess::bridgeKey()), 'no installation key in what goes out');
    echo "OK: $checks checks — modes of confirmation: the choice, a run without the CRM, decisions, the journal, lost results, former states.\n";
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
