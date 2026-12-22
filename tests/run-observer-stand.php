<?php
/**
 * The run job without a held connection, on the local stand: delivery to the executor, the run's lease in
 * the bridge, observation by requeue, redelivery after a lost executor, a released run, stop and deadline
 * closed by the observer, an unreachable, busy or refusing executor, an answer the CRM could not save (handed over
 * again, never done again), the project's time limit.
 *
 * The executor is a fake (php -S on 127.0.0.1 in this container); the bridge is called directly as the
 * executor would. Jobs run in this process (jobRunner->execute); everything is written in one transaction
 * that is rolled back, so the stand worker never sees these jobs.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/run-observer-stand.php > out.txt
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ProjectRulesStore;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\RunCredentials;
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
Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne(1));
if (!AiAccess::configured() || !in_array('codex', ChatApi::engines(1), true)) {
    throw new RuntimeException('User 1 needs SkeekS AI with the codex engine on this stand (params cmsAi, rbac/init).');
}

// ---------- fake executor ----------
$dir = sys_get_temp_dir() . '/skeeks-ai-fake-executor-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
$router = <<<'PHP'
<?php
$dir = getenv('FAKE_DIR');
$state = json_decode((string)@file_get_contents("$dir/state.json"), true) ?: [];
$uri = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode((string)file_get_contents('php://input'), true);
file_put_contents("$dir/log.jsonl", json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'uri' => $uri,
    'key' => ($_SERVER['HTTP_X_SKEEKS_AI_BRIDGE'] ?? '') !== '', 'bearer' => str_starts_with($_SERVER['HTTP_AUTHORIZATION'] ?? '', 'Bearer '),
    'body' => $body]) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $uri === '/runs') {
    $mode = $state['mode'] ?? 'accept';
    $codes = ['accept' => 202, 'busy' => 429, 'draining' => 503, 'reject' => 422, 'old' => 400, 'disk' => 507];
    http_response_code($codes[$mode] ?? 500);
    echo json_encode($mode === 'accept' ? ['accepted' => true] : ['error' => $mode === 'reject' ? 'Цель поручения не разрешена' : 'Неподдерживаемая версия договора: 2']);
    return true;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('~^/runs/(\d+)$~', $uri, $m)) {
    echo json_encode($state['status'][$m[1]] ?? ['state' => 'unknown']);
    return true;
}
http_response_code(404);
echo '{}';
return true;
PHP;
file_put_contents("$dir/router.php", $router);
$port = 18799;
$server = proc_open(['php', '-S', "127.0.0.1:$port", "$dir/router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes, null, ['FAKE_DIR' => $dir, 'PATH' => getenv('PATH')]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$fake = static function (array $state) use ($dir): void {
    file_put_contents("$dir/state.json", json_encode($state));
};
$posts = static function () use ($dir): array {
    $lines = is_file("$dir/log.jsonl") ? file("$dir/log.jsonl", FILE_IGNORE_NEW_LINES) : [];
    return array_values(array_filter(array_map(static fn($l) => json_decode($l, true), $lines), static fn($r) => $r['method'] === 'POST'));
};
$up = "http://127.0.0.1:$port";
$down = 'http://127.0.0.1:18797';
$params = &Yii::$app->params['cmsAi'];
$params['executorUrl'] = $up;
// Short pauses keep the transport messages of this test far in the future; time is moved in the rows instead.
$params['runTiming'] = ['observeSeconds' => 3600];

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
$checks = 0;
$check = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$run = static fn(int $id): array => ChatApi::findRun($id);
$job = static fn(array $run): CmsJobRun => CmsJobRun::findOne((int)$run['job_run_id']);
$execute = static function (array $run) use ($db): string {
    $db->createCommand()->update('{{%cms_job_run}}', ['available_at' => time() - 1], ['id' => $run['job_run_id']])->execute();
    return (string)Yii::$app->jobRunner->execute((int)$run['job_run_id']);
};
$bridge = static function (string $op, array $run, ?string $lease, array $fields = []) use ($db): array {
    ChatApi::lock((int)$run['chat_id']);
    $chat = (new Query())->from(ChatApi::CHAT)->where(['id' => $run['chat_id']])->one();
    return RunBridge::handle($op, $chat, ['run' => (int)$run['id'], 'lease' => $lease] + $fields);
};
$forbidden = static function (callable $call): bool {
    try {
        $call();
        return false;
    } catch (yii\web\ForbiddenHttpException $e) {
        return true;
    }
};
$send = static function (string $text, ?int $chatId = null): array {
    $data = ['message' => $text, 'clientKey' => 'observer-' . bin2hex(random_bytes(8)), 'engine' => 'codex'];
    if ($chatId) {
        $data['chatId'] = $chatId;
    }
    return ChatApi::send($data, []);
};
$age = static function (array $r, array $columns) use ($db): void {
    $db->createCommand()->update(ChatApi::RUN, $columns, ['id' => $r['id']])->execute();
};
$last = static fn(array $r): string => (string)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $r['chat_id'], 'role' => 'assistant'])->orderBy(['id' => SORT_DESC])->select('text')->scalar();
$exit = 0;
try {
    $site = (int)Yii::$app->skeeks->site->id;
    $fake(['mode' => 'accept']);

    // --- first delivery: posted at once, the job only observes ---
    $sent = $send('Проверка наблюдателя');
    $r = $run($sent['id']);
    $check($r['status'] === 'queued' && (int)$r['time_limit'] === 3600 && $r['lease'] === null, 'run created with the project time limit (60 min), not delivered yet');
    $started = microtime(true);
    $outcome = $execute($r);
    $took = microtime(true) - $started;
    $r = $run($r['id']);
    $post = $posts()[0] ?? [];
    $b = $post['body'] ?? [];
    // The chat was opened without a project: its hidden one, not the site.
    $project = (int)(new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->select('ai_project_id')->scalar();
    $check($outcome === 'deferred' && $job($r)->status === 'queued' && $took < 5, 'delivery took ' . round($took, 2) . ' s, the job requeued itself (no held connection)');
    $check(($b['version'] ?? 0) === 2 && !isset($b['target']) && $b['run'] === (int)$r['id'] && $b['chat'] === (int)$r['chat_id'] && strlen((string)$b['lease']) >= 32
        && $project > 0 && $project !== $site && $b['project'] === ['kind' => 'project', 'id' => $project] && $b['workspace'] === ['project' => $project, 'chat' => (int)$r['chat_id'], 'mode' => 'project']
        && array_column($b['targets'], 'kind') === ['crm'] && $b['targets'][0]['url'] === 'http://localhost:8080' && $b['targets'][0]['key'] === RunCredentials::decrypt($r['credential']) && abs($b['timeLimitSeconds'] - 3600) <= 2 && $post['key'] && $post['bearer'],
        'POST /runs: contract 2, run, chat, lease, project, workspace, the CRM as the only target with the employee token, time limit, the keys of the bridge and of the link');
    $check($r['lease'] === $b['lease'] && (int)$r['deliveries'] === 1 && abs((int)$r['deadline_at'] - time() - 3600) <= 2, 'lease, delivery count and deadline stored');
    $lease1 = $r['lease'];

    // --- the bridge accepts only the current lease ---
    $check($forbidden(fn() => $bridge('agentStart', $r, 'not-the-lease-' . str_repeat('x', 30))), 'bridge: another lease — 403');
    $start = $bridge('agentStart', $r, $lease1);
    $skills = array_column($start['knowledge']['skills'] ?? [], 'name');
    $check($start['message'] === 'Проверка наблюдателя' && $start['redelivered'] === false && $start['knowledge']['globalRules'] !== ''
        && in_array('site-content', $skills, true) && str_contains($start['knowledge']['skills'][0]['body'] ?? '', 'description:'),
        'agentStart: message, SkeekS rules and shared skills with texts from the service');
    $check($run($r['id'])['status'] === 'running', 'run is running');

    // --- the executor's report about the chat's folder: project paths only ---
    $index = ['scope' => 'draft', 'commit' => str_repeat('a', 40), 'head' => str_repeat('a', 40), 'base' => str_repeat('b', 40), 'main' => str_repeat('b', 40),
        'changed' => 1, 'state' => 'active', 'diverged' => [],
        'changes' => [['path' => 'site/index.html', 'op' => 'add', 'kind' => 'text', 'size' => 12, 'sha' => str_repeat('c', 40)]]];
    $check($bridge('workspaceIndex', $r, $lease1, $index) === ['saved' => true], 'workspaceIndex accepted');
    $event = (new Query())->from(ChatApi::EVENT)->where(['run_id' => $r['id']])->orderBy(['id' => SORT_DESC])->one();
    $kept = json_decode($run($r['id'])['state'], true)['workspace'] ?? [];
    $check(str_contains($event['text'], 'site/index.html') && (json_decode((string)$event['data'], true)['workspace']['changes'][0]['sha'] ?? '') === str_repeat('c', 40)
        && ($kept['files'] ?? 0) === 1 && ($kept['commit'] ?? '') === str_repeat('a', 40), 'workspaceIndex: progress event with the files, the report kept on the run');
    $refused = 0;
    foreach (['../x', '/etc/passwd', 'C:/x', 'a\\b', '.git/config', 'a//b', 'a/./b', ''] as $bad) {
        $wrong = $index;
        $wrong['changes'][0]['path'] = $bad;
        try {
            $bridge('workspaceIndex', $r, $lease1, $wrong);
        } catch (yii\web\BadRequestHttpException $e) {
            $refused++;
        }
    }
    $check($refused === 8, 'workspaceIndex: paths outside the project refused (' . $refused . ' of 8)');
    $check($forbidden(fn() => $bridge('workspaceIndex', $r, 'not-the-lease-' . str_repeat('x', 30), $index)), 'workspaceIndex: another lease — 403');
    $before = count($posts());
    $execute($run($r['id']));
    $check(count($posts()) === $before && $job($run($r['id']))->status === 'queued', 'fresh contact: observation only, no second delivery');

    // --- stop: the heartbeat brings it; an executor that ignores it is closed by the observer ---
    $check($bridge('agentHeartbeat', $r, $lease1)['cancel'] === false, 'heartbeat without a stop');
    ChatApi::cancel((int)$r['chat_id'], (int)$r['id']);
    $check($bridge('agentHeartbeat', $r, $lease1)['cancel'] === true, 'heartbeat brings the stop request');
    $age($r, ['cancel_requested_at' => time() - 100]);
    $execute($run($r['id']));
    $r = $run($r['id']);
    $check($r['status'] === 'canceled' && $job($r)->status === 'succeeded', 'stop ignored by the executor: the observer closed the run, the job ended');
    $check($bridge('agentEvent', $r, $lease1, ['text' => 'x', 'type' => 'step']) === ['done' => true], 'the executor of a closed run gets done');

    // --- lost executor: redelivery with a new lease, the old one is fenced ---
    $sent = $send('Перезапуск исполнителя', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $bridge('agentStart', $r, $r['lease']);
    $age($r, ['contact_at' => time() - 200]);
    $fake(['mode' => 'accept', 'status' => [$r['id'] => ['state' => 'running', 'lease' => $r['lease']]]]);
    $before = count($posts());
    $execute($run($r['id']));
    $check(count($posts()) === $before && $run($r['id'])['lease'] === $r['lease'], 'silent executor that still runs this lease: left alone');
    $fake(['mode' => 'accept', 'status' => [$r['id'] => ['state' => 'unknown']]]);
    $old = $r['lease'];
    $execute($run($r['id']));
    $r = $run($r['id']);
    $check(count($posts()) === $before + 1 && $r['lease'] !== $old && (int)$r['deliveries'] === 2, 'executor lost the run: delivered again with a new lease');
    $check($forbidden(fn() => $bridge('agentEvent', $r, $old, ['text' => 'x', 'type' => 'step'])), 'the old delivery is fenced (403)');
    $check($bridge('agentStart', $r, $r['lease'])['redelivered'] === true, 'agentStart tells the new delivery it is a repeat');

    // --- released run (graceful restart): redelivered with its checkpoint ---
    $checkpoint = ['version' => 1, 'step' => 3, 'history' => [['status' => 'a'], ['status' => 'b']], 'usage' => ['calls' => 3]];
    $check($bridge('agentRelease', $r, $r['lease'], ['checkpoint' => $checkpoint]) === ['released' => true] && $run($r['id'])['lease'] === null, 'agentRelease: lease withdrawn');
    $execute($run($r['id']));
    $r = $run($r['id']);
    $resume = $bridge('agentStart', $r, $r['lease']);
    $check((int)$r['deliveries'] === 3 && $r['lease'] !== null, 'released run redelivered at the next observation');
    $state = json_decode(json_encode($resume['state']), true);
    $check(($state['checkpoint']['step'] ?? 0) === 3 && count($state['checkpoint']['history']) === 2 && $resume['redelivered'] === true, 'the new delivery gets the checkpoint');

    // --- too many restarts: closed with a reason ---
    $age($r, ['contact_at' => time() - 200]);
    $execute($run($r['id']));
    $r = $run($r['id']);
    $check($r['status'] === 'failed' && str_contains($last($r), 'перезапускался'),
        'after ' . (int)$r['deliveries'] . ' deliveries the run is closed with a reason');

    // --- unreachable executor in the middle of a run ---
    $sent = $send('Исполнитель пропал', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $params['executorUrl'] = $down;
    $age($r, ['contact_at' => time() - 200]);
    $execute($run($r['id']));
    $check(ChatApi::findRun((int)$r['id'])['status'] === 'queued' && $job($r)->status === 'queued', 'executor unreachable for a while: the run waits');
    $age($r, ['contact_at' => time() - 400]);
    $execute($run($r['id']));
    $r = $run($r['id']);
    $check($r['status'] === 'failed' && str_contains($last($r), 'перестал отвечать'), 'executor silent past the limit: closed with a clear message');

    // --- unreachable at the first delivery: attempts, then a clear error ---
    $sent = $send('Исполнитель выключен', (int)$r['chat_id']);
    $r = $run($sent['id']);
    for ($i = 0; $i < 5 && in_array($run($r['id'])['status'], ChatApi::ACTIVE, true); $i++) {
        $execute($run($r['id']));
    }
    $r = $run($r['id']);
    $check($r['status'] === 'failed' && str_contains($last($r), 'недоступен') && $job($r)->status === 'failed' && $i === 3,
        'executor off: ' . $i . ' attempts, then «' . $last($r) . '»');
    $params['executorUrl'] = $up;

    // --- busy executor at the first delivery: waits, then gives up ---
    $fake(['mode' => 'busy']);
    $sent = $send('Исполнитель занят', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $check($run($r['id'])['status'] === 'queued' && $run($r['id'])['lease'] === null && $job($r)->status === 'queued', 'busy executor: the run waits in the queue');
    $age($r, ['created_at' => time() - 700]);
    $execute($run($r['id']));
    $r = $run($r['id']);
    $check($r['status'] === 'failed' && str_contains($last($r), 'занят'), 'busy for too long: a clear message');

    // --- refusing executor ---
    $fake(['mode' => 'reject']);
    $sent = $send('Исполнитель отказал', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $check($r['status'] === 'failed' && str_contains($last($r), 'отклонил поручение: Цель поручения не разрешена'), 'executor refusal shown with its reason');

    $check(str_contains($last($r), 'ещё не обновлён') === false, 'and it is not the text about an old executor');
    $fake(['mode' => 'old']);
    $sent = $send('Прежний исполнитель', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $check($r['status'] === 'failed' && str_contains($last($r), 'Исполнитель SkeekS AI ещё не обновлён') && $job($r)->status === 'failed',
        'an executor from before contract 2: «' . $last($r) . '»');

    // --- the executor's disk is full (507): the run is closed at once with a clear text, not retried ---
    $fake(['mode' => 'disk']);
    $sent = $send('Диск переполнен', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $check($r['status'] === 'failed' && str_contains($last($r), 'временно не принимает поручения') && $r['lease'] === null,
        'executor without disk space (507): the run is closed with «Сервис SkeekS AI временно не принимает поручения»');
    $fake(['mode' => 'accept']);

    // --- deadline: the executor ends it itself; if not, the observer does ---
    $sent = $send('Срок', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $bridge('agentStart', $r, $r['lease']);
    // What the engine spent before it was stopped comes with the failed finish (the executor counts it per model call).
    $bridge('agentFinish', $r, $r['lease'], ['text' => 'Срок поручения (60 мин) истёк.', 'failed' => true, 'expired' => true,
        'usage' => ['input' => 5000, 'cached' => 2500, 'output' => 7, 'calls' => 3, 'tools' => 2, 'model' => '', 'costUsd' => 0, 'costKnown' => false]]);
    $done = $run($r['id']);
    $check($done['status'] === 'failed', 'agentFinish with expired: the run failed with the executor text');
    $check((int)$done['tokens_input'] === 5000 && (int)$done['tokens_cached'] === 2500 && (int)$done['tokens_output'] === 7 && (int)$done['model_calls'] === 3
        && (int)$done['tool_calls'] === 2 && $done['cost_source'] !== 'engine',
        'a stopped run keeps the usage the executor reported (tokens, calls); without the engine\'s own price — catalog or none');
    $sent = $send('Срок без исполнителя', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $age($run($r['id']), ['deadline_at' => time() - 500]);
    $execute($run($r['id']));
    $r = $run($r['id']);
    $check($r['status'] === 'failed' && str_contains($last($r), 'Срок поручения (60 мин) истёк'), 'deadline passed without the executor: closed by the observer');

    // --- a finished run ends its job without another delivery ---
    $sent = $send('Готово', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $bridge('agentStart', $r, $r['lease']);
    $bridge('agentFinish', $r, $r['lease'], ['text' => 'Ответ.']);
    $before = count($posts());
    $execute($run($r['id']));
    $check($run($r['id'])['status'] === 'succeeded' && $job($r)->status === 'succeeded' && count($posts()) === $before, 'finished run: the job ends, nothing posted');

    // --- an answer the CRM cannot save (skeeks.com 21.12.2026: emoji into a utf8 column): kept as a refusal, handed over
    // again by the executor, never done again by a new delivery ---
    // The connection in utf8 (3 bytes) refuses a 4-byte character exactly as a utf8 column of the production database did.
    $utf8 = static fn(bool $on) => $db->createCommand($on ? 'SET NAMES utf8' : 'SET NAMES utf8mb4')->execute();
    $answer = ['text' => 'Готово 👍', 'usage' => ['input' => 1200, 'cached' => 200, 'output' => 30, 'calls' => 2, 'tools' => 5, 'model' => '']];
    $sent = $send('Ответ с эмодзи', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $bridge('agentStart', $r, $r['lease']);
    $answers = (int)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $r['chat_id'], 'role' => 'assistant'])->count();
    $utf8(true);
    try {
        $refusal = $bridge('agentFinish', $r, $r['lease'], $answer);
    } finally {
        $utf8(false);
    }
    $kept = $run($r['id']);
    $events = (new Query())->from(ChatApi::EVENT)->where(['run_id' => $r['id']])->select('text')->column();
    $check($refusal === ['accepted' => false, 'retry' => true] && $kept['status'] === 'running' && (json_decode($kept['state'], true)['answerRefused'] ?? 0) === 1
        && in_array('CRM не смогла сохранить ответ, исполнитель передаёт его ещё раз', $events, true)
        && (int)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $r['chat_id'], 'role' => 'assistant'])->count() === $answers
        && (int)$kept['tokens_input'] === 0,
        'answer not saved: {accepted: false}, the run stays open with the refusal and a progress line, no partial answer or usage');
    $check($bridge('agentFinish', $r, $r['lease'], $answer) === ['done' => true] && $run($r['id'])['status'] === 'succeeded' && $last($r) === 'Готово 👍'
        && (int)$run($r['id'])['tokens_input'] === 1200, 'the same answer handed over again is saved with its usage');

    $sent = $send('Ответ, который не сохранить', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $bridge('agentStart', $r, $r['lease']);
    $utf8(true);
    try {
        $replies = [];
        for ($i = 0; $i < RunBridge::ANSWER_REFUSALS; $i++) {
            $replies[] = $bridge('agentFinish', $r, $r['lease'], $answer);
        }
    } finally {
        $utf8(false);
    }
    $r = $run($r['id']);
    $check($replies[0] === ['accepted' => false, 'retry' => true] && $replies[1] === ['accepted' => false, 'retry' => true] && end($replies) === ['done' => true]
        && $r['status'] === 'failed' && $last($r) === RunBridge::ANSWER_UNSAVED && (int)$r['tokens_input'] === 1200 && $r['credential'] === null,
        'refused ' . RunBridge::ANSWER_REFUSALS . ' times: closed with «CRM не смогла сохранить ответ…» and the usage, the token revoked');

    $sent = $send('Исполнитель замолчал после отказа', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $bridge('agentStart', $r, $r['lease']);
    $utf8(true);
    try {
        $bridge('agentFinish', $r, $r['lease'], $answer);
    } finally {
        $utf8(false);
    }
    $age($r, ['contact_at' => time() - 200]);
    $fake(['mode' => 'accept', 'status' => [$r['id'] => ['state' => 'unknown']]]);
    $before = count($posts());
    $execute($run($r['id']));
    $r = $run($r['id']);
    $check($r['status'] === 'failed' && $last($r) === RunBridge::ANSWER_UNSAVED && count($posts()) === $before && (int)$r['deliveries'] === 1,
        'a refused answer and a silent executor: closed with the reason, not delivered again (the engine is not run twice)');

    $sent = $send('Итог не дошёл', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $execute($r);
    $r = $run($r['id']);
    $bridge('agentStart', $r, $r['lease']);
    $age($r, ['contact_at' => time() - 200]);
    $fake(['mode' => 'accept', 'status' => [$r['id'] => ['state' => 'finished', 'lease' => $r['lease'], 'answer' => 'rejected']]]);
    $before = count($posts());
    $execute($run($r['id']));
    $r = $run($r['id']);
    $check($r['status'] === 'failed' && $last($r) === RunBridge::ANSWER_UNSAVED && count($posts()) === $before,
        'the executor gave up its answer (GET /runs: answer «rejected»): closed with the reason, not delivered again');
    $fake(['mode' => 'accept']);

    // --- the employee is no longer in the chat's project: nothing is handed to the executor, the run is closed ---
    $sent = $send('Чужой проект');
    $lost = $run($sent['id']);
    $home = (int)(new Query())->from(ChatApi::CHAT)->where(['id' => $lost['chat_id']])->select('ai_project_id')->scalar();
    $db->createCommand()->update(ChatApi::CHAT, ['ai_project_id' => skeeks\cms\ai\service\Projects::personal($site, 999999)], ['id' => $lost['chat_id']])->execute();
    $before = count($posts());
    $execute($lost);
    $lost = $run($lost['id']);
    $check($lost['status'] === 'failed' && count($posts()) === $before && str_contains($last($lost), 'больше не участник проекта'),
        'the chat\'s project closed to its owner: the run is closed with the reason, the executor gets nothing');
    $db->createCommand()->update(ChatApi::CHAT, ['ai_project_id' => $home], ['id' => $lost['chat_id']])->execute();

    // --- the project's time limit ---
    ProjectRulesStore::saveRunMinutes($project, 120);
    $sent = $send('Долгое', (int)$r['chat_id']);
    $r = $run($sent['id']);
    $token = RunCredentials::decrypt($r['credential']);
    $expires = (int)(new Query())->from('{{%cms_oauth_access_token}}')->where(['token_hash' => skeeks\cms\oauth2\models\CmsOauthAccessToken::hashToken($token)])->select('expires_at')->scalar();
    $execute($r);
    $b = $posts()[count($posts()) - 1]['body'];
    $check((int)$r['time_limit'] === 7200 && abs($b['timeLimitSeconds'] - 7200) <= 2 && abs($expires - time() - 7200 - 3600) <= 5,
        'project limit 120 min: time limit, delivery and the token (limit + 1 h of queue) follow it');
    try {
        ProjectRulesStore::saveRunMinutes($project, 121);
        $check(false, 'limit above 120 minutes refused');
    } catch (yii\web\BadRequestHttpException $e) {
        $check(true, 'limit above 120 minutes refused');
    }

    echo "OK: $checks checks — delivery without a held connection, run lease in the bridge, observation, stop and deadline closed by the observer, lost and released executor, unreachable, busy, refusing and full executor, an answer the CRM could not save, project time limit.\n";
} catch (Throwable $error) {
    echo get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n";
    $exit = 1;
} finally {
    if ($db->getTransaction()) {
        $transaction->rollBack();
    }
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob("$dir/*") ?: []);
    @rmdir($dir);
}
exit($exit);
