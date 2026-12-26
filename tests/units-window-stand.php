<?php
/**
 * What the chat window of SkeekS AI gets with the unit account (step У2-5; platform-plan crm/ai-units.md, 6.1, 6.2),
 * on the local stand, in one transaction that is rolled back:
 *
 * - accounting off (params cmsAi.units.enabled): the chat state, the answer's figures, the context and «Расход» have
 *   exactly the keys they had before the account — tokens for everybody, no units;
 * - on: units for everybody under the answer and in «Расход» (by models, projects, chats), «≈» for runs counted by time,
 *   a run without units (no rate for its model) marked, not a zero; tokens, the model's code and the price only for an
 *   administrator (PERMISSION_ROLE_ADMIN_ACCESS) — an employee with cmsAi/use and no administrator right gets them in no
 *   answer (chat state, events, usage), the context only in shares;
 * - the state of the account: the warning below the threshold (warnShare of the granted) and before the end of the term
 *   (warnDays), none while refused; the link to the service card for an administrator only; numbers as in the window.
 *
 * The employee: an active user of the stand without the administrator right, given cmsAi/use and the codex profile
 * inside the transaction (SKEEKS_AI_EMPLOYEE=<id> to choose one).
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/units-window-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitGate;
use skeeks\cms\ai\service\UnitNotice;
use yii\db\Query;
use yii\web\TooManyRequestsHttpException;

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
if (Yii::$app->db->getTableSchema(ChatApi::RUN, true)->getColumn('account_id') === null) {
    throw new RuntimeException('Apply the migration m261221_200000 on the stand first.');
}

// The same params in every process: a priced test model (2 / 0.1 / 10 USD per million) as the codex default, a model
// without a rate, no limits, the executor nowhere.
$params = &Yii::$app->params['cmsAi'];
$params['executorUrl'] = 'http://127.0.0.1:18795';
$params['limits'] = [];
$params['models']['units-test'] = ['title' => 'Проверка юнитов', 'engine' => 'codex', 'input' => 2, 'cached' => 0.1, 'output' => 10];
$params['models']['units-free'] = ['title' => 'Без цены', 'engine' => 'codex'];
$params['engineModels']['codex'] = 'units-test';
$params['units'] = ['enabled' => true];
$fakeQueue = static fn() => new class {
    public array $pushed = [];
    public function push(string $type, array $payload, array $options = []): object
    {
        $this->pushed[] = [$type, $payload];
        // Unique per process: cms_ai_run.job_run_id is unique.
        return (object)['id' => 960000000 + getmypid() % 10000 * 1000 + count($this->pushed)];
    }
    public function cancel($job, $userId = null): void
    {
    }
};

$db = Yii::$app->db;
$site = (int)Yii::$app->skeeks->site->id;
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks) {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
};
$refused = static function (callable $call): ?string {
    try {
        $call();
    } catch (TooManyRequestsHttpException $e) {
        return $e->getMessage();
    }
    return null;
};
$key = static fn() => 'units-runs-' . bin2hex(random_bytes(10));
$send = static function (string $text, ?int $chatId = null, array $extra = [], array $files = []) use ($key): array {
    return ChatApi::send(['message' => $text, 'clientKey' => $key()] + ($chatId ? ['chatId' => $chatId] : ['engine' => 'codex']) + $extra, $files);
};
$run = static fn(int $id): array => ChatApi::findRun($id);
$chatRow = static fn(int $id): array => (new Query())->from(ChatApi::CHAT)->where(['id' => $id])->one();
$lease = str_repeat('u', 40);
$bridge = static function (string $op, int $runId, array $fields = []) use ($db, $lease): array {
    $r = ChatApi::findRun($runId);
    if ($r['lease'] !== $lease) {
        $db->createCommand()->update(ChatApi::RUN, ['lease' => $lease], ['id' => $runId])->execute();
    }
    ChatApi::lock((int)$r['chat_id']);
    $chat = (new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->one();
    return RunBridge::handle($op, $chat, ['run' => $runId, 'lease' => $lease] + $fields);
};
$usage = static fn(int $input, int $cached, int $output) => ['input' => $input, 'cached' => $cached, 'output' => $output, 'calls' => 2, 'tools' => 1, 'model' => ''];
// The executor's work on a run: started, then its answer with usage.
$work = static function (int $runId, array $answer) use ($bridge): array {
    $bridge('agentStart', $runId);
    return $bridge('agentFinish', $runId, $answer);
};
$entries = static fn(int $account) => (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $account])->orderBy('id')->all();
$debitOf = static fn(int $account, int $runId) => UnitAccount::entry($account, 'run:' . $runId);
$balance = static fn(int $account) => (int)UnitAccount::find($account)['balance'];
$adds = static function (int $account) use ($ok, $entries, $balance): void {
    $ok(UnitAccount::reconcile($account) === [] && array_sum(array_map('intval', array_column($entries($account), 'amount'))) === $balance($account),
        'the sum of the journal equals the balance');
};
$setBalance = static function (int $account, int $target) use ($balance): void {
    $delta = $target - $balance($account);
    if ($delta !== 0) {
        UnitAccount::adjust($account, $delta, UnitAccount::formKey(), 'Проверка: остаток ' . $target, 1);
    }
};
$count = static fn(string $table) => (int)(new Query())->from($table)->count();
$snapshot = static fn(object $queue) => [$count(ChatApi::CHAT), $count(ChatApi::MESSAGE), $count(ChatApi::RUN), $count(ChatApi::ATTACHMENT),
    $count('{{%cms_job_run}}'), count($queue->pushed ?? [])];
$utf8 = static fn(bool $on) => $db->createCommand($on ? 'SET NAMES utf8' : 'SET NAMES utf8mb4')->execute();
$template = (new Query())->from('{{%cms_deal}}')->orderBy(['id' => SORT_ASC])->one();
$newDeal = static function (?int $end) use ($db, $template): int {
    $row = array_diff_key($template, ['id' => true]);
    $row['name'] = 'Проверка юнитов SkeekS AI';
    $row['end_at'] = $end;
    $row['is_active'] = 1;
    $db->createCommand()->insert('{{%cms_deal}}', $row)->execute();
    return (int)$db->lastInsertID;
};
if ((new Query())->from(UnitAccount::PROJECT)->where(['site_id' => $site])->exists()) {
    throw new RuntimeException("The project (site $site) of the stand is already bound to an account: the test needs it free.");
}
$now = time();
$day = 86400;


$admin = \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS;
$auth = Yii::$app->authManager;
$as = static function (int $userId): void {
    Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne($userId));
};
$employee = (int)(getenv('SKEEKS_AI_EMPLOYEE') ?: 0);
if (!$employee) {
    foreach ((new Query())->from('{{%cms_user}}')->where(['is_active' => 1])->andWhere(['>', 'id', 1])->select('id')->orderBy('id')->limit(500)->column() as $id) {
        if (!$auth->checkAccess((int)$id, $admin) && !$auth->checkAccess((int)$id, AiAccess::PERMISSION)) {
            $employee = (int)$id;
            break;
        }
    }
}
if (!$employee || $auth->checkAccess($employee, $admin)) {
    throw new RuntimeException('No employee without the administrator right on this stand.');
}
// Distinctive figures: none of them may reach the employee in any answer.
// Input, output, cached, their sum under the answer, the context size.
$secret = ['7654321', '98765', '1234567', '7753086', '61873'];
$leaks = static function ($data) use ($secret): array {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    return array_values(array_filter($secret, static fn($s) => str_contains($json, $s)));
};
$rowKeys = ['runs', 'input', 'cached', 'output', 'cost', 'unpriced', 'units', 'unitsUnknown', 'seconds'];
$stateKeys = ['chatId', 'title', 'engine', 'engines', 'models', 'model', 'effort', 'engineEfforts', 'engineTitles', 'setupNotice', 'limitNotice', 'engineLimits', 'approval', 'actions', 'project', 'projectNotice', 'moving', 'movingTo',
    'units', 'record', 'history', 'files', 'pending', 'proposal', 'memoryProposal', 'brief', 'run', 'events', 'steps', 'runStats', 'context', 'lastEventId', 'resume', 'modelHints'];
$sorted = static function (array $keys): array {
    sort($keys);
    return $keys;
};
$hasTokens = static fn(array $usage): bool => isset($usage['mine']['input'], $usage['mine']['cost']) || array_key_exists('cost', $usage['mine']);

$transaction = $db->beginTransaction();
$exit = 0;
try {
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => $now], ['status' => ChatApi::ACTIVE])->execute();
    // Through the manager: it keeps the user's assignments in memory (rolled back with the transaction).
    foreach ([AiAccess::PERMISSION, AiAccess::ENGINE_PERMISSION_PREFIX . 'codex'] as $item) {
        $auth->assign($auth->getPermission($item), $employee);
    }
    $as($employee);
    $ok(AiAccess::allowed() && in_array('codex', ChatApi::engines($employee), true) && !Yii::$app->user->can($admin),
        "the employee $employee has SkeekS AI and codex, not the administrator right");
    $deal = $newDeal($now + 20 * $day);
    $account = UnitAccount::open($deal, 1);
    UnitAccount::grant($account, 100000000, UnitAccount::formKey(), ['termEnd' => $now + 20 * $day, 'tariff' => 'test', 'userId' => 1]);
    UnitAccount::bindProject($account, $site, 1);
    // The context of the last call (61 873 tokens; the stand's codex window 272 000; rules 30 000 characters ≈ 10 000 tokens).
    $answer = ['text' => 'Ответ', 'usage' => ['context' => ['lastInput' => 61873, 'lastCached' => 4321, 'window' => 200000, 'parts' => ['rules' => 30000]]]
        + $usage(7654321, 1234567, 98765)];

    // ---------- accounting off: everything as before the account, tokens for everybody ----------
    $params['units']['enabled'] = false;
    $offChats = [];
    foreach ([1, $employee] as $user) {
        $as($user);
        $sent = $send('Учёт выключен');
        $work((int)$sent['id'], $answer);
        $offChats[$user] = (int)$sent['chatId'];
        $state = ChatApi::chat((int)$sent['chatId']);
        $stat = array_values((array)$state['runStats'])[0];
        $ok($sorted(array_keys($state)) === $sorted(array_merge($stateKeys, array_keys(\skeeks\cms\ai\service\Workspace::chatState(['workspace_changed' => null, 'workspace_state' => null]))))
            && $state['units'] === null, "off, user $user: the chat state has the keys it had, units = null");
        $ok($sorted(array_keys($stat)) === $sorted(['tokens', 'cached', 'seconds', 'cost', 'model']) && $stat['tokens'] === 7654321 + 98765,
            "off, user $user: the answer's figures are tokens, cache, time, price and model, as before");
        $ok(($state['context']['used'] ?? null) === 61873 && !isset($state['context']['hidden']), "off, user $user: the context in tokens ");
        $u = ChatApi::usage((int)$sent['chatId']);
        $ok(!array_key_exists('unitsEnabled', $u) && !array_key_exists('tokens', $u) && $u['units'] === null
            && $sorted(array_keys($u['chat'])) === $sorted($rowKeys) && $sorted(array_keys($u['mine'])) === $sorted($rowKeys)
            && $sorted(array_keys($u['mineByModel'][0])) === $sorted(array_merge($rowKeys, ['model', 'title'])), "off, user $user: «Расход» as before");
        $ok(ChatApi::chat(null)['units'] === null, "off, user $user: a new chat gets units = null");
    }
    $as($employee);
    $ok($leaks(ChatApi::chat($offChats[$employee])) === ['1234567', '7753086', '61873'] && $leaks(ChatApi::usage($offChats[$employee])) === ['7654321', '98765', '1234567'],
        'off: the employee sees tokens as before (under the answer, the context, «Расход»)');

    // ---------- on: units for everybody, tokens only for the administrator ----------
    $params['units']['enabled'] = true;
    $chats = [];
    foreach ([1, $employee] as $user) {
        $as($user);
        $sent = $send('Учёт включён');
        $chats[$user] = (int)$sent['chatId'];
        $events = ChatApi::events($chats[$user], 0);
        $work((int)$sent['id'], $answer);
        $events2 = ChatApi::events($chats[$user], 0);
        $ok($leaks([$events, $events2]) === [], "on, user $user: events carry no tokens");
        // Counted by time: the run worked (calls) but reported no tokens.
        $sent = $send('Без токенов', $chats[$user]);
        $work((int)$sent['id'], ['text' => 'Ответ', 'usage' => $usage(0, 0, 0)]);
    }
    // A picture in the progress: its line ends with the tokens of the generator (skeeks-ai-runner), only for the administrator.
    $ready = 'Картинка готова за 54 с: interior.png · 1086×1448 · 2,5 МБ';
    $tail = '; токены генератора: 115718 вх. (из кеша 103316) / 526 вых.';
    foreach ([[1, true, true], [$employee, true, false], [$employee, false, true]] as [$user, $enabled, $seen]) {
        $params['units']['enabled'] = $enabled;
        $as($user);
        $sent = $send('Картинка');
        $bridge('agentStart', (int)$sent['id']);
        $bridge('agentEvent', (int)$sent['id'], ['type' => 'tool', 'text' => $ready . $tail]);
        $bridge('agentEvent', (int)$sent['id'], ['type' => 'tool', 'text' => 'Читаю; токены генератора — тема задачи']);
        $expected = [$ready . ($seen ? $tail : ''), 'Читаю; токены генератора — тема задачи'];
        $texts = static fn(array $events) => array_column(array_values(array_filter($events, static fn($e) => $e['type'] === 'tool')), 'text');
        $live = $texts(ChatApi::events((int)$sent['chatId'], 0)['events']);
        $opened = $texts(ChatApi::chat((int)$sent['chatId'])['events']);
        $bridge('agentFinish', (int)$sent['id'], $answer);
        $steps = array_merge(...array_values((array)ChatApi::chat((int)$sent['chatId'])['steps']));
        $ok($live === $expected && $opened === $expected && array_values(array_intersect($steps, array_merge($expected, [$ready . $tail]))) === $expected,
            ($enabled ? 'on' : 'off') . ", user $user: the generator's tokens are " . ($seen ? 'shown' : 'cut') . ' in the live progress, the opened chat and the finished steps');
    }
    $params['units']['enabled'] = true;
    // A run accepted with accounting off on a model without a rate, answered with accounting on: no units.
    $as($employee);
    $params['units']['enabled'] = false;
    $sent = $send('Модель без цены', $chats[$employee], ['model' => 'units-free']);
    $params['units']['enabled'] = true;
    $work((int)$sent['id'], ['text' => 'Ответ', 'usage' => $usage(1000, 0, 100)]);
    $unpriced = (int)$run((int)$sent['id'])['message_id'];

    $as($employee);
    $state = ChatApi::chat($chats[$employee]);
    $stats = (array)$state['runStats'];
    ksort($stats);
    $stats = array_values($stats);
    $ok(count($stats) === 3, 'on, employee: three answers with figures');
    $ok(array_reduce($stats, static fn($c, $s) => $c && $sorted(array_keys($s)) === $sorted(['seconds', 'units', 'unitsEstimated', 'unitsUnknown']), true),
        'on, employee: the answer\'s figures are time and units only — no tokens, cache, price or model');
    $ok($stats[0]['units'] === (int)$run((int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $chats[$employee]])->min('id'))['units']
        && $stats[0]['units'] > 0 && !$stats[0]['unitsEstimated'] && !$stats[0]['unitsUnknown'], 'on, employee: units of the answer by tokens');
    $ok($stats[1]['unitsEstimated'] && $stats[1]['units'] > 0 && !$stats[1]['unitsUnknown'], 'on, employee: an answer counted by time is marked «≈»');
    $ok($state['runStats']->{$unpriced}['unitsUnknown'] === true && $state['runStats']->{$unpriced}['units'] === 0,
        'on, employee: an answer without units (no rate) is marked, not a zero');
    $ok(($state['context']['hidden'] ?? false) === true && !isset($state['context']['used']) && !isset($state['context']['model'])
        && !isset($state['context']['window']) && array_reduce($state['context']['parts'], static fn($c, $p) => $c && !isset($p['tokens']), true)
        && $state['context']['percent'] === 31 && $state['context']['parts'][0]['share'] === 16.2, 'on, employee: the context in shares only (31 % of the window the engine has told, rules 16,2 %)');
    $u = ChatApi::usage($chats[$employee]);
    $ok($u['unitsEnabled'] === true && $u['tokens'] === false && !isset($u['account']) && !isset($u['accountByUser']), 'on, employee: «Расход» in units, no account');
    $rows = array_merge([$u['chat'], $u['mine']], $u['mineByModel'], $u['mineByChat'], $u['mineByProject']);
    $ok(array_reduce($rows, static fn($c, $r) => $c && !array_intersect(array_keys($r), ['input', 'cached', 'output', 'cost', 'unpriced', 'model']), true),
        'on, employee: no row of «Расход» has tokens, the price or the model\'s code');
    $ok($u['chat']['units'] > 0 && $u['chat']['unitsEstimated'] === 1 && $u['chat']['unitsUnknown'] === 1 && $u['chat']['runs'] === 3,
        'on, employee: the chat in units, one counted by time, one without units');
    $ok(isset($u['mineByModel'][0]['title']) && $u['units']['balance'] === UnitGate::summary($account)['balance'], 'on, employee: by models with titles; the balance');
    $ok($leaks([ChatApi::chat($chats[$employee]), ChatApi::chat(null), $u, ChatApi::events($chats[$employee], 0)]) === [],
        'on, employee: the token figures reach no answer (chat state, new chat, «Расход», events)');

    $as(1);
    $state = ChatApi::chat($chats[1]);
    $stat = (array)$state['runStats'];
    ksort($stat);
    $stat = reset($stat);
    $ok($stat['tokens'] === 7654321 + 98765 && $stat['cached'] === 1234567 && array_key_exists('cost', $stat) && $stat['model'] !== null && $stat['units'] > 0,
        'on, administrator: units and, next to them, tokens, cache, price and model');
    $ok(isset($state['context']['used']), 'on, administrator: the context in tokens');
    $u = ChatApi::usage($chats[1]);
    $ok($u['tokens'] === true && isset($u['mine']['input'], $u['mineByModel'][0]['model']) && isset($u['account'], $u['accountByUser']) && $u['mine']['units'] > 0,
        'on, administrator: «Расход» in units with tokens and the whole account');

    // ---------- the state of the account: warnings, refusal, link, numbers ----------
    $ok(UnitNotice::number(950) === '950' && UnitNotice::number(33000) === '33 тыс.' && UnitNotice::number(8400000) === '8,4 млн'
        && UnitNotice::number(10000000) === '10 млн' && UnitNotice::number(-120000) === '−120 тыс.' && UnitNotice::number(1650000) === '1,7 млн',
        'numbers as the window writes them');
    $termText = UnitGate::date($now + 20 * $day);
    // The chat's model back to the priced default (its last message chose the model without a rate).
    $db->createCommand()->update(ChatApi::CHAT, ['model' => null], ['id' => $chats[$employee]])->execute();
    // A profile with a single model offers no choice and the window sends that model: the refusal is for it, not for the
    // profile's default (without a rate here).
    $as($employee);
    $saved = $params;
    foreach ($params['models'] as $id => &$model) {
        if (($model['engine'] ?? '') === 'codex' && $id !== 'units-test') {
            $model['hidden'] = true;
        }
    }
    unset($model, $params['engineModels']['codex']);
    $ok(UnitGate::refusal($site, null, 'codex', '')['reason'] === 'unpriced' && ChatApi::chat($chats[$employee])['units']['reason'] === null,
        'a profile with one model: the state is counted for that model, not for the default without a rate');
    $params = $saved;
    $as($employee);
    $setBalance($account, 15000000);
    $s = ChatApi::chat($chats[$employee])['units'];
    $ok($s['refusal'] === null && $s['warning'] === 'Осталось 15 млн юнитов из 100 млн. Срок услуги — до ' . $termText . '.' && $s['serviceLink'] === null,
        'below 20 % of the granted: the warning line; no link for the employee: ' . $s['warning']);
    $setBalance($account, 25000000);
    $ok(ChatApi::chat($chats[$employee])['units']['warning'] === null, 'above 20 %: no warning');
    $params['units']['warnShare'] = 0.3;
    $ok(str_starts_with((string)ChatApi::chat($chats[$employee])['units']['warning'], 'Осталось 25 млн юнитов из 100 млн.'), 'the threshold is a parameter (warnShare)');
    unset($params['units']['warnShare']);
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => $now + 2 * $day], ['id' => $deal])->execute();
    $end2 = UnitGate::date($now + 2 * $day);
    $ok(ChatApi::chat($chats[$employee])['units']['warning'] === 'Услуга SkeekS AI действует до ' . $end2 . ', неизрасходованные юниты сгорят.',
        'three days before the end: the burn warning');
    $setBalance($account, 10000000);
    $ok(ChatApi::chat($chats[$employee])['units']['warning'] === 'Осталось 10 млн юнитов из 100 млн. Услуга SkeekS AI действует до ' . $end2 . ', неизрасходованные юниты сгорят.',
        'both: the remainder, then the burn');
    $params['units']['warnDays'] = 1;
    $ok(ChatApi::chat($chats[$employee])['units']['warning'] === 'Осталось 10 млн юнитов из 100 млн. Срок услуги — до ' . $end2 . '.', 'the days are a parameter (warnDays)');
    unset($params['units']['warnDays']);
    $setBalance($account, 0);
    $s = ChatApi::chat($chats[$employee])['units'];
    $ok($s['reason'] === 'exhausted' && $s['refusal'] === UnitGate::text('exhausted') && $s['warning'] === null && $s['serviceLink'] === null,
        'zero: the refusal in advance, no warning, no link for the employee');
    $before = $snapshot((object)[]);
    $ok($refused(static fn() => $send('При нуле', $chats[$employee], [], [['name' => 'a.txt', 'bytes' => 'abc']])) === UnitGate::text('exhausted')
        && $snapshot((object)[]) === $before, 'zero: the message is refused with the same text, nothing written, the file not sent');
    $as(1);
    $s = ChatApi::chat($chats[1])['units'];
    $ok($s['reason'] === 'exhausted' && is_array($s['serviceLink']) && str_contains($s['serviceLink']['url'], (string)$deal), 'zero: the administrator gets the link to the service');
    $setBalance($account, -120000);
    $s = ChatApi::chat($chats[1])['units'];
    $ok($s['balance'] === -120000 && $s['reason'] === 'exhausted', 'a debt: the balance below zero reaches the window');
    $adds($account);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
}
if ($exit === 0) {
    echo "OK: $checks checks — accounting off: the window's answers as before, tokens for everybody; on: units under the answer and in "
        . "«Расход» for everybody, «≈» by time, no units marked; tokens, model and price only for the administrator, none in any answer "
        . "of the employee $employee; warnings by the thresholds, the refusal in advance and at sending, the link for the administrator.\n";
}
exit($exit);
