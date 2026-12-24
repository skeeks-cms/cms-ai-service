<?php
/**
 * «Чужой клиент» (platform-plan crm/ai-client.md, step К1-1), in process on the local stand: two companies with SkeekS AI, an employee
 * and an administrator. Every operation of the service with a number of another's chat or project answers «not found» and never
 * reaches the executor; numbers of services; somebody taken out of the company; a service switched off or over; the run of a client
 * without the CRM — by what the executor was really sent; who pays; sites; limits and places; the look of the studio; models.
 * The executor is a test double; everything is written in one transaction that is rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\Approval;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ChatList;
use skeeks\cms\ai\service\ChatMove;
use skeeks\cms\ai\service\ClientInvites;
use skeeks\cms\ai\service\ClientText;
use skeeks\cms\ai\service\ClientView;
use skeeks\cms\ai\service\ClientRequests;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\models\AiClientInvite;
use skeeks\cms\ai\service\ProjectLinks;
use skeeks\cms\ai\service\ProjectRulesStore;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\ProjectTargets;
use skeeks\cms\ai\service\Reverts;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\RunCredentials;
use skeeks\cms\ai\service\RunTargets;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitGate;
use skeeks\cms\ai\service\UsageLimits;
use skeeks\cms\ai\service\Workspace;
use skeeks\cms\models\CmsClientAccess;
use skeeks\cms\models\CmsCompany2user;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
require_once __DIR__ . '/support/site-kind.php';
/** Sites of the test with the client they belong to. */
final class ClientSiteTarget extends skeeks\cms\ai\service\TargetKind
{
    public string $title = 'Быстрый сайт';
    public static array $clients = [];
    public function describe(int $id, int $user): ?array { return (new TestSiteTarget())->describe($id, $user); }
    public function describeFor(int $id, int $deal): ?array
    {
        $company = (int)(new Query())->from('{{%cms_deal}}')->where(['id' => $deal])->select('cms_company_id')->scalar();
        return $company && (self::$clients[$id] ?? 0) === $company ? ['card' => 'http://crm/secret-card'] + (new TestSiteTarget())->describe($id, 1) : null;
    }
    public function issue(int $id, int $seconds, string $ref): array { return (new TestSiteTarget())->issue($id, $seconds, $ref); }
    public function revoke(int $id, string $ref): void { (new TestSiteTarget())->revoke($id, $ref); }
    public function offered(int $user): bool { return true; }
    public function ofClient(int $deal): array { return array_keys(array_filter(self::$clients, fn(int $c): bool => $c === (int)(new Query())->from('{{%cms_deal}}')->where(['id' => $deal])->select('cms_company_id')->scalar())); }
    public function search(string $q, int $limit, int $user, array $except = []): array { return array_diff_key(array_map(static fn($s) => $s['name'], TestSiteTarget::$sites), array_flip($except)); }
}
Yii::$app->params['cmsAiTargets'] = ['kinds' => ['quick_site' => ['class' => ClientSiteTarget::class]]];

$dir = sys_get_temp_dir() . '/skeeks-ai-client-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
file_put_contents("$dir/router.php", <<<'PHP'
<?php
$dir = getenv('FAKE_DIR');
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['state' => 'unknown']); return true; }
file_put_contents("$dir/log.jsonl", json_encode(['headers' => getallheaders(), 'body' => json_decode((string)file_get_contents('php://input'), true)]) . "\n", FILE_APPEND);
http_response_code(202); echo '{"accepted":true}';
return true;
PHP);
$port = 18791;
$server = proc_open(['php', '-S', "127.0.0.1:$port", "$dir/router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_DIR' => $dir, 'PATH' => getenv('PATH')]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$params['executorUrl'] = "http://127.0.0.1:$port";
$params['runTiming'] = ['observeSeconds' => 3600];
$params['siteApproval'] = true;
$sent = static fn(): array => is_file("$dir/log.jsonl") ? array_map(static fn($l) => json_decode($l, true), file("$dir/log.jsonl", FILE_IGNORE_NEW_LINES)) : [];
$asked = [];
ExecutorClient::$transport = static function (string $method, string $path, array $headers = [], $body = null) use (&$asked): array {
    $asked[] = $method . ' ' . $path;
    $sha = str_repeat('a', 40);
    if ($method === 'PUT' && preg_match('~^/store/(\d+)~', $path, $m)) {
        $hash = hash('sha256', (string)$body);
        return [200, ['content-type' => 'application/json'], json_encode(['key' => $m[1] . '/' . $hash, 'sha256' => $hash, 'size' => strlen((string)$body)])];
    }
    if (str_contains($path, '/files?path=') && $method === 'GET') {
        return [200, ['content-type' => 'text/plain', 'x-skeeks-ai-sha' => $sha, 'x-skeeks-ai-kind' => 'text'], 'секрет клиента'];
    }
    if (str_starts_with($path, '/store/') && $method === 'GET') {
        return [200, ['content-type' => 'application/octet-stream'], 'вложение клиента'];
    }
    $data = str_contains($path, '/index') ? ['files' => [['path' => 'смета.txt', 'size' => 5, 'sha' => $sha, 'kind' => 'text']], 'main' => $sha]
        : (str_ends_with($path, '/trash') && $method === 'POST' ? ['state' => 'trashed', 'trash' => ['id' => explode('/', $path)[2] . '-' . time() . '000', 'trashedAt' => time() * 1000, 'purgeAt' => (time() + 86400) * 1000, 'chats' => [], 'bytes' => 0]]
        : (str_starts_with($path, '/trash') ? ['items' => []] : ['state' => 'moved', 'changes' => [], 'scope' => 'project', 'used' => 1, 'quota' => 100]));
    return [200, ['content-type' => 'application/json'], json_encode($data)];
};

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
    $text = '';
    return 200;
};
$send = static fn(array $data = [], array $files = []): array => ChatApi::send($data + ['message' => 'Напиши текст', 'clientKey' => 'client-' . bin2hex(random_bytes(9))], $files);
$run = static fn(int $id): array => ChatApi::findRun($id);
$row = static fn(string $table, int $id): array => (new Query())->from($table)->where(['id' => $id])->one();
$execute = static function (int $id) use ($db, $run, $as): string {
    // A worker: nobody is signed in, nobody has entered a space.
    $user = Yii::$app->user->identity;
    $space = Space::current();
    Yii::$app->user->setIdentity(null);
    Space::enter(null);
    $job = (int)$run($id)['job_run_id'];
    $db->createCommand()->update('{{%cms_job_run}}', ['available_at' => time() - 1], ['id' => $job])->execute();
    $result = (string)Yii::$app->jobRunner->execute($job);
    Yii::$app->user->setIdentity($user);
    Space::enter($space);
    return $result;
};
/** An operation of the executor as the bridge of cms-ai makes it: by the link key, with nobody signed in before. */
$bridge = static function (string $op, int $id, array $fields = []) use ($run, $sent): array {
    $r = $run($id);
    $link = substr((string)(array_change_key_case(array_values(array_filter($sent(), static fn($s) => $s['body']['run'] === $id && $s['body']['lease'] === $r['lease']))[0]['headers'] ?? [])['authorization'] ?? ''), 7);
    Space::enter(null);
    $found = RunCredentials::linkedRun($link);
    if (!$found || (int)$found['id'] !== $id) {
        throw new LogicException('The link key does not open its run.');
    }
    Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne((int)$found['created_by']));
    AiAccess::ensure();
    ChatApi::lock((int)$r['chat_id']);
    $chat = (new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->one();
    Projects::ofChat($chat);
    return RunBridge::handle($op, $chat, $fields + ['run' => $id, 'lease' => $r['lease']]);
};
$last = static fn(int $chat): string => (string)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat, 'role' => 'assistant'])->orderBy(['id' => SORT_DESC])->select('text')->scalar();
$exit = 0;
try {
    [$anna, $boris, $vera, $clerk] = [$person('Анна'), $person('Борис'), $person('Вера'), $person('Клерк', true)];
    foreach ([AiAccess::PERMISSION, AiAccess::enginePermission('codex')] as $name) {
        $auth->getPermission($name) || $auth->add($auth->createPermission($name));
        $auth->assign($auth->getPermission($name), $clerk);
    }
    $auth->getPermission(AiAccess::enginePermission('claude')) || $auth->add($auth->createPermission(AiAccess::enginePermission('claude')));
    $auth->getPermission(ClientView::PERMISSION) || $auth->add($auth->createPermission(ClientView::PERMISSION));
    $adminRole = $auth->getRole(skeeks\cms\rbac\CmsManager::ROLE_ADMIN);
    $auth->hasChild($adminRole, $auth->getPermission(ClientView::PERMISSION)) || $auth->addChild($adminRole, $auth->getPermission(ClientView::PERMISSION));
    $auth->invalidateCache();
    // The administrator is a contact of the first company as well: in its profile he must be a client like the others.
    $first = $company('Ромашка', [$anna, $boris, 1]);
    $second = $company('Василёк', [$vera]);
    $third = $company('Без услуги', [$anna]);
    $a = $service($first, null, 'SkeekS AI Ромашки');
    $b = $service($second, null, 'SkeekS AI Василька');

    // The studio pays for itself.
    $studioPays = $service(null, 1, 'Услуга студии');
    $db->createCommand()->delete(UnitAccount::PROJECT, ['site_id' => (int)Yii::$app->skeeks->site->id])->execute();
    UnitAccount::bindProject((int)UnitCrm::account($studioPays)['id'], (int)Yii::$app->skeeks->site->id);

    // ---------- the door ----------
    $as($anna);
    $openType(false);
    $params['client']['enabled'] = false;
    $ok($code(fn() => Clients::profiles()) === 404 && $code(fn() => Clients::open((string)$a)) === 404, 'off: nothing here');
    $params['client']['enabled'] = true;
    $params['units']['enabled'] = false;
    $ok($code(fn() => Clients::profiles()) === 404, 'without the accounting of units there is no door');
    $params['units']['enabled'] = true;
    $ok($code(fn() => Clients::profiles()) === 403 && str_contains($text, 'скоро откроется'), 'on: an account not listed is refused');
    $params['client']['users'] = [$anna, $boris, $vera, 1];
    $ok(array_column(Clients::profiles(), 'key') === ['personal'] && $code(fn() => Clients::open((string)$a)) === 404, 'listed, but the service type is not open to clients: no profile of a company');
    $openType();
    $ok(Yii::$app->dealAccess->level($anna, $a, Clients::AREA) === 0 && Yii::$app->dealAccess->level($anna, $a, 'tasks') === 0 && !(new Query())->from('{{%cms_client_access}}')->where(['cms_user_id' => $anna])->exists(),
        'all contacts use the service, yet nobody is given a right in dealAccess');
    $as($clerk);
    $params['client']['users'][] = $clerk;
    $ok(array_column(Clients::profiles(), 'kind') === ['personal'], 'an employee who is no contact has no profile of the company');
    array_pop($params['client']['users']);
    $ok($code(fn() => Clients::open((string)$a)) === 403, 'and none at all when he is not listed');

    // ---------- profiles and numbers of services ----------
    $as($anna);
    $profiles = Clients::profiles();
    $ok(array_column($profiles, 'key') === [(string)$a] && array_column($profiles, 'name') === ['Ромашка'] && array_column($profiles, 'default') === [true] && $profiles[0]['balance'] === 1000000 && $profiles[0]['active'],
        'the profile of the company alone, without a personal one; a company without the service gives none');
    $ok($code(fn() => Clients::open((string)$b)) === 404 && ($alien = $text) !== '' && $code(fn() => Clients::open('99999999')) === 404 && $text === $alien, 'the number of another service — not found, as one that does not exist');
    $ok($code(fn() => Clients::open((string)(new Query())->from('{{%cms_deal}}')->where(['<>', 'cms_deal_type_id', UnitCrm::dealTypeId()])->max('id'))) === 404, 'a service of another type — not found');
    $ok($code(fn() => Clients::open("$a OR 1=1")) === 400 && $code(fn() => Clients::open('-1')) === 400 && $code(fn() => Clients::open('0')) === 400 && Space::current() === null, 'garbage instead of a number, and nobody has entered anything');
    $ok(Clients::open() === (string)$a && Space::current() === $a, 'no profile named — the default one');

    // ---------- a client's order ----------
    $tokens = static fn(): int => (int)(new Query())->from('{{%cms_oauth_access_token}}')->max('id');
    $tokenBefore = $tokens();
    $pa = Projects::create(['name' => 'Проект Анны', 'members' => [$boris]])['id'];
    $first1 = $send(['project' => $pa, 'message' => 'Смета на окна'], [['name' => 'смета.txt', 'bytes' => 'секрет']]);
    $ca = $first1['chatId'];
    $ra = $run($first1['id']);
    $chatA = $row(ChatApi::CHAT, $ca);
    $ok((int)$row(Projects::TABLE, $pa)['space_deal_id'] === $a && (int)$chatA['space_deal_id'] === $a && (int)$ra['space_deal_id'] === $a, 'the project, the chat and the run belong to the service');
    $accountA = (int)UnitCrm::account($a)['id'];
    $ok((int)$ra['account_id'] === $accountA && $ra['credential'] === null && $tokens() === $tokenBefore, 'the service pays; no key of the CRM was ever made');
    $state = ChatApi::chat($ca);
    $json = json_encode($state, JSON_UNESCAPED_UNICODE);
    $ok($state['model'] === 'standard' && array_column($state['models'], 'code') === ['fast', 'standard', 'strong'] && array_column($state['models'], 'available') === [true, true, false], 'plain names of models; another engine — only in a new chat');
    $ok(!preg_match('/codex|claude|secret|vendor/i', $json) && !array_intersect(['engine', 'engines', 'engineTitles', 'engineEfforts', 'effort', 'setupNotice', 'record'], array_keys($state)) && !isset($state['project']['links']), 'nothing of the engine in the state of the chat');
    $ok($code(fn() => $send(['chatId' => $ca, 'model' => 'secret-fast'])) === 400 && $code(fn() => $send(['chatId' => $ca, 'model' => 'strong'])) === 409 && !preg_match('/codex|claude/i', $text), 'a code of the engine is not taken, another engine is refused by its plain name');

    // ---------- what the executor is sent ----------
    $execute($first1['id']);
    $post = $sent()[0];
    $ok($post['body']['run'] === $first1['id'] && $post['body']['targets'] === [] && $post['body']['version'] === 2, 'the hand-over: contract 2 with an empty list of targets');
    $start = $bridge('agentStart', $first1['id']);
    $all = json_encode([$post, $start], JSON_UNESCAPED_UNICODE);
    $ok(Space::current() === $a && $start['record'] === null && $start['project']['links'] === [] && $start['site'] === null, 'the bridge works in the space of the run: no records, no links');
    $ok($start['knowledge']['globalRules'] === file_get_contents(dirname(__DIR__) . '/knowledge/client/AGENTS.md') && $start['knowledge']['skills'] === [] && !preg_match('/\bCRM\b|crm_|rest-api|oauth/iu', $all), 'the client\'s own rules; not a word of the CRM in anything sent');
    $ok(RunCredentials::accessToken($run($first1['id'])) === null, 'the bridge has no key to read the CRM with');
    $bridge('agentFinish', $first1['id'], ['text' => 'Готово', 'usage' => ['input' => 1000, 'cached' => 0, 'output' => 100, 'calls' => 1, 'tools' => 0], 'pending' => ['id' => 'x1', 'tool' => 'cms_company_create', 'args' => []]]);
    $ok($row(ChatApi::CHAT, $ca)['pending'] === null, 'an action in the CRM proposed by the executor is dropped');
    $debit = UnitAccount::entry($accountA, 'run:' . $first1['id']);
    $ok($debit !== null && (int)$debit['amount'] < 0 && (int)$debit['user_id'] === $anna, 'the run is debited from the service, the journal knows who spent');
    // Somebody puts a key and a confirmation into the database by hand.
    $as($anna, $a);
    $forged = $send(['chatId' => $ca])['id'];
    $db->createCommand()->update(ChatApi::RUN, ['credential' => RunCredentials::encrypt($secret = 'forged-' . bin2hex(random_bytes(20)))], ['id' => $forged])->execute();
    $execute($forged);
    $ok($sent()[count($sent()) - 1]['body']['targets'] === [] && !str_contains(json_encode($sent()), $secret) && RunCredentials::accessToken($run($forged)) === null, 'a key put into the run by hand is not handed over and not used');
    $bridge('agentStart', $forged);
    $bridge('agentFinish', $forged, ['text' => 'Codex: лимит аккаунта исчерпан, сообщите администратору', 'failed' => true]);
    $ok($last($ca) === ClientText::FAILED && !str_contains(json_encode(ChatApi::chat($ca), JSON_UNESCAPED_UNICODE), 'Codex'), 'a technical reason of a failure is not shown to the client');
    $db->createCommand()->update(ChatApi::CHAT, ['pending' => json_encode(['id' => 'p1', 'tool' => 'cms_task_create', 'args' => [], 'target' => ['kind' => 'crm']])], ['id' => $ca])->execute();
    $as($anna, $a);
    $ok($code(fn() => ChatApi::confirm($ca, 'p1')) === 409, 'an action of the CRM put into the chat by hand cannot be confirmed');
    $db->createCommand()->update(ChatApi::CHAT, ['pending' => null], ['id' => $ca])->execute();

    // ---------- another's chat and project, every operation ----------
    $file = (int)(new Query())->from(['f' => ChatApi::ATTACHMENT])->innerJoin(['m' => ChatApi::MESSAGE], 'm.id = f.message_id')->where(['m.chat_id' => $ca])->select('f.id')->scalar();
    $message = (int)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $ca])->min('id');
    $zip = "$dir/x.zip";
    $withChat = static fn(int $c): array => [
        'chat' => fn() => ChatApi::chat($c), 'events' => fn() => ChatApi::events($c, 0), 'send' => fn() => $send(['chatId' => $c]), 'confirm' => fn() => ChatApi::confirm($c, 'p1'), 'reject' => fn() => ChatApi::reject($c, 'p1'),
        'cancel' => fn() => ChatApi::cancel($c, $first1['id']), 'steer' => fn() => ChatApi::steer($c, $first1['id'], 'ещё'), 'usage' => fn() => ChatApi::usage($c), 'pin' => fn() => ChatApi::pin($c, true), 'rename' => fn() => ChatApi::rename($c, 'x'),
        'delete' => fn() => ChatApi::delete($c), 'file' => fn() => ChatApi::file($c, $file), 'move out' => fn() => ChatApi::move($c, null), 'approval' => fn() => Approval::set($c, Approval::AUTO), 'ask' => fn() => Approval::set($c, Approval::ASK),
        'revert plan' => fn() => Reverts::plan($c, $message), 'revert' => fn() => Reverts::start($c, $message), 'draft' => fn() => Workspace::listing($c), 'draft read' => fn() => Workspace::read($c, 'смета.txt'), 'draft zip' => fn() => Workspace::archive($c, '', $zip),
        'draft upload' => fn() => Workspace::upload($c, 'x.txt', 'x', null), 'draft delete' => fn() => Workspace::delete($c, 'смета.txt'), 'diff' => fn() => Workspace::diff($c, null), 'transfer' => fn() => Workspace::transfer($c, [], []),
        'refresh' => fn() => Workspace::refresh($c, []), 'dismiss' => fn() => Workspace::dismissProposal($c), 'save attachment' => fn() => Workspace::saveAttachment($c, $file, 'x.txt'),
    ];
    $withProject = static fn(int $p): array => [
        'get' => fn() => Projects::get($p), 'update' => fn() => Projects::update($p, ['name' => 'x']), 'archive' => fn() => Projects::archive($p), 'unarchive' => fn() => Projects::unarchive($p), 'delete' => fn() => Projects::delete($p, 'Проект Анны'),
        'restore' => fn() => Projects::restore($p), 'members' => fn() => Projects::members($p), 'add member' => fn() => Projects::addMember($p, 1), 'remove member' => fn() => Projects::removeMember($p, $boris), 'leave' => fn() => Projects::removeMember($p, (int)Yii::$app->user->id),
        'candidates' => fn() => Projects::candidates($p), 'settings' => fn() => Projects::settings($p), 'save settings' => fn() => Projects::saveSettings($p, ['instructions' => 'x', 'skills' => '', 'revision' => 0]), 'blank' => fn() => ChatApi::blank($p),
        'send' => fn() => $send(['project' => $p]), 'chats' => fn() => ChatList::ofProject($p), 'files' => fn() => Workspace::listing(null, $p), 'read' => fn() => Workspace::read(null, 'смета.txt', $p), 'zip' => fn() => Workspace::archive(null, '', $zip, $p),
        'upload' => fn() => Workspace::upload(null, 'x.txt', 'x', null, $p), 'delete file' => fn() => Workspace::delete(null, 'смета.txt', $p), 'trash files' => fn() => Workspace::trashProject('Проект Анны', $p), 'trash' => fn() => Workspace::trashList($p),
        'links' => fn() => ProjectLinks::list($p), 'add link' => fn() => ProjectLinks::add($p, 'cms_company:' . $first), 'remove link' => fn() => ProjectLinks::remove($p, 1), 'site' => fn() => ProjectTargets::get($p), 'set site' => fn() => ProjectTargets::set($p, 'quick_site:1'),
        'take site' => fn() => ProjectTargets::remove($p),
    ];
    $strangers = ['a person of another service' => [$vera, $b], 'a colleague of the same service' => [$boris, $a], 'the author himself in the studio (no right there)' => [$anna, null], 'an employee' => [$clerk, null], 'an administrator' => [1, null], 'an administrator in the profile of the company' => [1, $a]];
    $asked = [];
    foreach ($strangers as $who => [$user, $space]) {
        $as($user, $space);
        $bad = array_keys(array_filter($withChat($ca), static fn(callable $call): bool => !in_array($code($call), $user === $anna ? [403] : [404], true)));
        $ok($bad === [], "$who: every operation with the chat — not found" . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));
        if ($user !== $boris) {
            $bad = array_keys(array_filter($withProject($pa), static fn(callable $call): bool => !in_array($code($call), $user === $anna ? [403] : [404], true)));
            $ok($bad === [], "$who: every operation with the project — not found" . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));
        }
    }
    $ok($asked === [], 'the executor was never asked for any of it');
    $as($boris, $a);
    $ok(Projects::get($pa)['role'] === 'member' && $code(fn() => Projects::delete($pa, 'Проект Анны')) === 403 && array_column(ChatList::sidebar()['projects'], 'id') === [$pa] && ChatList::ofProject($pa)['total'] === 0, 'a colleague in the project sees it, not the chats of others');
    $as(1, $a);
    $ok(Projects::list() === [] && !Projects::isAdmin() && Projects::visible() === [] && ChatApi::blank()['units']['serviceLink'] === null && !isset(ChatApi::usage(null)['account']) && ProjectLinks::choice() === [] && Projects::payers() === [], 'the administrator in the profile of a client is a client');

    // ---------- lists, search, moves ----------
    $as($vera, $b);
    $pb = Projects::create(['name' => 'Проект Веры', 'key' => str_repeat('k', 20)])['id'];
    $cb = $send(['project' => $pb, 'message' => 'Окна для Василька'])['chatId'];
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded'], ['chat_id' => $cb])->execute();
    $found = ChatList::search('окна');
    $ok(array_column($found['chats'], 'id') === [$cb] && ChatList::search('Проект')['projects'][0]['id'] === $pb && count(ChatList::search('Проект')['projects']) === 1, 'the search finds only her own');
    $ok($code(fn() => ChatApi::move($cb, $pa)) === 404 && (int)$row(ChatApi::CHAT, $cb)['ai_project_id'] === $pb, 'a chat cannot be moved to a project of another client');
    $as(1);
    $studio = Projects::create(['name' => 'Проект студии'])['id'];
    $ok(!array_intersect([$pa, $pb], array_column(Projects::list(), 'id')) && !array_intersect([$pa, $pb], array_keys(Projects::visible())) && in_array($studio, array_column(Projects::list(), 'id'), true), 'projects of clients are not in the lists of the administrator');
    $ok(!array_intersect([$ca, $cb], array_column(ChatList::search('окна')['chats'], 'id')) && Projects::labels([$pa, $studio]) === [$pa => 'Проект №' . $pa, $studio => 'Проект студии'], 'nor in his search; in reports a client\'s project is a number');
    $ok($code(fn() => Projects::create(['name' => 'x', 'members' => [$anna]])) === 400, 'a client cannot be made a member of a project of the studio');
    $as($vera, $b);
    $ok($code(fn() => ChatApi::move($cb, $studio)) === 404 && $code(fn() => Projects::get($studio)) === 404 && $code(fn() => Projects::addMember($pb, $anna)) === 400 && Projects::candidates($pb) === [], 'nor a project of the studio opened to a client; members — only people of the service');
    $db->createCommand()->update(ChatApi::CHAT, ['move_project_id' => $studio], ['id' => $cb])->execute();
    ChatMove::settle($row(ChatApi::CHAT, $cb));
    $ok((int)$row(ChatApi::CHAT, $cb)['ai_project_id'] === $pb && $row(ChatApi::CHAT, $cb)['move_project_id'] === null, 'a move across spaces put into the database by hand is given up');
    $ok($code(fn() => Projects::update($pb, ['account' => $accountA])) === 403 && $code(fn() => Projects::update($pb, ['runMinutes' => 120])) === 403 && $code(fn() => Projects::update($pb, ['owner' => $anna])) === 403 && $code(fn() => Projects::saveSettings($pb, ['instructions' => '', 'skills' => '', 'revision' => 0, 'runMinutes' => 120])) === 403, 'the payer, the author and the time limit are not hers to change');
    $deleted = Projects::create(['name' => 'В корзину'])['id'];
    Projects::delete($deleted, 'В корзину');
    $entry = (int)Projects::trashEntry($deleted)['id'];
    foreach ([[$anna, $a], [1, null]] as [$user, $space]) {
        $as($user, $space);
        $ok($code(fn() => Workspace::restoreProject($entry)) === 404 && $code(fn() => Projects::restore($deleted)) === 404 && !in_array($deleted, array_column(Projects::list(Projects::DELETED), 'id'), true), 'the trash of another client: ' . ($space ? 'a client' : 'an administrator') . ' finds nothing');
    }

    // ---------- an employee who is a client too ----------
    $as(1, $a);
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded'], ['chat_id' => $ca])->execute();
    $cx = $send(['message' => 'Как клиент'])['chatId'];
    $ok($run((int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $cx])->max('id'))['credential'] === null, 'an administrator writing in the profile of a client: his order has no CRM either');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded'], ['chat_id' => $cx])->execute();
    $as(1);
    $ok($code(fn() => ChatApi::chat($cx)) === 404 && $code(fn() => $send(['chatId' => $cx, 'engine' => 'codex'])) === 404 && $code(fn() => ChatApi::delete($cx)) === 404 && ChatApi::chat(null)['chatId'] !== $cx, 'his own chat of that profile is not found in the studio');

    // ---------- one person, two services ----------
    $c = $service($third, null, 'SkeekS AI третьей');
    $as($anna, $c);
    $ok(ChatList::sidebar()['recent'] === [] && ChatList::sidebar()['projects'] === [] && ChatApi::chat(null)['chatId'] === null && $code(fn() => ChatApi::chat($ca)) === 404 && $code(fn() => Projects::get($pa)) === 404, 'the same person in another profile: other chats, other projects');
    $loose = $send();
    $ok((int)$run($loose['id'])['account_id'] === (int)UnitCrm::account($c)['id'], 'and another payer');
    $as($anna, $a);
    $looseA = $send()['chatId'];
    $ok((int)$row(ChatApi::CHAT, $looseA)['ai_project_id'] !== (int)$row(ChatApi::CHAT, $loose['chatId'])['ai_project_id'], 'chats without a project are apart in each service');

    // ---------- limits and places ----------
    $ok($code(fn() => $send(['chatId' => $ca])) === 429 && !str_contains($text, 'администратор') && ChatApi::chat($ca)['limitNotice'] !== null, 'one run of a service at once');
    $params['limits'] = ['project' => ['runsPerDay' => 1000000, 'parallel' => 1000], 'user' => ['runsPerDay' => 1000000]];
    $site = (int)Yii::$app->skeeks->site->id;
    $as(1);
    $before = array_column(UsageLimits::state($site, 1), 'used', 'title');
    $as($vera, $b);
    $rb = $send(['chatId' => $cb]);
    $as(1);
    $ok(array_column(UsageLimits::state($site, 1), 'used', 'title') === $before && !isset(UsageLimits::byUser($site)[$vera]), 'runs of clients do not count in the limits of the studio');
    $params['limits'] = [];
    $loose2 = $run((int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $looseA])->max('id'));
    $handed = count($sent());
    $execute((int)$loose2['id']);
    $execute($rb['id']);
    $ok(count($sent()) === $handed + 1 && (int)$run($rb['id'])['deliveries'] === 0 && $run($rb['id'])['status'] === 'queued', 'the only place of clients is taken: the run of another service waits, not handed over');
    $as(1);
    $studioRun = ChatApi::send(['message' => 'Студия', 'clientKey' => 'client-' . bin2hex(random_bytes(9)), 'engine' => 'codex', 'project' => $studio], []);
    $execute($studioRun['id']);
    $studioPost = $sent()[count($sent()) - 1];
    $ok($studioPost['body']['run'] === $studioRun['id'] && array_column($studioPost['body']['targets'], 'kind') === ['crm'] && $run($studioRun['id'])['space_deal_id'] === null, 'the studio does not wait for clients; its run has the CRM as before');
    $db->createCommand()->update(ChatApi::RUN, ['created_at' => time() - 4000], ['id' => $rb['id']])->execute();
    $execute($rb['id']);
    $ok($run($rb['id'])['status'] === 'failed' && str_contains($last($cb), 'очередь не дошла') && UnitAccount::entry((int)UnitCrm::account($b)['id'], 'run:' . $rb['id']) === null, 'a run that waited too long is closed, nothing is debited');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded'], ['id' => $loose2['id']])->execute();

    // ---------- sites ----------
    $site = static fn(string $code): array => ['code' => $code, 'name' => 'Сайт ' . $code, 'url' => 'https://' . $code . '.example', 'address' => 'https://' . $code . '.sites.example', 'users' => [1, $clerk]];
    TestSiteTarget::$sites = [1 => $site('romashka'), 2 => $site('vasilek'), 3 => $site('busy')];
    ClientSiteTarget::$clients = [1 => $first, 2 => $second, 3 => $first];
    $as($anna, $a);
    $ok(ProjectTargets::choice() === [] && ProjectTargets::search() === [] && $code(fn() => ProjectTargets::set($pa, 'quick_site:1')) === 404, 'a site of the client the studio has not opened — not found');
    $ok($code(fn() => Clients::openSite($a, 'quick_site:1')) === 404 && $code(fn() => Clients::setPeople($a, Clients::CHOSEN)) === 404 && $code(fn() => Clients::sites($a)) === 404, 'a client opens nothing to himself');
    $as($clerk);
    $ok($code(fn() => Clients::openSite($a, 'quick_site:1')) === 404, 'an employee without the right to the service — neither');
    $as(1);
    $ok($code(fn() => Clients::openSite($a, 'quick_site:2')) === 409 && str_contains($text, 'другому клиенту'), 'a site of another client cannot be opened to the service');
    ProjectTargets::set($studio, 'quick_site:3');
    $ok($code(fn() => Clients::openSite($a, 'quick_site:3')) === 409 && str_contains($text, 'Проект студии'), 'a site a project of the studio works with — given up there first');
    Clients::openSite($a, 'quick_site:1');
    $ok(Clients::sites($a) === [['record' => 'quick_site:1', 'name' => 'Сайт romashka']] && $code(fn() => ProjectTargets::set(Projects::create(['name' => 'y'])['id'], 'quick_site:1')) === 409 && str_contains($text, 'услуге SkeekS AI клиента'), 'opened; a project of the studio cannot take it');
    $ok($code(fn() => Clients::openSite($b, 'quick_site:1')) === 409, 'nor can it be opened to a second service');
    $as($vera, $b);
    $ok($code(fn() => ProjectTargets::set($pb, 'quick_site:1')) === 404 && ProjectTargets::search() === [], 'to a person of another service it does not exist');
    $as($anna, $a);
    $ok(array_column(ProjectTargets::search(), 'record') === ['quick_site:1'] && ($view = ProjectTargets::set($pa, 'quick_site:1'))['closed'] === null && $view['card'] === null, 'the person of the service gives it to the project; no link to the card of the CRM');
    $withSite = $send(['chatId' => $ca]);
    $execute($withSite['id']);
    $post = $sent()[count($sent()) - 1];
    $ok(array_column($post['body']['targets'], 'kind') === ['site'] && $post['body']['targets'][0]['url'] === 'https://romashka.sites.example', 'the run gets the key of the site and nothing else');
    $start = $bridge('agentStart', $withSite['id']);
    $ok(array_column($start['knowledge']['skills'], 'name') === ['quick_site'] && !preg_match('/\bCRM\b|сотрудник/iu', $start['knowledge']['skills'][0]['body']) && !str_contains(json_encode($start), 'secret-card'), 'the skill of the site in the words for a client');
    $as(1);
    $db->createCommand()->update('{{%cms_deal}}', ['is_active' => 0], ['id' => $a])->execute();
    $ok(RunTargets::refusal(['target' => RunTargets::remember(RunTargets::issued($withSite['id']))], $pa, $anna) !== null, 'the service is switched off: nothing is written to the site any more');
    $db->createCommand()->update('{{%cms_deal}}', ['is_active' => 1], ['id' => $a])->execute();
    $bridge('agentFinish', $withSite['id'], ['text' => 'Готово']);
    $as($anna, $a);
    Approval::set($ca, Approval::AUTO);
    $auto = $send(['chatId' => $ca]);
    $execute($auto['id']);
    $post = $sent()[count($sent()) - 1];
    $ok($post['body']['version'] === 3 && array_column($post['body']['targets'], 'kind') === ['site'] && $run($auto['id'])['credential'] === null, '«Подтверждать за меня» works for a client as well, with the site only');
    $withSite = $auto;
    $as(1);
    Clients::closeSite($a, 'quick_site:1');
    $ok(ProjectTargets::row($pa) === null && RunTargets::issued($withSite['id']) === null && Clients::sites($a) === [], 'the studio takes the site back: the key of the run going now is withdrawn');
    $bridge('agentFinish', $withSite['id'], ['text' => 'Готово']);

    // ---------- who pays ----------
    $as($anna, $a);
    $db->createCommand()->update(Projects::TABLE, ['account_id' => (int)UnitCrm::account($b)['id']], ['id' => $pa])->execute();
    $db->createCommand()->update(ChatApi::CHAT, ['account_id' => (int)UnitCrm::account($b)['id']], ['id' => $ca])->execute();
    $ok(UnitGate::accountFor(1, $row(ChatApi::CHAT, $ca)) === $accountA, 'another payer put into the project and the chat by hand changes nothing');
    $db->createCommand()->update(Projects::TABLE, ['account_id' => null], ['id' => $pa])->execute();
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 0], ['id' => $accountA])->execute();
    $runs = (int)(new Query())->from(ChatApi::RUN)->count();
    $ok($code(fn() => $send(['chatId' => $ca])) === 429 && str_contains($text, 'Юниты закончились') && $code(fn() => $send()) === 429 && (int)(new Query())->from(ChatApi::RUN)->count() === $runs, 'units are over: refused, though the studio has a payer for the site');
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 1000000], ['id' => $accountA])->execute();

    // ---------- the service is switched off or over ----------
    foreach (['suspended' => ['is_active' => 0], 'expired' => ['end_at' => time() - 100]] as $what => $change) {
        $was = array_intersect_key($row('{{%cms_deal}}', $a), ['is_active' => 1, 'end_at' => 1]);
        $db->createCommand()->update('{{%cms_deal}}', $change, ['id' => $a])->execute();
        $as($anna, $a);
        $profile = Clients::profiles();
        $mine = array_values(array_filter($profile, static fn($p) => $p['key'] === (string)$a))[0] ?? null;
        $ok($mine && !$mine['active'] && $mine['reason'] !== null && !$mine['default'] && ChatApi::chat($ca)['chatId'] === $ca && ChatList::sidebar()['projects'] !== [], "$what: the profile is there for whoever has chats in it, to read them");
        $ok($code(fn() => $send(['chatId' => $ca])) === 409 && $code(fn() => $send()) === 429 && $code(fn() => Projects::create(['name' => 'x'])) === 409 && $code(fn() => Workspace::upload(null, 'x.txt', 'x', null, $pa)) === 409 && $code(fn() => Approval::set($ca, Approval::AUTO)) === 409, "$what: no orders, projects or changes");
        $as($boris);
        $only = Clients::profiles();
        $ok(array_column($only, 'key') === [(string)$a] && !$only[0]['active'] && $only[0]['reason'] !== null && $only[0]['default'], "$what: a person without chats there sees it too, with the reason, when nothing else works for him");
        $db->createCommand()->update('{{%cms_deal}}', $was, ['id' => $a])->execute();
    }

    // ---------- the circle of people ----------
    $as(1);
    Clients::setPeople($a, Clients::CHOSEN);
    $as($anna);
    $ok($code(fn() => Clients::open((string)$a)) === 404, 'only the chosen ones: a contact without a grant has no profile');
    $grant = new CmsClientAccess(['cms_user_id' => $anna, 'cms_deal_id' => $a]);
    $grant->setLevels([Clients::AREA => Clients::LEVEL]);
    $ok($grant->save() && Clients::open((string)$a) === (string)$a && Yii::$app->dealAccess->level($anna, $a, 'tasks') === 0, 'a grant of the area gives it, and nothing else of the service');
    $as($boris);
    $ok($code(fn() => Clients::open((string)$a)) === 404, 'the others still have none');
    $as($anna, $a);
    $ok(array_column(Projects::members($pa), 'active', 'id') === [$anna => true, $boris => false], 'a member who may not use the service any more is shown so');
    Yii::$app->dealAccess->saveDealOpenLevels(skeeks\cms\models\CmsDeal::findOne($a), [Clients::AREA => 0]);
    $ok($code(fn() => ChatApi::chat($ca)) === 404, 'the service closed in its card is closed to everybody, a grant or not');
    $db->createCommand()->delete('{{%cms_deal_area}}', ['cms_deal_id' => $a])->execute();
    $as(1);
    Clients::setPeople($a, Clients::ALL);

    // ---------- taken out of the company ----------
    $as($anna, $a);
    $going = $send(['chatId' => $ca]);
    $execute($going['id']);
    CmsCompany2user::findOne(['cms_company_id' => $first, 'cms_user_id' => $anna])->delete();
    $ok($code(fn() => ChatApi::chat($ca)) === 404 && $code(fn() => Projects::get($pa)) === 404 && $code(fn() => $send(['chatId' => $ca])) === 404 && $code(fn() => Workspace::listing(null, $pa)) === 404, 'in the middle of the session: everything of the service is closed at once');
    $ok($code(fn() => $bridge('agentHeartbeat', $going['id'])) === 404, 'the executor is refused at its next call');
    $execute($going['id']);
    $ok($run($going['id'])['status'] === 'failed' && (int)$row(ChatApi::CHAT, $ca)['space_deal_id'] === $a, 'the run is closed by the observer, the chat stays with the service');
    $as($anna);
    $ok(!in_array((string)$a, array_column(Clients::profiles(), 'key'), true) && $code(fn() => Clients::open((string)$a)) === 404, 'the profile is gone');
    $params['client']['users'] = array_values(array_diff($params['client']['users'], [$vera]));
    $as($vera);
    $ok(Clients::open((string)$b) === (string)$b, 'taken off the list of the door: the service of his company lets him in');

    // ---------- the end of a trial access in the middle of a run ----------
    $guest = $person('Пробный');
    $phone($guest, '+7 000 777-00-01');
    $as(1);
    $invite = new AiClientInvite(['user_id' => $guest, 'until_at' => time() + 86400]);
    $ok($invite->save(), 'let in for a trial');
    $as($guest);
    $ok(Clients::open() === 'personal', 'the person comes in');
    $handed = $send();
    $own = (int)Space::current();
    $execute($handed['id']);
    $ok($run($handed['id'])['lease'] !== null && $bridge('agentStart', $handed['id']) !== [], 'his run is at the executor');
    $db->createCommand()->update(ClientInvites::TABLE, ['until_at' => time() - 1], ['id' => $invite->id])->execute();
    $as($guest);
    $ok($code(fn() => Clients::open((string)$own)) === 403 && $code(fn() => Clients::open()) === 403, 'the term is over: the door is closed at the next request');
    Space::enter($own);
    $ok($code(fn() => $send(['chatId' => $handed['chatId']])) === 403 && $code(fn() => ChatApi::chat($handed['chatId'])) === 403, 'no orders and no reading, also in a profile opened before');
    $execute($handed['id']);
    $ok(in_array($run($handed['id'])['status'], ChatApi::ACTIVE, true) && $bridge('agentHeartbeat', $handed['id']) !== [], 'the run the executor has goes on: the observer and the bridge serve it');
    $bridge('agentFinish', $handed['id'], ['text' => 'Готово, срок вышел']);
    $ok($run($handed['id'])['status'] === 'succeeded' && (new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $handed['chatId'], 'text' => 'Готово, срок вышел'])->exists(), 'and ends with its answer in the chat');
    $ok($code(fn() => $bridge('agentHeartbeat', $handed['id'])) === 403, 'after that its key opens nothing');
    $db->createCommand()->update(ClientInvites::TABLE, ['until_at' => time() + 86400], ['id' => $invite->id])->execute();
    $as($guest, $own);
    $ok(count(ChatApi::chat($handed['chatId'])['history']) === 2, 'the term is prolonged: his chats are where they were');
    $queued = $send(['chatId' => $handed['chatId']]);
    $as(1);
    $invite->delete();
    $execute($queued['id']);
    $ok($run($queued['id'])['status'] === 'failed' && (int)$run($queued['id'])['deliveries'] === 0, 'taken back: a run still waiting in the queue is not handed over');
    $params['client']['everyone'] = true;
    $as($guest);
    $ok(Clients::open() === (string)$own, '«for all» is a setting of its own');

    // ---------- the look of the studio ----------
    $lines = static fn(): int => (int)(new Query())->from(ClientView::TABLE)->count();
    $as($vera, $b);
    $ok($code(fn() => ClientView::chat($ca)) === 404 && $code(fn() => ClientView::chats($a)) === 404 && $lines() === 0, 'a client cannot look, whatever his number');
    $as($clerk);
    $ok($code(fn() => ClientView::chats($a)) === 403 && $code(fn() => ClientView::chat($ca)) === 403 && $code(fn() => ClientView::journal($a)) === 403 && $lines() === 0, 'an employee without the right — refused');
    $auth->assign($auth->getPermission(ClientView::PERMISSION), $clerk);
    $auth->invalidateCache();
    $as($clerk);
    $ok($code(fn() => ClientView::chat($ca)) === 404 && $lines() === 0, 'with the right, but without this service of the CRM — not found');
    $as(1);
    $list = ClientView::chats($a);
    $shown = ClientView::chat($ca);
    $ok(in_array($ca, array_column($list['chats'], 'id'), true) && array_column($list['projects'], 'id') === [$pa] && $shown['history'][0]['text'] === 'Смета на окна' && $shown['files'][0]['name'] === 'смета.txt', 'an administrator reads the conversation');
    $ok(ClientView::attachment($ca, $file)['content'] === 'вложение клиента' && ClientView::files($pa)[0]['path'] === 'смета.txt' && ClientView::draft($ca) !== [] && ClientView::read(null, 'смета.txt', $pa)['content'] === 'секрет клиента' && ClientView::read($ca, 'смета.txt')['content'] !== '', 'and the files');
    $journal = array_reverse(ClientView::journal($a));
    $ok(array_column($journal, 'what') === ['list', 'chat', 'attachment', 'files', 'files', 'file', 'file'] && array_unique(array_column($journal, 'user')) === [1] && $journal[2]['file'] === 'смета.txt' && $journal[1]['chat'] === $ca, 'every opening is written: who, what, which chat and file');
    $ok($code(fn() => ClientView::chat($studioRun['chatId'])) === 404 && $code(fn() => ClientView::files($studio)) === 404 && $code(fn() => $send(['chatId' => $ca, 'engine' => 'codex'])) === 404 && $code(fn() => ChatApi::chat($ca)) === 404, 'chats of the studio are not shown this way; writing for the client is impossible');
    $calls = count($asked);
    $db->createCommand('SAVEPOINT look')->execute();
    $broken = false;
    try {
        // The journal cannot be written (too long a kind of the opening): nothing may be shown.
        (new ReflectionMethod(ClientView::class, 'open'))->invoke(null, $a, str_repeat('x', 300), $row(ChatApi::CHAT, $ca));
    } catch (yii\db\Exception $e) {
        $broken = true;
    }
    $db->createCommand('ROLLBACK TO SAVEPOINT look')->execute();
    $ok($broken && count($asked) === $calls, 'a line that cannot be written stops the opening');

    // ---------- requests: the responsible and the limit of a day ----------
    $lead = static fn(): ?skeeks\cms\models\CmsLead => skeeks\cms\models\CmsLead::find()->andWhere(['like', 'source_ref', 'skeeks-ai:%', false])->orderBy(['id' => SORT_DESC])->one();
    $request = static fn(string $key) => ClientRequests::create(['kind' => 'access', 'key' => str_repeat($key, 16), 'consent' => ['accepted' => true, 'document' => 'https://skeeks-ai.ru/consent', 'version' => '1']]);
    $as($vera);
    $params['client']['requests'] = ['executor' => $clerk];
    $request('a');
    $ok($lead() !== null && (int)$lead()->executor_id !== $clerk, 'an employee who does not work with deals is not made responsible: the queue decides');
    $right = $auth->getPermission('cms/admin-lead');
    $auth->assign($right, $clerk);
    $auth->invalidateCache();
    $request('b');
    $ok((int)$lead()->executor_id === $clerk, 'the responsible of the settings');
    $today = (int)(new Query())->from('{{%cms_lead}}')->where(['like', 'source_ref', 'skeeks-ai:%', false])->andWhere(['>=', 'created_at', UnitAccount::parseDay(UnitAccount::format('Y-m-d', time()))])->count();
    $params['client']['requests'] = ['perDay' => $today, 'perPerson' => 100];
    $was = (int)$lead()->id;
    $ok($code(fn() => $request('c')) === 429 && $code(fn() => $request('b')) === 200 && (int)$lead()->id === $was, 'the common limit of a day; a repeat passes and makes nothing');
    unset($params['client']['requests']);

    // ---------- words ----------
    $ok(ClientText::technical('Исполнитель SkeekS AI не отвечает') && ClientText::technical('Vendor Strong завершил') && ClientText::technical('CRM отказала') && !ClientText::technical('Сделано на сайте: страница «CRM для бизнеса»') && !ClientText::technical('Читаю файл «claude.txt»'), 'technical words are told from names in quotes');
    foreach (UnitGate::REASONS as $reason) {
        if (ClientText::technical(UnitGate::text($reason, ['end' => time(), 'active' => 1], true))) {
            throw new RuntimeException('FAILED: words of ' . $reason);
        }
    }
    $ok(true, 'refusals by units are free of them');

    // ---------- the studio is as it was ----------
    $as(1);
    $state = ChatApi::chat($studioRun['chatId']);
    $ok($state['engine'] === 'codex' && isset($state['engines'], $state['engineTitles']) && $state['models']['codex'][0]['id'] === 'secret-fast' && ProjectRulesStore::forRun($studio)['globalRules'] === file_get_contents(dirname(__DIR__) . '/knowledge/AGENTS.md'), 'the window of an employee gets what it got, his runs — the rules of the studio');
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 1500) . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
    $auth->invalidateCache();
    proc_terminate($server);
    array_map('unlink', glob("$dir/*"));
    @rmdir($dir);
}
exit($exit);
