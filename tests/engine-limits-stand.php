<?php
/**
 * Limits of the engines' connections (EngineLimits) in process on the local stand: what of the executor's report is believed, two periods, a report
 * that is older than the kept one, a repeated delivery, a period that is over; a refusal closes the connection until its time, refuses new
 * orders and confirmations and closes the waiting ones without the executor and without units; words for an employee and for a client;
 * warnings to administrators once in a period; the block of the section and its button for administrators only.
 *
 * No model and no executor of the stand: a local listener counts what would have been handed over. One transaction, rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/engine-limits-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientText;
use skeeks\cms\ai\service\EngineLimits;
use skeeks\cms\ai\service\EngineLimitsView;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use yii\db\Connection;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

$dir = sys_get_temp_dir() . '/skeeks-ai-limits-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
file_put_contents("$dir/router.php", <<<'PHP'
<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST') { file_put_contents(getenv('FAKE_DIR') . '/log', "x\n", FILE_APPEND); http_response_code(202); }
echo '{"accepted":true}';
return true;
PHP);
$port = 18792;
$server = proc_open(['php', '-S', "127.0.0.1:$port", "$dir/router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_DIR' => $dir, 'PATH' => getenv('PATH')]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$params['executorUrl'] = "http://127.0.0.1:$port";
$params['runTiming'] = ['observeSeconds' => 3600];
$params['engineTitles'] = ['codex' => 'Основной', 'claude' => 'Запасной'];
$posts = static fn(): int => is_file("$dir/log") ? count(file("$dir/log")) : 0;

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
    $text = '';
    try {
        $call();
    } catch (yii\web\HttpException $e) {
        $text = $e->getMessage();
        return $e->statusCode;
    }
    return 200;
};
$send = static fn(array $data = []): array => ChatApi::send($data + ['message' => 'Напиши текст', 'engine' => 'codex', 'clientKey' => 'limits-' . bin2hex(random_bytes(9))], []);
$run = static fn(int $id): array => ChatApi::findRun($id);
$execute = static function (int $id) use ($db, $run): void {
    [$user, $space] = [Yii::$app->user->identity, Space::current()];
    Yii::$app->user->setIdentity(null);
    Space::enter(null);
    $job = (int)$run($id)['job_run_id'];
    $db->createCommand()->update('{{%cms_job_run}}', ['available_at' => time() - 1], ['id' => $job])->execute();
    Yii::$app->jobRunner->execute($job);
    Yii::$app->user->setIdentity($user);
    Space::enter($space);
};
/** The end of a run as the bridge takes it: inside a transaction, the limits after its commit ($end — what happens to it). */
$finish = static function (int $id, array $fields, string $end = Connection::EVENT_COMMIT_TRANSACTION) use ($db, $run): array {
    $r = $run($id);
    [$user, $space] = [Yii::$app->user->identity, Space::current()];
    Space::enter(null);
    Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne((int)$r['created_by']));
    ChatApi::lock((int)$r['chat_id']);
    $result = RunBridge::handle('agentFinish', (new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->one(), $fields + ['run' => $id, 'lease' => $r['lease']]);
    $db->trigger($end);
    Yii::$app->user->setIdentity($user);
    Space::enter($space);
    return $result;
};
$rows = static fn(): array => (new Query())->from(EngineLimits::TABLE)->orderBy(['engine' => SORT_ASC, 'period' => SORT_ASC])->all();
$row = static fn(string $engine, int $period): ?array => (new Query())->from(EngineLimits::TABLE)->where(['engine' => $engine, 'period' => $period])->one() ?: null;
$clear = static function () use ($db): void {
    $db->createCommand()->delete(EngineLimits::TABLE)->execute();
    $db->createCommand()->delete(EngineLimits::LOG)->execute();
};
$until = static fn(string $engine = 'codex', string $model = '', ?int $at = null): ?int => EngineLimits::ban($engine, $model, $at)['until'] ?? null;
$log = static fn(string $event): array => (new Query())->from(EngineLimits::LOG)->where(['event' => $event])->orderBy('id')->all();
$told = static fn(string $kind): int => (int)(new Query())->from('{{%cms_web_notify}}')->where(['kind' => $kind])->count('DISTINCT [[event_key]]');
$last = static fn(int $chat): string => (string)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat, 'role' => 'assistant'])->orderBy(['id' => SORT_DESC])->select('text')->scalar();
$now = time();
$w = static fn(int $window, $used, ?int $resets, ?int $at = null, array $more = []): array => ['window' => $window, 'usedPercent' => $used, 'resetsAt' => $resets, 'at' => $at ?? $now] + $more;
$exit = 0;
try {
    $clear();
    // ---------- what is believed ----------
    EngineLimits::record('codex', [$w(300, 41.26, $now + 3600), $w(10080, 12, null)], null);
    $ok(count($rows()) === 2 && $row('codex', 300)['used_percent'] === '41.3' && (int)$row('codex', 300)['resets_at'] === $now + 3600 && $row('codex', 10080)['resets_at'] === null, 'two periods of a connection are kept apart; an unknown end stays unknown');
    foreach ([['window' => '300'] + $w(300, 5, null), $w(0, 5, null), $w(-5, 5, null), $w(600000, 5, null), ['window' => 300.0] + $w(300, 5, null), $w(60, '55', null), $w(60, 101, null), $w(60, -1, null), $w(60, null, null), $w(60, NAN, null),
        ['at' => null] + $w(60, 5, null), $w(60, 5, null, $now + 4000), $w(60, 5, null, $now - 200000), $w(60, 5, null, $now * 1000), 'x', null, $w(60, 5, null, null, ['engine' => 'nobody']), $w(60, 5, null, null, ['engine' => ['codex']]), $w(60, 5, null, null, ['engine' => "codex' OR 1"])] as $i => $bad) {
        EngineLimits::record('codex', [$bad], null);
        if (count($rows()) !== 2) {
            throw new RuntimeException("FAILED: rubbish $i was kept: " . json_encode($rows()));
        }
    }
    $ok(true, 'rubbish of any field, an unknown connection and a strange time are left out');
    foreach (['x', 5, null, ['a' => ['b']], (object)[]] as $bad) {
        EngineLimits::record('codex', $bad, $bad === 5 ? 'x' : null);
    }
    EngineLimits::record('unknown', [$w(60, 5, null)], ['resetsAt' => null]);
    $ok(count($rows()) === 2, 'neither a list nor a known connection: nothing is kept, nothing breaks');
    EngineLimits::record('codex', array_map(static fn(int $i): array => $w(1000 + $i, 5, null), range(1, 40)), null);
    $ok(count($rows()) === 14, 'no more than twelve periods of one report');
    $clear();
    EngineLimits::record('codex', [$w(300, 5, $now + 90000), $w(60, 5, $now - 9000), $w(61, 5, 5)], null);
    $ok(array_column($rows(), 'resets_at') === [null, null, null], 'an end outside of its period is not believed, the per cent is');
    $clear();
    EngineLimits::record('codex', [$w(300, 40, $now + 3600), $w(300, 5, null, null, ['engine' => 'claude'])], null);
    $ok($row('codex', 300)['used_percent'] === '40.0' && $row('claude', 300)['used_percent'] === '5.0', 'a report about another connection goes to it');

    // ---------- older, repeated, over ----------
    EngineLimits::record('codex', [$w(300, 20, $now + 3000, $now - 600)], null);
    $ok($row('codex', 300)['used_percent'] === '40.0' && (int)$row('codex', 300)['received_at'] === $now, 'an older report does not replace a newer one');
    $before = $rows();
    EngineLimits::record('codex', [$w(300, 40, $now + 3600)], null);
    $ok($rows() === $before, 'the same report again changes nothing');
    EngineLimits::record('codex', [$w(300, 44, $now + 3600), $w(300, 43, $now + 3600, $now - 5)], null);
    $ok($row('codex', 300)['used_percent'] === '44.0', 'one period twice in a report: the later one');
    $of = static fn(int $at): array => array_column(EngineLimits::overview($at), null, 'engine');
    $ok($of($now)['codex']['windows'][0]['used'] === 44.0 && $of($now + 3601)['codex']['windows'][0]['used'] === null && $of($now + 3601)['codex']['windows'][0]['receivedAt'] === $now, 'when the period is over the former per cent is not shown as the present one');
    $clear();
    EngineLimits::record('codex', [$w(300, 40, null)], null);
    $ok($of($now + 299 * 60)['codex']['windows'][0]['used'] === 40.0 && $of($now + 301 * 60)['codex']['windows'][0]['used'] === null, 'without a known end a report is out of date after a whole period');
    $ok($of($now)['claude']['windows'] === [] && $of($now)['claude']['spent'] === [], 'no report — no figures');
    EngineLimits::record('codex', [$w(10080, 7, null, $now + 299)], null, [], false, $now + 301 * 60);
    $ok($row('codex', 300) === null, 'a period the provider does not count any more leaves when it is over');
    $ok(EngineLimits::periodTitle(300) === '5 часов' && EngineLimits::periodTitle(10080) === 'Неделя' && EngineLimits::periodTitle(43200) === '30 дней' && EngineLimits::periodTitle(90) === '90 минут', 'names of periods');

    // ---------- warnings ----------
    $clear();
    $low = $told(EngineLimits::KIND_LOW);
    $spent = $told(EngineLimits::KIND_SPENT);
    EngineLimits::record('codex', [$w(300, 79.9, $now + 3600)], null);
    $ok($told(EngineLimits::KIND_LOW) === $low, 'below the threshold nobody is told');
    EngineLimits::record('codex', [$w(300, 80, $now + 3600)], null);
    EngineLimits::record('codex', [$w(300, 91, $now + 3615)], null);
    $ok($told(EngineLimits::KIND_LOW) === $low + 1, 'the threshold: once in a period, however many reports there are');
    $people = (new Query())->from('{{%cms_web_notify}}')->where(['kind' => EngineLimits::KIND_LOW])->orderBy(['id' => SORT_DESC])->limit(50)->all();
    $admins = EngineLimits::administrators();
    $ok($people && $admins && !array_filter($admins, static fn(int $id): bool => !Yii::$app->authManager->checkAccess($id, skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) && !array_diff(array_map('intval', array_column($people, 'cms_user_id')), $admins) && str_contains($people[0]['name'], '«Основной» (5 часов) израсходован на 80 %'), 'administrators only, with the connection, the period and the per cent');
    EngineLimits::record('codex', [$w(10080, 85, $now + 500000)], null);
    $ok($told(EngineLimits::KIND_LOW) === $low + 2, 'another period — a warning of its own');
    EngineLimits::record('codex', [$w(300, 82, $now + 21600, $now + 3700)], null, [], false, $now + 3700);
    $ok($told(EngineLimits::KIND_LOW) === $low + 3, 'the next period — again');
    EngineLimits::record('codex', [$w(300, 100, $now + 21600, $now + 3800)], null, [], false, $now + 3800);
    EngineLimits::record('codex', [$w(300, 100, $now + 21600, $now + 3900)], ['resetsAt' => $now + 21600], [], false, $now + 3900);
    EngineLimits::record('codex', null, ['resetsAt' => $now + 21600], [], false, $now + 3950);
    $ok($told(EngineLimits::KIND_SPENT) === $spent + 1 && $told(EngineLimits::KIND_LOW) === $low + 3, 'a spent limit is another message, told once: the period and the refusal are one trouble');
    $clear();
    foreach ([0, 2000, 4000] as $later) {
        EngineLimits::record('codex', null, ['resetsAt' => null], [], false, $now + $later);
    }
    $ok($told(EngineLimits::KIND_SPENT) === $spent + 2, 'refusals without a time every half an hour — one message');
    $params['engineLimits'] = ['warnPercent' => 0];
    $clear();
    EngineLimits::record('codex', [$w(300, 99, $now + 3600)], null);
    $ok($told(EngineLimits::KIND_LOW) === $low + 3, 'the warning is switched off by the setting');
    $params['engineLimits'] = ['warnPercent' => 50];
    EngineLimits::record('codex', [$w(300, 51, $now + 3600, $now + 60)], null, [], false, $now + 60);
    $ok($told(EngineLimits::KIND_LOW) === $low + 4, 'and its threshold is a setting');
    $params['engineLimits'] = ['warnPercent' => 'много'];
    $ok(EngineLimits::warnPercent() === 80.0, 'rubbish in the setting — the default');
    unset($params['engineLimits']);

    // ---------- the gate ----------
    $clear();
    EngineLimits::record('codex', [$w(300, 100, $now + 3600)], null);
    $ok($until() === null, 'a full period alone closes nothing: only a refusal does');
    EngineLimits::record('codex', null, ['resetsAt' => $now + 3600]);
    $ok($until() === $now + 3600 && $until('codex', 'secret-fast') === $now + 3600 && $until('codex', '', $now + 3600) === null && $until('claude') === null, 'a refusal closes its own connection with all its models until the time it named; another connection is not touched');
    $spentBefore = $told(EngineLimits::KIND_SPENT);
    EngineLimits::record('codex', null, ['resetsAt' => null], ['id' => 7, 'delivered_at' => $now - 5]);
    $ok($until() === $now + 3600 && count($log('refused')) === 1 && $told(EngineLimits::KIND_SPENT) === $spentBefore, 'one more refusal, without a time: the known time stays, one line of the journal, nobody is told again');
    EngineLimits::record('codex', [$w(300, 100, $now + 3600, $now + 60)], null, [], false, $now + 60);
    EngineLimits::record('codex', null, null, ['delivered_at' => $now + 30], true, $now + 60);
    $ok($until() !== null, 'a run that worked does not open it while a period is full');
    EngineLimits::record('codex', [$w(300, 5, $now + 3600, $now - 60)], null, [], false, $now + 60);
    $ok($until() !== null, 'nor does a report older than the refusal');
    EngineLimits::record('codex', [$w(300, 3, $now + 18000, $now + 60)], null, [], false, $now + 60);
    $ok($until() === null && count($log('opened')) === 1, 'a newer report below 100 % opens it');
    EngineLimits::record('codex', null, ['resetsAt' => $now + 3600]);
    EngineLimits::record('codex', null, null, ['delivered_at' => $now - 100], true, $now + 60);
    $ok($until() !== null, 'a run begun before the refusal proves nothing against a time the provider named');
    EngineLimits::record('codex', null, null, ['delivered_at' => $now + 30], true, $now + 60);
    $ok($until() === null, 'a run begun after it that worked opens it');
    EngineLimits::record('codex', null, ['resetsAt' => null]);
    EngineLimits::record('codex', null, null, ['delivered_at' => $now - 100], true);
    $ok($until() === null, 'closed by guess: any run that worked opens it');
    foreach ([null, 5, 'завтра', $now - 10, $now + 60 * 86400, $now * 1000] as $bad) {
        $clear();
        EngineLimits::record('codex', null, ['resetsAt' => $bad]);
        if (abs($until() - time() - 1800) > 2) {
            throw new RuntimeException('FAILED: the time of a refusal ' . json_encode($bad));
        }
    }
    $ok(true, 'an unknown time, one of the past or beyond a month — half an hour');

    // ---------- one model ----------
    $scope = ['resetsAt' => $now + 3600, 'scope' => 'model'];
    $clear();
    EngineLimits::record('codex', [$w(300, 3, $now + 9000)], $scope, ['model' => 'chosen']);
    $ok($until('codex', 'chosen') === $now + 3600 && $until() === null && $until('codex', 'secret-fast') === null && $until('claude') === null, 'a limit of the chosen model closes it alone: not the default one, not another, not another connection; 3 % of the connection say nothing against it');
    EngineLimits::record('codex', [$w(300, 4, $now + 9000, $now + 6)], null, ['delivered_at' => $now + 5, 'model' => 'other'], true, $now + 9);
    $ok($until('codex', 'chosen') !== null, 'neither a report of the connection nor a run on another model opens it');
    EngineLimits::record('codex', null, null, ['delivered_at' => $now + 5, 'model' => 'chosen'], true, $now + 9);
    $ok($until('codex', 'chosen') === null, 'a run on this one does');
    $clear();
    $spentBefore = $told(EngineLimits::KIND_SPENT);
    EngineLimits::record('codex', null, $scope, ['model' => null, 'used' => 'named-by-engine']);
    $ok($until('codex', 'named-by-engine') === $now + 3600 && $until() === $now + 3600 && $until('codex', 'chosen') === null, 'no model in the chat: the one the engine has named and every chat without a choice');
    EngineLimits::record('codex', null, $scope, ['model' => 'named-by-engine']);
    $ok($until() === $now + 3600 && count($log('refused')) === 1 && $told(EngineLimits::KIND_SPENT) === $spentBefore + 1, 'the same model refused by its name: the same closing, told once');
    EngineLimits::record('codex', null, null, ['delivered_at' => $now + 5, 'used' => 'named-by-engine'], true, $now + 9);
    $ok($until() === null && $until('codex', 'named-by-engine') === null, 'a run without a choice opens it');
    $models = $params['engineModels'];
    foreach ([null, '', 5, ['x'], "a b\n"] as $bad) {
        $clear();
        $params['engineModels'] = [];
        EngineLimits::record('codex', null, $scope, ['model' => '', 'used' => $bad]);
        $title = EngineLimits::overview($now)[0]['spent'][0]['model'] ?? null;
        if ($until() !== $now + 3600 || $until('codex', 'chosen') !== null || $title !== 'по умолчанию') {
            throw new RuntimeException('FAILED: a default model nobody has named ' . json_encode([$bad, $title]));
        }
    }
    EngineLimits::record('codex', null, null, ['delivered_at' => $now + 5, 'model' => ''], true, $now + 9);
    $ok($until() === null, 'a default model nobody has named: chats without a choice wait, a chosen model works, the next run without a choice opens it');
    $params['engineModels'] = $models;
    foreach ([null, 'connection', ['model'], true, 'Model'] as $bad) {
        $clear();
        EngineLimits::record('codex', null, ['resetsAt' => $now + 3600, 'scope' => $bad], ['model' => 'chosen']);
        if ($until('codex', 'other') !== $now + 3600) {
            throw new RuntimeException('FAILED: another scope ' . json_encode($bad));
        }
    }
    $ok(true, 'any other scope: the whole connection');

    // ---------- lifted by an administrator ----------
    $clear();
    $ok(EngineLimits::lift('codex', 1) === false && $log('lifted') === [], 'nothing closed — nothing to lift, nothing in the journal');
    EngineLimits::record('codex', null, ['resetsAt' => $now + 3600]);
    $ok(EngineLimits::lift('codex', 1) && $until() === null && [(int)$log('lifted')[0]['user_id'], $log('lifted')[0]['engine']] === [1, 'codex'], 'lifted at once, who and when is in the journal');
    $at = (int)$log('lifted')[0]['created_at'];
    $spentBefore = $told(EngineLimits::KIND_SPENT);
    EngineLimits::record('codex', null, ['resetsAt' => $now + 3600], ['delivered_at' => $at - 40], false, $at + 10);
    $ok($until() === null && $told(EngineLimits::KIND_SPENT) === $spentBefore, 'a late refusal of a run begun before that does not close it again and is not told');
    EngineLimits::record('codex', null, ['resetsAt' => $now + 3600], ['delivered_at' => $at + 5], false, $at + 10);
    $ok($until() === $now + 3600 && $told(EngineLimits::KIND_SPENT) === $spentBefore + 1, 'the refusal of a run begun after it is a new one, told once');

    // ---------- an employee ----------
    $studioPays = $service(null, 1, 'Услуга студии');
    $db->createCommand()->delete(UnitAccount::PROJECT, ['site_id' => (int)Yii::$app->skeeks->site->id])->execute();
    UnitAccount::bindProject((int)UnitCrm::account($studioPays)['id'], (int)Yii::$app->skeeks->site->id);
    foreach (['codex', 'claude'] as $engine) {
        $name = AiAccess::enginePermission($engine);
        Yii::$app->authManager->getPermission($name) || Yii::$app->authManager->add(Yii::$app->authManager->createPermission($name));
        Yii::$app->authManager->checkAccess(1, $name) || Yii::$app->authManager->assign(Yii::$app->authManager->getPermission($name), 1);
    }
    Yii::$app->authManager->invalidateCache();
    $as(1);
    $clear();
    $first = $send();
    $chat = $first['chatId'];
    $execute($first['id']);
    $ok($posts() === 1 && $run($first['id'])['lease'] !== null, 'an open connection: the order is handed over');
    $resets = $now + 7200;
    $finish($first['id'], ['failed' => true, 'text' => 'Лимит подключения этого движка исчерпан.', 'limits' => [$w(300, 100, $resets)], 'limitReached' => ['resetsAt' => $resets]], Connection::EVENT_ROLLBACK_TRANSACTION);
    $ok($run($first['id'])['status'] === 'failed' && $rows() === [], 'the limits wait for the commit of the answer; a rollback keeps nothing');
    $db->trigger(Connection::EVENT_COMMIT_TRANSACTION);
    $ok($rows() === [], 'and nothing of it is left for the next commit');
    $second = $send(['chatId' => $chat]);
    $waiting = $send();
    $waiting2 = $send();
    $execute($second['id']);
    $finish($second['id'], ['failed' => true, 'text' => 'Лимит подключения этого движка исчерпан.', 'limits' => [$w(300, 100, $resets)], 'limitReached' => ['resetsAt' => $resets]]);
    $ok($until() === $resets && $run($second['id'])['status'] === 'failed' && $last($chat) === EngineLimits::refusal($run($second['id'])) && str_contains($last($chat), 'Лимит подключения «Основной» исчерпан') && str_contains($last($chat), 'с другим движком: «Запасной»'), 'the refusal of a run: an administrator reads the reason, the time and what else works: ' . $last($chat));
    $ok($finish($second['id'], ['failed' => true, 'text' => 'x', 'limitReached' => ['resetsAt' => $resets + 60]]) === ['done' => true] && $until() === $resets && count($rows()) === 2, 'a repeated delivery of the same end changes nothing');
    $messages = (int)(new Query())->from(ChatApi::MESSAGE)->count();
    $when = EngineLimits::when($resets);
    $ok($code(fn() => $send(['chatId' => $chat])) === 429 && str_contains($text, '«Основной» исчерпан') && str_contains($text, $when) && $code(fn() => $send()) === 429 && (int)(new Query())->from(ChatApi::MESSAGE)->count() === $messages, 'a new order is refused with the time and leaves nothing behind');
    $sent = $posts();
    $balance = (int)UnitCrm::account($studioPays)['balance'];
    $execute($waiting['id']);
    $r = $run($waiting['id']);
    $execute($waiting2['id']);
    $ok($run($waiting2['id'])['status'] === 'failed' && $r['status'] === 'failed' && $posts() === $sent && (int)$r['units'] === 0 && (int)$run($waiting2['id'])['units'] === 0 && (int)UnitCrm::account($studioPays)['balance'] === $balance && str_contains($last($waiting['chatId']), $when), 'both orders that waited are closed with the same words: the executor is not asked, no units are spent');
    $other = $send(['engine' => 'claude']);
    $execute($other['id']);
    $ok($posts() === $sent + 1, 'another connection works');
    $state = ChatApi::chat($chat);
    $limits = (array)$state['engineLimits'];
    $ok(array_keys($limits) === ['codex'] && $limits['codex']['text'] === EngineLimits::refusal($run($second['id'])) && abs($limits['codex']['left'] - ($resets - time())) <= 1 && $state['limitNotice'] === null && $state['units']['refusal'] === null, 'the window knows it in advance, apart from the balance of units');
    $ok(array_keys((array)ChatApi::blank()['engineLimits']) === ['codex'] && (array)ChatApi::chat($other['chatId'])['engineLimits'] === [], 'a new chat knows it by connection, a chat of another connection has nothing to say');
    $pending = ['id' => 'p1', 'messageId' => (int)$run($second['id'])['message_id'], 'tool' => 'cms_task_create', 'args' => [], 'target' => ['kind' => 'crm', 'origin' => 'http://localhost:8080', 'url' => 'http://localhost:8080']];
    $db->createCommand()->update(ChatApi::CHAT, ['pending' => json_encode($pending)], ['id' => $chat])->execute();
    $status = $code(fn() => ChatApi::confirm($chat, 'p1'));
    $ok($status === 429 && (new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->select('pending')->scalar() !== null, "a confirmation is refused as well and the action keeps waiting ($status $text)");
    $db->createCommand()->update(EngineLimits::TABLE, ['resets_at' => time() - 1], ['engine' => 'codex', 'period' => 0])->execute();
    $third = $send(['chatId' => $chat]);
    $execute($third['id']);
    $ok($posts() === $sent + 2 && (array)ChatApi::chat($chat)['engineLimits'] === [], 'after the time the connection takes orders by itself');

    // In the middle of the work: the draft is kept and said, the usage is counted.
    $clear();
    $db->createCommand()->update(ChatApi::RUN, ['state' => json_encode(['workspace' => ['files' => 2]])], ['id' => $third['id']])->execute();
    ChatApi::event($run($third['id']), 'started', 'Начинаю работу.');
    $finish($third['id'], ['failed' => true, 'text' => 'x', 'usage' => ['input' => 90000, 'cached' => 0, 'output' => 5000, 'calls' => 3], 'limitReached' => ['resetsAt' => $resets, 'scope' => 'model']]);
    $ok((int)$run($third['id'])['units'] > 0 && str_contains($last($chat), 'Лимит модели «Vendor Fast» исчерпан') && str_contains($last($chat), 'сохранено в черновике'), 'refused in the middle: the usage is counted, the draft is kept');
    $ok(array_keys((array)ChatApi::chat($chat)['engineLimits']) === ['codex|', 'codex|secret-fast'], 'the window gets the closed model only');

    // An employee who is no administrator: no reason and no figures.
    $clerk = $person('Клерк', true);
    foreach ([AiAccess::PERMISSION, AiAccess::enginePermission('codex')] as $name) {
        Yii::$app->authManager->getPermission($name) || Yii::$app->authManager->add(Yii::$app->authManager->createPermission($name));
        Yii::$app->authManager->assign(Yii::$app->authManager->getPermission($name), $clerk);
    }
    Yii::$app->authManager->invalidateCache();
    $as($clerk);
    $clear();
    $order = $send();
    $execute($order['id']);
    $finish($order['id'], ['failed' => true, 'text' => 'Лимит подключения этого движка исчерпан: 100 %.', 'limits' => [$w(300, 100, $resets)], 'limitReached' => ['resetsAt' => $resets]]);
    $ok($last($order['chatId']) === 'Движок «Основной» временно не принимает поручения. Попробуйте снова ' . $when . '.' && $code(fn() => $send()) === 429 && $text === $last($order['chatId']), 'an employee: which engine and when, no reason, nothing he may not choose: ' . $text);

    // ---------- a client ----------
    [$anna, $boris] = [$person('Анна'), $person('Борис')];
    $first = $company('Ромашка', [$anna]);
    $a = $service($first, null, 'SkeekS AI Ромашки');
    $openType();
    $params['client']['users'] = [$anna];
    $as($anna, $a);
    $clear();
    $order = $send(['engine' => null, 'model' => 'fast']);
    $execute($order['id']);
    $finish($order['id'], ['failed' => true, 'text' => 'Codex: usage limit reached', 'limitReached' => ['resetsAt' => null]]);
    $said = $last($order['chatId']);
    $ok(str_contains($said, 'временно не принимает поручения. Попробуйте снова после ') && !ClientText::technical($said) && !preg_match('/подписк|лимит|%|Основной|codex/iu', $said), 'a client reads only when to come back: ' . $said);
    $state = ChatApi::chat($order['chatId']);
    $limits = (array)$state['engineLimits'];
    $all = json_encode([$state, ChatApi::blank(), ChatApi::events($order['chatId'], 0)], JSON_UNESCAPED_UNICODE);
    $ok(array_keys($limits) === ['fast', 'standard'] && !preg_match('/codex|claude|Основной|Запасной|подписк|usedPercent|лимит\\p{L}* подключ|limit reached|Vendor/iu', $all), 'no answer of the API to him has the engine, the reason or the figures');
    $ok($code(fn() => $send(['chatId' => $order['chatId'], 'engine' => null, 'model' => 'fast'])) === 429 && $text === $limits['fast']['text'] && $code(fn() => $send(['engine' => null, 'model' => 'strong'])) === 200, 'his next order is refused with the same words, a model of another connection works');
    $ok(EngineLimitsView::render() === '', 'the block is not for a client');
    EngineLimits::record('claude', null, ['resetsAt' => null]);
    $ok(str_starts_with($limitsNow = (string)((array)ChatApi::chat($order['chatId'])['engineLimits'])['fast']['text'], 'SkeekS AI временно не принимает поручения.'), 'nothing else is open to him: the whole service is said to be closed: ' . $limitsNow);

    // ---------- the section ----------
    $as($person('Клерк', true));
    $ok(EngineLimitsView::render() === '', 'nor for an employee who is no administrator');
    $as(1);
    $clear();
    EngineLimits::record('codex', [$w(300, 87.5, $now + 3600), $w(10080, 100, null)], ['resetsAt' => $now + 3600]);
    $html = EngineLimitsView::render();
    $ok(str_contains($html, 'Основной') && str_contains($html, 'Израсходовано 87,5 %') && str_contains($html, 'Когда обновится, неизвестно') && str_contains($html, 'Данных ещё нет') && str_contains($html, 'Снять запрет') && str_contains($html, '_csrf'), 'an administrator sees each connection, «Данных ещё нет» for one without a report and the button of a closed one');
    $db->createCommand()->update(EngineLimits::TABLE, ['resets_at' => $now - 5], ['engine' => 'codex'])->execute();
    $html = EngineLimitsView::render();
    $ok(str_contains($html, 'Обновился, свежих данных ещё нет') && !str_contains($html, '87,5') && !str_contains($html, 'Снять запрет'), 'a period that is over says so instead of its former per cent');

    $button = EngineLimitsView::liftAction();
    $clear();
    EngineLimits::record('codex', null, ['resetsAt' => $now + 3600]);
    $request = Yii::$app->request;
    $act = static fn(): int => $code(static fn() => ($button['callback'])((object)['controller' => new class { public function redirect($url) { return $url; } }]));
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $request->setBodyParams(['engine' => 'codex']);
    $as($clerk);
    $ok($act() === 403 && !($button['accessCallback'])() && $until() !== null, 'the button on the server: not for an employee');
    $as($anna, $a);
    $ok($act() === 403 && $until() !== null, 'nor for a client');
    $as(1);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $ok($act() === 405 && $until() !== null, 'nor by a link');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $act();
    $ok($until() === null && (int)$log('lifted')[0]['user_id'] === 1 && str_contains(EngineLimitsView::render(), 'Запрет снят сегодня'), 'an administrator lifts it, the block says who and when');
    unset($_SERVER['REQUEST_METHOD']);

    // ---------- never in the way of an answer ----------
    $clear();
    $as(1);
    $fifth = $send();
    $execute($fifth['id']);
    $params['engines'] = 'сломано';
    $finish($fifth['id'], ['text' => 'Готово', 'limits' => [[[]], $w(300, 5, null)], 'limitReached' => 'x']);
    $params['engines'] = ['codex', 'claude'];
    $ok($run($fifth['id'])['status'] === 'succeeded' && $last($fifth['chatId']) === 'Готово', 'whatever the report is, the answer is saved');
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 1500) . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
    Yii::$app->authManager->invalidateCache();
    proc_terminate($server);
    array_map('unlink', glob("$dir/*"));
    @rmdir($dir);
}
exit($exit);
