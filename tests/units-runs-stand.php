<?php
/**
 * Runs and the unit account of SkeekS AI (UnitGate, step У2-3; platform-plan crm/ai-units.md, sections 3.5, 4.3–4.5,
 * 5.2, 5.3, 6.1) on the local stand:
 *
 * - accounting off (params cmsAi.units.enabled): no account on chats and runs, nothing refused by the balance or the
 *   term, nothing debited, the window gets units = null;
 * - on: a chat gets its project's account (a chat created before — at its next run), a run copies it; the debit in
 *   ChatApi::finish by the executor's answer, once for a repeated answer; an answer the CRM could not save (refused
 *   three times) — no entry, refused once and then saved — one entry; a stop of a queued run — none, of a working one —
 *   its tokens; the reconciliation with the queue — by the rules of 3.5;
 * - acceptance: the order «repeat → limits → balance»; exhausted, reserved by working runs, term over, service
 *   suspended, not connected, a model without a rate — 429 with the texts of 6.1, nothing written, attachments never
 *   sent; a confirmation and the follow-up of a message added during a run are accepted at zero; the window and
 *   «Расход» show the balance, the term and the refusal in advance;
 * - two parallel parts: four processes send at once where the balance covers three (committed rows, removed after);
 * - after every scenario the sum of the journal equals the balance.
 *
 * Part one works in one transaction that is rolled back (jobs pushed there are never seen by the stand worker; the
 * executor address points nowhere). Needs the migrations m261221_180000 and m261221_200000 on the stand database.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/units-runs-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitGate;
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

// Child of part two: one first message at the common moment; prints the run or the refusal.
if (($argv[1] ?? '') === 'child') {
    [, , $tag, $startAt] = $argv;
    Yii::$app->set('jobs', $fakeQueue());
    time_sleep_until((float)$startAt);
    try {
        $run = ChatApi::send(['message' => 'Параллельно ' . $tag, 'clientKey' => 'units-par-' . $tag . '-' . bin2hex(random_bytes(6)), 'engine' => 'codex'], []);
        echo json_encode(['run' => $run['id'], 'chat' => $run['chatId']]);
    } catch (TooManyRequestsHttpException $e) {
        echo json_encode(['refused' => $e->getMessage()]);
    } catch (Throwable $e) {
        echo json_encode(['error' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_UNICODE);
    }
    exit(0);
}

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

$transaction = $db->beginTransaction();
$exit = 0;
try {
    // Nothing of user 1 is working (rolled back at the end): runs at once do not distort the reserve.
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => $now], ['status' => ChatApi::ACTIVE, 'created_by' => 1])->execute();
    $deal = $newDeal($now + 20 * $day);
    $account = UnitAccount::open($deal, 1);
    UnitAccount::grant($account, 1000000, UnitAccount::formKey(), ['termEnd' => $now + 20 * $day, 'tariff' => 'test', 'userId' => 1]);
    UnitAccount::bindProject($account, $site, 1);

    // ---------- accounting off: as before the account existed ----------
    $params['units']['enabled'] = false;
    $offEntries = count($entries($account));
    $sent = $send('Учёт выключен');
    $chatOff = (int)$sent['chatId'];
    $ok($chatRow($chatOff)['account_id'] === null && $run($sent['id'])['account_id'] === null, 'off: the chat and the run get no account');
    $ok($work((int)$sent['id'], ['text' => 'Ответ', 'usage' => $usage(100000, 50000, 2000)]) === ['done' => true]
        && (int)$run($sent['id'])['units'] === 125000 && count($entries($account)) === $offEntries, 'off: units of the run are counted, nothing is debited');
    $state = ChatApi::chat($chatOff);
    $ok(array_key_exists('units', $state) && $state['units'] === null && ChatApi::chat(null)['units'] === null && ChatApi::usage($chatOff)['units'] === null,
        'off: the window and «Расход» get units = null');
    $setBalance($account, 0);
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => $now - $day], ['id' => $deal])->execute();
    $sent = $send('Учёт выключен, юнитов нет и срок истёк', $chatOff, ['model' => 'units-free']);
    $ok(in_array($sent['status'], ChatApi::ACTIVE, true), 'off: a zero balance, a term over and a model without a rate refuse nothing');
    $offRun = (int)$sent['id'];
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => $now + 20 * $day], ['id' => $deal])->execute();
    $setBalance($account, 1000000);
    $ok($work($offRun, ['text' => 'Ответ', 'usage' => $usage(1000, 0, 100)]) === ['done' => true] && $debitOf($account, $offRun) === null,
        'off: a run accepted without accounting is never debited');

    // ---------- on: the account of the chat and the run ----------
    $params['units']['enabled'] = true;
    $sent = $send('Учёт включён');
    $chat = (int)$sent['chatId'];
    $first = (int)$sent['id'];
    $ok((int)$chatRow($chat)['account_id'] === $account && (int)$run($first)['account_id'] === $account, 'a new chat gets the project\'s account, its run copies it');
    $sent = $send('Старый чат', $chatOff);
    $ok((int)$chatRow($chatOff)['account_id'] === $account && (int)$run($sent['id'])['account_id'] === $account,
        'a chat created before accounting gets the account at its next run');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => $sent['id']])->execute();

    // The debit by the executor's answer: (50 000 × 2 + 50 000 × 0.1 + 2 000 × 10) = 125 000 units.
    $ok($work($first, ['text' => 'Ответ', 'usage' => $usage(100000, 50000, 2000)]) === ['done' => true], 'the answer is accepted');
    $debit = $debitOf($account, $first);
    $ok($debit !== null && (int)$debit['amount'] === -125000 && (int)$debit['balance_after'] === 875000 && (int)$debit['site_id'] === $site
        && (int)$debit['user_id'] === 1 && $debit['model'] === 'units-test' && $debit['rate_output'] === '10.000000' && (int)$debit['tokens_cached'] === 50000,
        'ChatApi::finish debits the run\'s account: −125 000, project, person, model, tokens and rates');
    $ok($bridge('agentFinish', $first, ['text' => 'Ответ ещё раз', 'usage' => $usage(900000, 0, 9000)]) === ['done' => true]
        && count(array_filter($entries($account), static fn($e) => $e['source'] === 'run:' . $first)) === 1 && $balance($account) === 875000,
        'a repeated answer of a closed run: no second debit');
    $adds($account);

    // An answer the CRM could not save: refused once, then saved — one debit (the refused one rolled back with its savepoint).
    $sent = $send('Ответ с эмодзи', $chat);
    $bridge('agentStart', (int)$sent['id']);
    $utf8(true);
    try {
        $refusal = $bridge('agentFinish', (int)$sent['id'], ['text' => 'Готово 👍', 'usage' => $usage(10000, 0, 1000)]);
    } finally {
        $utf8(false);
    }
    $ok($refusal === ['accepted' => false, 'retry' => true] && $debitOf($account, (int)$sent['id']) === null && $balance($account) === 875000,
        'an answer not saved: no debit while the run stays open');
    $ok($bridge('agentFinish', (int)$sent['id'], ['text' => 'Готово 👍', 'usage' => $usage(10000, 0, 1000)]) === ['done' => true]
        && (int)$debitOf($account, (int)$sent['id'])['amount'] === -30000 && $balance($account) === 845000, 'the same answer saved: one debit of 30 000');
    // Refused three times: closed with «CRM не смогла сохранить ответ…» — no entry.
    $sent = $send('Ответ, который не сохранить', $chat);
    $bridge('agentStart', (int)$sent['id']);
    $utf8(true);
    try {
        for ($i = 0; $i < RunBridge::ANSWER_REFUSALS; $i++) {
            $last = $bridge('agentFinish', (int)$sent['id'], ['text' => 'Готово 👍', 'usage' => $usage(10000, 0, 1000)]);
        }
    } finally {
        $utf8(false);
    }
    $r = $run((int)$sent['id']);
    $ok($last === ['done' => true] && $r['status'] === 'failed' && $r['units_basis'] === 'unsaved' && (int)$r['tokens_input'] === 10000
        && $debitOf($account, (int)$r['id']) === null && $balance($account) === 845000, 'an answer refused three times: the run is closed without a debit');
    $adds($account);

    // Stop: a queued run never started — no entry; a working run stopped — its tokens.
    $sent = $send('Остановить в очереди', $chat);
    ChatApi::cancel($chat, (int)$sent['id']);
    $r = $run((int)$sent['id']);
    $ok($r['status'] === 'canceled' && $r['units_basis'] === 'not_started' && $debitOf($account, (int)$r['id']) === null, 'a queued run stopped: no entry');
    $sent = $send('Остановить в работе', $chat);
    $bridge('agentStart', (int)$sent['id']);
    ChatApi::cancel($chat, (int)$sent['id']);
    $ok($bridge('agentFinish', (int)$sent['id'], ['text' => 'Остановлено.', 'canceled' => true, 'usage' => $usage(20000, 0, 0)]) === ['done' => true]
        && $run((int)$sent['id'])['status'] === 'canceled' && (int)$debitOf($account, (int)$sent['id'])['amount'] === -40000 && $balance($account) === 805000,
        'a working run stopped by a person: debited by what the executor reported (40 000)');

    // The reconciliation with the queue: a run lost by the queue after it worked — its tokens; before it started — nothing.
    $sent = $send('Потерян после работы', $chat);
    $lost = (int)$sent['id'];
    ChatApi::event($run($lost), 'started', 'Начинаю работу.');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'running', 'job_run_id' => null, 'created_at' => time() - 600, 'tokens_input' => 5000,
        'tokens_output' => 500, 'model' => 'units-test', 'model_calls' => 1], ['id' => $lost])->execute();
    ChatApi::chat($chat);
    $ok($run($lost)['status'] === 'failed' && (int)$debitOf($account, $lost)['amount'] === -15000 && $balance($account) === 790000,
        'the reconciliation closes a lost run that worked and debits its tokens (15 000)');
    $sent = $send('Потерян до начала', $chat);
    $db->createCommand()->update(ChatApi::RUN, ['job_run_id' => null, 'created_at' => time() - 600], ['id' => $sent['id']])->execute();
    ChatApi::chat($chat);
    $ok($run((int)$sent['id'])['status'] === 'failed' && $debitOf($account, (int)$sent['id']) === null && $balance($account) === 790000,
        'the reconciliation closes a lost run that never started: no entry');
    $adds($account);

    // The window and «Расход»: balance, term and nothing refused.
    $state = ChatApi::chat($chat)['units'];
    $ok($state['connected'] === true && $state['balance'] === 790000 && $state['granted'] === 1000000 && $state['refusal'] === null
        && $state['termEnd'] === UnitAccount::termEnd(UnitAccount::find($account)) && $state['termEndText'] === UnitGate::date($state['termEnd']),
        'the chat state carries the balance, the term and no refusal');
    $u = ChatApi::usage($chat)['units'];
    $ok($u['balance'] === 790000 && $u['granted'] === 1000000 && $u['spent'] === 210000, '«Расход»: balance, granted and spent in the term (210 000)');

    // ---------- acceptance ----------
    // Exhausted: refused, nothing written, attachments never sent (the executor is nowhere: a sent file would fail otherwise).
    $queue = Yii::$app->jobs;
    $setBalance($account, 0);
    $before = $snapshot($queue);
    $text = $refused(fn() => $send('При нуле', $chat, [], [['name' => 'a.txt', 'bytes' => 'abc']]));
    $ok($text === UnitGate::text('exhausted'), 'zero balance: «Юниты услуги SkeekS AI закончились…» (existing chat, with a file): ' . $text);
    $ok($refused(fn() => $send('При нуле, новый чат', null, [], [['name' => 'a.txt', 'bytes' => 'abc']])) === UnitGate::text('exhausted'),
        'zero balance: a new chat is refused too');
    $ok($snapshot($queue) === $before, 'a refused order writes no chat, message, run, attachment or job');
    $state = ChatApi::chat($chat)['units'];
    $ok($state['reason'] === 'exhausted' && $state['refusal'] === UnitGate::text('exhausted') && UnitGate::state($site, null, 'codex', '')['reason'] === 'exhausted',
        'the window knows the refusal before the message is written');
    $setBalance($account, -5000);
    $ok($refused(fn() => $send('В долгу', $chat)) === UnitGate::text('exhausted'), 'a debt: refused as exhausted');

    // At zero: a repeat of an accepted message gets its run; a confirmation and a follow-up are accepted and debited.
    $repeatKey = $key();
    $setBalance($account, 1000000);
    $accepted = ChatApi::send(['message' => 'Принятое', 'clientKey' => $repeatKey, 'chatId' => $chat], []);
    $setBalance($account, 0);
    $ok(ChatApi::send(['message' => 'Принятое', 'clientKey' => $repeatKey, 'chatId' => $chat], [])['id'] === $accepted['id'],
        'zero balance: a repeat of an accepted message returns its run');
    $pendingId = bin2hex(random_bytes(8));
    $ok($work((int)$accepted['id'], ['text' => 'Подтвердите', 'pending' => ['id' => $pendingId, 'tool' => 'cms_task_create', 'args' => []],
        'usage' => $usage(1000, 0, 100)]) === ['done' => true], 'the run asks for a confirmation');
    $confirmed = ChatApi::confirm($chat, $pendingId);
    $ok(in_array($confirmed['status'], ChatApi::ACTIVE, true) && (int)$run($confirmed['id'])['account_id'] === $account,
        'zero balance: a confirmation is accepted on the chat\'s account');
    $bridge('agentStart', (int)$confirmed['id']);
    ChatApi::steer($chat, (int)$confirmed['id'], 'Ещё одно');
    $ok($bridge('agentFinish', (int)$confirmed['id'], ['text' => 'Сделано', 'usage' => $usage(2000, 0, 0)]) === ['done' => true]
        && (int)$debitOf($account, (int)$confirmed['id'])['amount'] === -4000, 'the confirmation is debited by its own tokens');
    $follow = (new Query())->from(ChatApi::RUN)->where(['chat_id' => $chat])->orderBy(['id' => SORT_DESC])->one();
    $ok((int)$follow['id'] > (int)$confirmed['id'] && in_array($follow['status'], ChatApi::ACTIVE, true) && (int)$follow['account_id'] === $account,
        'below zero: the follow-up of a message added during the run is accepted on the account');
    $ok($work((int)$follow['id'], ['text' => 'Учёл', 'usage' => $usage(500, 0, 50)]) === ['done' => true]
        && (int)$debitOf($account, (int)$follow['id'])['amount'] === -1500 && $balance($account) === -8500,
        'the follow-up is debited: 0 − 3 000 − 4 000 − 1 500, the balance goes below zero');
    $adds($account);

    // The order «repeat → limits → balance»: a spent limit names itself first.
    $params['limits'] = ['user' => ['parallel' => 1]];
    $busy = (new Query())->from(ChatApi::RUN)->where(['created_by' => 1, 'status' => ChatApi::ACTIVE])->count();
    if ((int)$busy === 0) {
        $setBalance($account, 1000000);
        $held = $send('Держит лимит', $chat);
        $setBalance($account, 0);
    }
    $text = (string)$refused(fn() => $send('Лимит и ноль'));
    $ok(str_contains($text, 'предел одновременных (1)'), 'limits before the balance: ' . $text);
    $params['limits'] = [];
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['status' => ChatApi::ACTIVE, 'created_by' => 1])->execute();

    // Reserved by working runs: 200 000 left, one run working (estimate 250 000) — refused; 300 000 — accepted.
    $setBalance($account, 200000);
    $working = $send('Идёт', $chat);
    $ok($refused(fn() => $send('Ещё одно')) === UnitGate::text('reserved', ['active' => 1]), 'the balance minus one working run\'s estimate ≤ 0: «хватает только на … (1)»');
    $ok(str_contains(UnitGate::text('reserved', ['active' => 2]), 'уже выполняются (2)'), 'the number of working runs is in the text');
    $setBalance($account, 300000);
    $other = $send('Теперь можно');
    $ok(in_array($other['status'], ChatApi::ACTIVE, true), '300 000 − 250 000 > 0: accepted');
    $params['units']['runEstimate'] = ['codex' => 400000];
    $ok(UnitGate::estimate('codex') === 400000 && UnitGate::estimate('claude-kimi') === UnitGate::RUN_ESTIMATE
        && $refused(fn() => $send('Оценка движка')) === UnitGate::text('reserved', ['active' => 2]), 'the estimate is a parameter of the profile');
    unset($params['units']['runEstimate']);
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => [$working['id'], $other['id']]])->execute();
    $setBalance($account, 1000000);

    // The term over, the service switched off, a model without a rate.
    $end = $now - 3 * $day;
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => $end], ['id' => $deal])->execute();
    $text = $refused(fn() => $send('Срок истёк', $chat));
    $ok($text === UnitGate::text('expired', ['end' => $end]) && str_contains($text, 'закончился ' . UnitGate::date($end) . ', неизрасходованные юниты сгорели'),
        'a term over: «Срок услуги SkeekS AI закончился …» before the burn: ' . $text);
    $ok(UnitGate::date((int)strtotime('2026-12-20 12:00'), (int)strtotime('2026-12-21')) === '20 декабря'
        && UnitGate::date((int)strtotime('2025-12-20 12:00'), (int)strtotime('2026-12-21')) === '20 декабря 2025', 'dates of the texts');
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => $now + 20 * $day, 'is_active' => 0], ['id' => $deal])->execute();
    $ok($refused(fn() => $send('Услуга выключена', $chat)) === UnitGate::text('suspended'), 'a service switched off: refused');
    $db->createCommand()->update('{{%cms_deal}}', ['is_active' => 1], ['id' => $deal])->execute();
    $ok($refused(fn() => $send('Модель без цены', $chat, ['model' => 'units-free'])) === UnitGate::text('unpriced'), 'a model without a rate: refused');
    $params['engineModels']['codex'] = '';
    $ok($refused(fn() => $send('Модель по умолчанию без цены', $chat)) === UnitGate::text('unpriced'), 'the default model unknown: refused');
    $params['engineModels']['codex'] = 'units-test';

    // Not connected: a project without a service refuses a new chat; a chat keeps the account it got.
    UnitAccount::unbindProject($account, $site);
    $ok($refused(fn() => $send('Без услуги')) === UnitGate::text('not_connected') && UnitGate::state($site, null, 'codex', '')['connected'] === false,
        'a project without a service: «не подключена услуга SkeekS AI»');
    $kept = $send('Чат со счётом', $chat);
    $ok((int)$run($kept['id'])['account_id'] === $account, 'a chat keeps its account when the project is unbound (the run spends from it)');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => $kept['id']])->execute();
    $db->createCommand()->update(ChatApi::CHAT, ['account_id' => 999999999], ['id' => $chat])->execute();
    $ok($refused(fn() => $send('Счёт пропал', $chat)) === UnitGate::text('not_connected'), 'an account that is gone: not connected');
    $adds($account);

    // A run whose account is gone is closed without a debit, never refused.
    $db->createCommand()->update(ChatApi::CHAT, ['account_id' => $account], ['id' => $chat])->execute();
    UnitAccount::bindProject($account, $site, 1);
    $sent = $send('Счёт удалён во время работы', $chat);
    $db->createCommand()->update(ChatApi::RUN, ['account_id' => 999999999], ['id' => $sent['id']])->execute();
    $ok($work((int)$sent['id'], ['text' => 'Ответ', 'usage' => $usage(1000, 0, 100)]) === ['done' => true] && $run($sent['id'])['status'] === 'succeeded',
        'a run whose account is gone: the answer is saved, nothing debited');
    $adds($account);

    // Pictures of the executor's shared generator (agentFinish.usage.images, cms_ai_run.images): units by tokens plus
    // pictures × perImage (100 000 by default), the number in the journal; without the field (an older executor) — 0.
    $setBalance($account, 2000000);
    // The recalculation tells an unsaved answer by its message within the run's seconds: the unsaved ones above end first.
    sleep(1);
    $pictures = static fn(array $answer) => $work((int)$send('Картинки', $chat)['id'], $answer) === ['done' => true]
        ? (new Query())->from(ChatApi::RUN)->where(['chat_id' => $chat])->orderBy(['id' => SORT_DESC])->one() : null;
    $r = $pictures(['text' => 'Две картинки', 'usage' => ['images' => 2] + $usage(10000, 0, 1000)]);
    $debit = $debitOf($account, (int)$r['id']);
    $ok((int)$r['images'] === 2 && (int)$r['units'] === 30000 + 200000 && $r['units_basis'] === 'tokens'
        && (int)$debit['amount'] === -230000 && (int)$debit['images'] === 2, 'two pictures: 30 000 by tokens + 2 × 100 000, the journal keeps images = 2');
    $sent = $send('Картинка и остановка', $chat);
    $bridge('agentStart', (int)$sent['id']);
    ChatApi::cancel($chat, (int)$sent['id']);
    $ok($bridge('agentFinish', (int)$sent['id'], ['text' => 'Остановлено.', 'canceled' => true, 'usage' => ['images' => 1] + $usage(10000, 0, 1000)]) === ['done' => true]
        && (int)$run((int)$sent['id'])['images'] === 1 && (int)$debitOf($account, (int)$sent['id'])['amount'] === -130000,
        'a run stopped after a picture: the picture is debited with its tokens (130 000)');
    $ok($bridge('agentFinish', (int)$sent['id'], ['text' => 'Остановлено.', 'canceled' => true, 'usage' => ['images' => 1] + $usage(10000, 0, 1000)]) === ['done' => true]
        && count(array_filter($entries($account), static fn($e) => $e['source'] === 'run:' . $sent['id'])) === 1,
        'the same answer handed over again: no second debit of the picture');
    $r = $pictures(['text' => 'Без поля', 'usage' => $usage(10000, 0, 1000)]);
    $ok((int)$r['images'] === 0 && (int)$r['units'] === 30000 && (int)$debitOf($account, (int)$r['id'])['images'] === 0,
        'an executor without the field: 0 pictures, units by tokens only');
    $r = $pictures(['text' => 'Странное число', 'usage' => ['images' => 10 ** 9] + $usage(10000, 0, 1000)]);
    $setBalance($account, 2000000);
    $odd = $pictures(['text' => 'Не число', 'usage' => ['images' => 'много'] + $usage(10000, 0, 1000)]);
    $negative = $pictures(['text' => 'Меньше нуля', 'usage' => ['images' => -3] + $usage(10000, 0, 1000)]);
    $ok((int)$r['images'] === RunBridge::MAX_IMAGES && (int)$odd['images'] === 0 && (int)$negative['images'] === 0 && $odd['status'] === 'succeeded',
        'the number is an integer up to ' . RunBridge::MAX_IMAGES . ' (clamped, the answer is never refused); not a number or below zero — 0');
    // The recalculation reads the saved number: the same units as at closing.
    $withPictures = (new Query())->from(ChatApi::RUN)->where(['chat_id' => $chat])->andWhere(['>', 'images', 0])->select('id')->column();
    $before = (new Query())->from(ChatApi::RUN)->where(['id' => $withPictures])->select('units')->indexBy('id')->column();
    $db->createCommand()->update(ChatApi::RUN, ['units' => null, 'units_basis' => null], ['id' => $withPictures])->execute();
    $controller = new skeeks\cms\ai\service\console\UnitsController('cms-ai-units', Yii::$app);
    $controller->apply = true;
    ob_start();
    $controller->actionRecalc();
    ob_end_clean();
    $after = (new Query())->from(ChatApi::RUN)->where(['id' => $withPictures])->select('units')->indexBy('id')->column();
    $ok(count($withPictures) === 3 && $after == $before && (int)$after[array_key_first($after)] === 230000,
        'cms-ai-units/recalc counts the saved pictures: the same units as at closing (' . implode(', ', $after) . ')');
    $adds($account);
    echo "part one: $checks checks\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
    $exit = 1;
} finally {
    if ($db->getTransaction()) {
        $transaction->rollBack();
    }
}

// Part two: four first messages at once from four processes where the balance covers three (600 000, estimate 250 000:
// 600 000 > 0, 350 000 > 0, 100 000 > 0, then −150 000). Committed rows, removed at the end.
if ($exit === 0) {
    $deal = $account = null;
    $chats = [];
    try {
        $deal = $newDeal($now + 20 * $day);
        $account = UnitAccount::open($deal);
        UnitAccount::grant($account, 600000, UnitAccount::formKey(), ['termEnd' => $now + 20 * $day]);
        UnitAccount::bindProject($account, $site);
        $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()],
            ['status' => ChatApi::ACTIVE, 'account_id' => $account])->execute();
        $procs = $pipes = [];
        $startAt = (string)(microtime(true) + 8);
        foreach (['a', 'b', 'c', 'd'] as $tag) {
            $procs[] = proc_open([PHP_BINARY, __FILE__, 'child', $tag, $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
            $pipes[] = $p;
        }
        $results = [];
        foreach ($procs as $i => $proc) {
            $out = stream_get_contents($pipes[$i][1]);
            $err = stream_get_contents($pipes[$i][2]);
            $code = proc_close($proc);
            $results[] = json_decode((string)$out, true) ?: ['error' => trim($out . ' ' . $err) . " (exit $code)"];
        }
        foreach ($results as $r) {
            if (isset($r['chat'])) {
                $chats[] = (int)$r['chat'];
            }
        }
        $errors = array_filter(array_column($results, 'error'));
        $ok($errors === [], 'four processes sent without errors: ' . implode('; ', $errors));
        $acceptedRuns = array_column($results, 'run');
        $refusals = array_column($results, 'refused');
        $times = (new Query())->from(ChatApi::RUN)->where(['id' => $acceptedRuns])->select('MIN(created_at)')->scalar();
        $ok((int)$times >= (int)$startAt, 'the messages were sent together after the common start');
        $ok(count($acceptedRuns) === 3 && count($refusals) === 1 && $refusals[0] === UnitGate::text('reserved', ['active' => 3]),
            'four messages at once where the balance covers three: three accepted, one refused («… выполняются (3)»): ' . json_encode($results, JSON_UNESCAPED_UNICODE));
        $ok((int)(new Query())->from(ChatApi::RUN)->where(['account_id' => $account, 'status' => ChatApi::ACTIVE])->count() === 3,
            'three runs of the account are working');
        $ok(UnitAccount::reconcile($account) === [], 'the journal of the parallel account adds up');
    } catch (Throwable $error) {
        fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
        $exit = 1;
    } finally {
        $chats = array_unique(array_merge($chats, $account ? array_map('intval', (new Query())->from(ChatApi::CHAT)->where(['account_id' => $account])->select('id')->column()) : []));
        foreach ($chats as $chatId) {
            ChatApi::remove($chatId);
        }
        if ($account) {
            $db->createCommand()->delete(UnitAccount::ENTRY, ['account_id' => $account])->execute();
            $db->createCommand()->delete(UnitAccount::PROJECT, ['account_id' => $account])->execute();
            $db->createCommand()->delete(UnitAccount::ACCOUNT, ['id' => $account])->execute();
        }
        if ($deal) {
            $db->createCommand()->delete('{{%cms_deal}}', ['id' => $deal])->execute();
        }
    }
}
if ($exit === 0) {
    echo "OK: $checks checks — accounting off changes nothing; the chat and run get the project's account (an older chat at its next run); "
        . "a debit at closing, none for a repeated answer, one after a refused-then-saved answer, none after three refusals; a stop "
        . "and the reconciliation by the rules of 3.5; refusals: exhausted, debt, reserved by working runs, the estimate by profile, "
        . "term over, service off, model without a rate, not connected, nothing written and no file sent; a repeat, a confirmation "
        . "and a follow-up pass at zero; limits before the balance; the window and «Расход»; four processes at once — three accepted; "
        . "the journal adds up.\n";
}
exit($exit);
