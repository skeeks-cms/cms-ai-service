<?php
/**
 * Working folders on the CRM side (step З1в-5), in process on the local stand: attachments kept in the executor's
 * store (only their key, size and fingerprint in the database), files attached to an answer and the agent's proposal
 * to transfer (agentFinish), the draft's state from workspaceIndex, the project's pointer kept by listings, uploads,
 * deletes and transfers, a divergence shown with names, paths checked before the executor is asked, a draft that
 * does not exist yet, an unreachable executor.
 *
 * The executor is a fake transport of ExecutorClient (no network); the bridge is called directly as the executor
 * would. Everything is written in one transaction that is rolled back, so the stand worker never sees these runs.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/workspace-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\RunBridge;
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
if (!AiAccess::configured() || !in_array('codex', ChatApi::engines(1), true) || !Workspace::can(true)) {
    throw new RuntimeException('User 1 needs SkeekS AI with the codex engine and the right on the site sections (params cmsAi, rbac/init).');
}

// ---------- the fake executor: answers by path, records every request ----------
$calls = [];
$store = [];
$answers = [];
ExecutorClient::$transport = static function (string $method, string $path, array $headers, ?string $body, ?string $sink) use (&$calls, &$store, &$answers): array {
    $calls[] = ['method' => $method, 'path' => $path, 'headers' => $headers, 'body' => $body];
    $json = static fn(int $status, array $data) => [$status, ['content-type' => 'application/json'], json_encode($data)];
    if (($answers['down'] ?? false) === true) {
        return [0, [], null];
    }
    if ($method === 'PUT' && !isset($answers['~^PUT /store/~']) && preg_match('~^/store/(\d+)$~', $path, $m)) {
        $sha = hash('sha256', (string)$body);
        $store["$m[1]/$sha"] = $body;
        return $json(200, ['key' => "$m[1]/$sha", 'sha256' => $sha, 'size' => strlen((string)$body)]);
    }
    if ($method === 'GET' && preg_match('~^/store/(\d+/[0-9a-f]{64})$~', $path, $m)) {
        return isset($store[$m[1]]) ? [200, ['content-type' => 'application/octet-stream'], $store[$m[1]]] : $json(404, ['error' => 'Файл не найден.']);
    }
    foreach ($answers as $pattern => $answer) {
        if ($pattern !== 'down' && preg_match($pattern, "$method $path")) {
            return $json($answer[0], $answer[1]);
        }
    }
    return $json(404, ['error' => 'Не найдено.']);
};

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
$throws = static function (callable $call, string $class): bool {
    try {
        $call();
        return false;
    } catch (Throwable $e) {
        return $e instanceof $class;
    }
};
$bridge = static function (string $op, array $run, array $fields = []): array {
    ChatApi::lock((int)$run['chat_id']);
    $chat = (new Query())->from(ChatApi::CHAT)->where(['id' => $run['chat_id']])->one();
    return RunBridge::handle($op, $chat, ['run' => (int)$run['id'], 'lease' => $run['lease']] + $fields);
};
$sha = static fn(string $c): string => str_repeat($c, 40);
$exit = 0;
try {
    $site = (int)Yii::$app->skeeks->site->id;

    // --- attachments of a message go to the executor's store ---
    $brief = "Бриф: лендинг для пекарни\n";
    $sent = ChatApi::send(['message' => 'Сделай страницу по брифу', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex'],
        [['name' => 'brief.txt', 'bytes' => $brief]]);
    $row = (new Query())->from(ChatApi::ATTACHMENT . ' a')->innerJoin(ChatApi::MESSAGE . ' m', 'm.id = a.message_id')
        ->where(['m.chat_id' => $sent['chatId']])->select('a.*')->one();
    $check($row['content'] === null && $row['store_key'] === $site . '/' . hash('sha256', $brief) && $row['sha256'] === hash('sha256', $brief)
        && (int)$row['size'] === strlen($brief) && $row['kind'] === 'file' && $row['mime'] === 'text/plain', 'attachment: no content in the database, the store key, sha256, size and type');
    $put = array_values(array_filter($calls, static fn($c) => $c['method'] === 'PUT'))[0] ?? null;
    $check($put && $put['path'] === '/store/' . $site && $put['body'] === $brief && $put['headers']['X-Skeeks-AI-Bridge'] === AiAccess::bridgeKey(),
        'the bytes were sent to the executor with the bridge key, addressed by project only');
    $file = ChatApi::file((int)$sent['chatId'], (int)$row['id']);
    $check($file['content'] === $brief && $file['name'] === 'brief.txt' && $file['inline'] === false, 'the employee downloads the attachment from the store');
    $run = ChatApi::findRun((int)$sent['id']);
    $db->createCommand()->update(ChatApi::RUN, ['lease' => str_repeat('L', 43)], ['id' => $run['id']])->execute();
    $run = ChatApi::findRun((int)$run['id']);

    $before = count($calls);
    $check($throws(fn() => ChatApi::send(['message' => 'x', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex'],
        [['name' => 'big.bin', 'bytes' => str_repeat('x', Workspace::MAX_ATTACHMENT + 1)]]), yii\web\BadRequestHttpException::class) && count($calls) === $before,
        'an attachment above 25 MB is refused before the executor is asked');
    $answers['down'] = true;
    $messages = (int)(new Query())->from(ChatApi::MESSAGE)->count();
    $check($throws(fn() => ChatApi::send(['message' => 'x', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex'],
        [['name' => 'a.txt', 'bytes' => 'a']]), yii\web\HttpException::class) && (int)(new Query())->from(ChatApi::MESSAGE)->count() === $messages,
        'executor unreachable: the message with an attachment is refused, nothing written');
    $answers['down'] = false;

    // --- the run reports its draft and finishes with files and a proposal ---
    $bridge('agentStart', $run);
    $bridge('workspaceIndex', $run, ['scope' => 'draft', 'commit' => $sha('c'), 'head' => $sha('c'), 'base' => $sha('b'), 'main' => $sha('b'),
        'changed' => 2, 'state' => 'diverged', 'diverged' => ['site/index.html'],
        'changes' => [['path' => 'site/index.html', 'op' => 'add', 'size' => 10, 'sha' => $sha('d'), 'kind' => 'text']]]);
    $chat = ChatApi::find((int)$run['chat_id']);
    $check($chat['workspace_head'] === $sha('c') && $chat['workspace_base'] === $sha('b') && (int)$chat['workspace_changed'] === 2 && $chat['workspace_state'] === 'diverged',
        'workspaceIndex: the draft state is kept on the chat');
    $png = "\x89PNG\r\n\x1a\nрисунок";
    $report = Workspace::store($site, 'Отчёт');
    $image = Workspace::store($site, $png);
    $answer = static fn(array $extra) => $bridge('agentFinish', $run, ['text' => 'Готово', 'usage' => null] + $extra);
    $check($throws(fn() => $answer(['attachments' => [['name' => 'r.txt', 'kind' => 'file'] + ['key' => '999/' . $report['sha256'], 'sha256' => $report['sha256'], 'size' => 10]]]),
        yii\web\BadRequestHttpException::class), 'agentFinish: a key of another project is refused');
    $check($throws(fn() => $answer(['attachments' => [['name' => 'shot.jpg', 'kind' => 'screenshot'] + $report]]), yii\web\BadRequestHttpException::class),
        'agentFinish: a screenshot with another name is refused');
    $check($throws(fn() => $answer(['transferProposal' => ['files' => ['../etc/passwd']]]), yii\web\BadRequestHttpException::class),
        'agentFinish: a proposal with a path outside the project is refused');
    $answer(['attachments' => [['name' => 'report.txt', 'kind' => 'file'] + $report, ['name' => 'picture.png', 'kind' => 'file'] + $image],
        'transferProposal' => ['files' => ['site/index.html'], 'note' => 'Страница готова']]);
    $state = ChatApi::chat((int)$run['chat_id']);
    $answerFiles = array_values(array_filter($state['files'], static fn($f) => in_array($f['name'], ['report.txt', 'picture.png'], true)));
    $check(count($answerFiles) === 2 && $answerFiles[0]['inline'] === false && $answerFiles[1]['inline'] === true
        && ChatApi::file((int)$run['chat_id'], $answerFiles[0]['id'])['content'] === 'Отчёт', 'answer files: kept by key, downloaded from the store, a picture shown inline');
    $check($state['proposal']['files'] === ['site/index.html'] && $state['proposal']['note'] === 'Страница готова' && $state['workspace']['changed'] === 2
        && $state['workspace']['canTransfer'] === true, 'the proposal and the draft state reach the chat window');

    // --- paths are checked here, before the executor ---
    $before = count($calls);
    foreach (['../a.txt', '/etc/passwd', 'a/../../b', 'C:/x', 'a\\b', '.git/config', 'a/.git/x'] as $bad) {
        if (!$throws(fn() => Workspace::read(null, $bad), yii\web\BadRequestHttpException::class)) {
            $check(false, 'path refused: ' . $bad);
        }
    }
    $check(count($calls) === $before, 'paths outside the project (.., absolute, drive, backslash, .git) are refused without asking the executor');

    // --- the project's list keeps the pointer; without the executor the pointer is shown ---
    $answers['~^GET /workspaces/' . $site . '/index$~'] = [200, ['scope' => 'project', 'main' => $sha('e'), 'files' => [
        ['path' => 'site/index.html', 'name' => 'index.html', 'type' => 'file', 'size' => 12, 'sha' => $sha('1'), 'kind' => 'text'],
        ['path' => 'img/logo.png', 'name' => 'logo.png', 'type' => 'file', 'size' => 300, 'sha' => $sha('2'), 'kind' => 'image']]]];
    $list = Workspace::listing(null);
    $pointer = (new Query())->from(Workspace::FILE)->where(['site_id' => $site])->indexBy('path')->all();
    $ws = (new Query())->from(Workspace::TABLE)->where(['site_id' => $site])->one();
    $check(count($list['files']) === count($pointer) && isset($pointer['site/index.html'], $pointer['img/logo.png']) && $ws['main'] === $sha('e')
        && (int)$ws['indexed_at'] > 0 && $list['canWrite'] === true, 'project list: the pointer equals the executor\'s list, main and the time of the check kept');
    $answers['down'] = true;
    $offline = Workspace::listing(null);
    $answers['down'] = false;
    $check($offline['offline'] === true && count($offline['files']) === count($pointer), 'executor unreachable: the last known list from the pointer');

    // --- an upload and a delete in the project change the pointer with the employee ---
    $answers['~^PUT /workspaces/' . $site . '/files~'] = [200, ['scope' => 'project', 'main' => $sha('f'), 'previous' => $sha('e'),
        'changes' => [['path' => 'docs/brief.txt', 'op' => 'add', 'size' => 5, 'sha' => $sha('3'), 'kind' => 'text']]]];
    Workspace::upload(null, 'docs/brief.txt', 'бриф', '');
    $upload = end($calls);
    $added = (new Query())->from(Workspace::FILE)->where(['site_id' => $site, 'path' => 'docs/brief.txt'])->one();
    $check($upload['headers']['X-Skeeks-AI-Expect'] === 'none' && $upload['headers']['X-Skeeks-AI-User'] === '1' && str_contains($upload['path'], 'path=docs%2Fbrief.txt')
        && (int)$added['changed_by'] === 1 && $added['sha'] === $sha('3'), 'upload: a new file only (expect none), author sent, the pointer has who added it');
    $answers['~^PUT /workspaces/~'] = [409, ['error' => 'Файл изменился с тех пор, как его открыли.', 'sha' => $sha('9')]];
    unset($answers['~^PUT /workspaces/' . $site . '/files~']);
    $check($throws(fn() => Workspace::upload(null, 'docs/brief.txt', 'x', $sha('3')), yii\web\ConflictHttpException::class), 'upload over a newer version — conflict');
    $answers['~^DELETE /workspaces/' . $site . '/files~'] = [200, ['scope' => 'project', 'main' => $sha('a'), 'changes' => [['path' => 'docs/brief.txt', 'op' => 'delete', 'size' => 0, 'sha' => null, 'kind' => 'text']]]];
    Workspace::delete(null, 'docs/brief.txt');
    $check(!(new Query())->from(Workspace::FILE)->where(['site_id' => $site, 'path' => 'docs/brief.txt'])->exists(), 'delete: the file leaves the pointer');

    // --- transfer: a divergence with names, then the transfer with decisions per file ---
    $chatId = (int)$run['chat_id'];
    $answers['~^POST /workspaces/' . $site . '/chats/' . $chatId . '/transfer$~'] = [200, ['state' => 'diverged', 'unresolved' => ['site/index.html'],
        'files' => [['path' => 'site/index.html', 'project' => ['commit' => $sha('5'), 'user' => 1, 'at' => time(), 'chat' => $chatId, 'run' => 7]]]]];
    $div = Workspace::transfer($chatId, ['site/index.html'], []);
    $body = json_decode((string)end($calls)['body'], true);
    $check($div['state'] === 'diverged' && $div['files'][0]['user'] !== null && $div['files'][0]['chat'] !== null && $body['files'] === ['site/index.html'] && $body['user'] === 1,
        'transfer: a divergence comes back with who changed the file in the project (a name, the own chat by its title)');
    $answers['~^POST /workspaces/' . $site . '/chats/' . $chatId . '/transfer$~'] = [200, ['state' => 'transferred', 'main' => $sha('6'), 'partial' => false,
        'changes' => [['path' => 'site/index.html', 'op' => 'modify', 'size' => 20, 'sha' => $sha('7'), 'kind' => 'text']],
        'draft' => ['head' => $sha('6'), 'base' => $sha('6'), 'main' => $sha('6'), 'changed' => 0, 'state' => 'active']]];
    $done = Workspace::transfer($chatId, [], ['site/index.html' => 'mine']);
    $body = json_decode((string)end($calls)['body'], true);
    $moved = (new Query())->from(Workspace::FILE)->where(['site_id' => $site, 'path' => 'site/index.html'])->one();
    $chat = ChatApi::find($chatId);
    $check($done['state'] === 'transferred' && $body['resolutions'] === ['site/index.html' => 'mine'] && !isset($body['files'])
        && $moved['sha'] === $sha('7') && (int)$moved['chat_id'] === $chatId && (int)$moved['changed_by'] === 1,
        'transfer with a decision: the pointer has the new version, the chat and the employee');
    $check($chat['transfer_proposal'] === null && (int)$chat['workspace_changed'] === 0 && $chat['workspace_state'] === 'active' && $done['workspace']['changed'] === 0,
        'after the transfer the proposal is gone and the draft state comes from the answer');
    $check($throws(fn() => Workspace::transfer($chatId, [], ['site/index.html' => 'agent']), yii\web\BadRequestHttpException::class), 'transfer: «agent» is a decision of a refresh only');

    // --- a chat whose runs never reached the executor has no draft yet ---
    $fresh = ChatApi::send(['message' => 'Новый', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex'], []);
    $before = count($calls);
    $empty = Workspace::listing((int)$fresh['chatId']);
    $diff = Workspace::diff((int)$fresh['chatId'], null);
    $check($empty['draft'] === false && $diff['draft'] === false && count($calls) === $before, 'a chat without a delivered run: no draft, the executor is not asked');
    $answers['~^POST /workspaces/' . $site . '/chats/' . (int)$fresh['chatId'] . '/transfer$~'] = [200, ['state' => 'nothing']];
    $check($throws(fn() => Workspace::transfer((int)$fresh['chatId'], [], []), yii\web\ConflictHttpException::class), 'transfer while the chat has a run in the queue — conflict');

    // --- storage (З1в-6): a full quota, usage in the window, screenshot expiry, the daily reconciliation ---
    unset($answers['~^PUT /workspaces/~']);
    $answers['~^PUT /workspaces/' . $site . '/files~'] = [507, ['error' => 'В проекте занято 2 ГБ из 2 ГБ — места для файла 5 КБ нет. Удалите ненужные файлы в «Файлах проекта».',
        'reason' => 'quota', 'scope' => 'project', 'used' => 2147483648, 'quota' => 2147483648]];
    $full = null;
    try { Workspace::upload(null, 'docs/big.txt', 'x', ''); } catch (yii\web\HttpException $e) { $full = $e; }
    $check($full !== null && $full->statusCode === 507 && str_starts_with($full->getMessage(), 'В проекте занято 2 ГБ из 2 ГБ'), 'a full quota: the upload ends with 507 and the executor\'s text for the window');
    unset($answers['~^PUT /workspaces/' . $site . '/files~']);
    $answers['~^PUT /store/~'] = [507, ['error' => 'В проекте занято 2 ГБ из 2 ГБ — места для файла 1 КБ нет.', 'reason' => 'quota']];
    $full = null;
    try { ChatApi::send(['message' => 'x', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex'], [['name' => 'b.txt', 'bytes' => 'b']]); }
    catch (yii\web\HttpException $e) { $full = $e; }
    $check($full !== null && $full->statusCode === 507 && str_contains($full->getMessage(), 'В проекте занято'), 'a full quota: a message with an attachment is refused with what is full');
    $answers['~^GET /workspaces/' . $site . '/usage~'] = [200, ['project' => $site, 'used' => 3 * 1048576, 'quota' => 2048 * 1048576, 'percent' => 0.1,
        'measuredAt' => (int)(microtime(true) * 1000), 'chats' => [], 'backup' => ['ok' => true, 'at' => 1797000000, 'snapshot' => 'abc']]];
    $withUsage = Workspace::listing(null);
    $ws = (new Query())->from(Workspace::TABLE)->where(['site_id' => $site])->one();
    $check($withUsage['usage']['used'] === 3 * 1048576 && $withUsage['usage']['quota'] === 2048 * 1048576 && empty($withUsage['usage']['stale'])
        && (int)$ws['used_bytes'] === 3 * 1048576 && (int)$ws['quota_bytes'] === 2048 * 1048576 && (int)$ws['backup_at'] === 1797000000, 'the project list carries «used / quota», kept on the workspace with the last backup');
    unset($answers['~^GET /workspaces/' . $site . '/usage~']);
    $check(Workspace::usage($site)['stale'] === true && Workspace::usage($site)['used'] === 3 * 1048576, 'usage without an answer of the executor: the kept value, marked stale');

    unset($answers['~^PUT /store/~']);
    $shotRun = ChatApi::send(['message' => 'Сними страницу', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex'], []);
    $db->createCommand()->update(ChatApi::RUN, ['lease' => str_repeat('S', 43)], ['id' => $shotRun['id']])->execute();
    $shotRun = ChatApi::findRun((int)$shotRun['id']);
    $bridge('agentStart', $shotRun);
    $jpg = Workspace::store($site, "\xFF\xD8\xFFснимок");
    $shot = ['name' => 'preview-1-phone.jpg', 'kind' => 'screenshot'] + $jpg;
    $check($throws(fn() => $bridge('agentFinish', $shotRun, ['text' => 'x', 'attachments' => [$shot + ['expiresAt' => time() - 5]]]), yii\web\BadRequestHttpException::class)
        && $throws(fn() => $bridge('agentFinish', $shotRun, ['text' => 'x', 'attachments' => [['name' => 'r.txt', 'kind' => 'file', 'expiresAt' => time() + 60] + $report]]), yii\web\BadRequestHttpException::class),
        'agentFinish: an expiry in the past, or on a file that is not a screenshot, is refused');
    $bridge('agentFinish', $shotRun, ['text' => 'Снимок готов', 'usage' => null, 'attachments' => [$shot + ['expiresAt' => time() + 90 * 86400]]]);
    $shotRow = (new Query())->from(ChatApi::ATTACHMENT . ' a')->innerJoin(ChatApi::MESSAGE . ' m', 'm.id = a.message_id')
        ->where(['m.chat_id' => $shotRun['chat_id'], 'a.kind' => 'screenshot'])->select('a.*')->one();
    $check(abs((int)$shotRow['expires_at'] - (time() + 90 * 86400)) < 60 && $shotRow['store_key'] === $jpg['key'], 'a screenshot keeps its expiry date from the executor (90 days)');
    $db->createCommand()->update(ChatApi::ATTACHMENT, ['expires_at' => time() - 1], ['id' => $shotRow['id']])->execute();

    // The daily reconciliation: the pointer differs from the executor's list, the store gets the live keys, usage and archived drafts.
    $db->createCommand()->insert(Workspace::FILE, ['site_id' => $site, 'path' => 'ghost/old.txt', 'size' => 1, 'kind' => 'text', 'sha' => $sha('8'), 'updated_at' => time()])->execute();
    $answers['~^GET /workspaces/' . $site . '/index$~'] = [200, ['scope' => 'project', 'main' => $sha('6'), 'files' => [
        ['path' => 'site/index.html', 'name' => 'index.html', 'type' => 'file', 'size' => 20, 'sha' => $sha('7'), 'kind' => 'text'],
        ['path' => 'site/new.css', 'name' => 'new.css', 'type' => 'file', 'size' => 4, 'sha' => $sha('4'), 'kind' => 'text']]]];
    $answers['~^POST /store/' . $site . '/sweep$~'] = [200, ['project' => $site, 'kept' => 3, 'marked' => 1, 'removed' => 2, 'young' => 0, 'freedBytes' => 1234]];
    $answers['~^GET /workspaces/' . $site . '/usage~'] = [200, ['project' => $site, 'used' => 5 * 1048576, 'quota' => 2048 * 1048576, 'percent' => 0.2,
        'measuredAt' => (int)(microtime(true) * 1000), 'chats' => [['chat' => $chatId, 'state' => 'archived', 'bytes' => 100]]]];
    $journal = [];
    $before = count($calls);
    $summary = skeeks\cms\ai\service\StorageSync::run(static function (string $level, string $message, array $data) use (&$journal): void { $journal[] = [$level, $message, $data]; });
    $pointer = (new Query())->from(Workspace::FILE)->where(['site_id' => $site])->select('path')->column();
    $sweep = array_values(array_filter(array_slice($calls, $before), static fn($c) => $c['method'] === 'POST' && str_ends_with($c['path'], '/sweep')))[0] ?? null;
    $keep = $sweep ? json_decode((string)$sweep['body'], true)['keep'] : [];
    $check(in_array('site/new.css', $pointer, true) && !in_array('ghost/old.txt', $pointer, true) && !in_array('img/logo.png', $pointer, true),
        'reconciliation: the pointer is brought to the executor\'s list (a missing file added, gone ones removed)');
    $check((bool)array_filter($journal, static fn($j) => $j[0] === 'warning' && str_contains($j[1], 'расходился') && $j[2]['added'] === 1 && in_array('ghost/old.txt', $j[2]['paths'], true)),
        'reconciliation: what differed is written to the journal as a warning, with paths');
    $check($sweep !== null && in_array($report['sha256'], $keep, true) && in_array(hash('sha256', $brief), $keep, true) && !in_array($jpg['sha256'], $keep, true)
        && count(array_filter($keep, static fn($k) => !preg_match('/^[0-9a-f]{64}$/', $k))) === 0, 'store cleanup: the executor gets every live key of the project, an expired screenshot is not among them');
    $expiredRow = (new Query())->from(ChatApi::ATTACHMENT)->where(['id' => $shotRow['id']])->one();
    $gone = null;
    try { ChatApi::file((int)$shotRun['chat_id'], (int)$shotRow['id']); } catch (yii\web\HttpException $e) { $gone = $e; }
    $listed = array_values(array_filter(ChatApi::chat((int)$shotRun['chat_id'])['files'], static fn($f) => $f['id'] === (int)$shotRow['id']))[0] ?? [];
    $check($expiredRow['store_key'] === null && $gone !== null && $gone->statusCode === 410 && $gone->getMessage() === 'Снимок удалён по сроку хранения.' && ($listed['expired'] ?? false) === true,
        'an expired screenshot: its key dropped, the chat shows «Снимок удалён по сроку хранения»');
    $ws = (new Query())->from(Workspace::TABLE)->where(['site_id' => $site])->one();
    $check((int)$ws['used_bytes'] === 5 * 1048576 && (int)$ws['swept_at'] > 0 && ChatApi::find($chatId)['workspace_state'] === 'archived' && $summary['removed'] >= 2 && $summary['expired'] >= 1,
        'reconciliation: usage and the time of the cleanup kept, the archived draft marked on its chat, the summary for the job');
    $db->createCommand()->update(Workspace::TABLE, ['main' => $sha('9'), 'updated_at' => time()], ['site_id' => $site])->execute();
    $check(Workspace::reconcile($site, [], $sha('6'), ['main' => $sha('6')]) === null && (new Query())->from(Workspace::FILE)->where(['site_id' => $site])->exists(),
        'a list read before a newer change of the project is not applied (the pointer is not emptied)');
    $answers['down'] = true;
    $before = count($calls);
    $down = skeeks\cms\ai\service\StorageSync::run();
    $answers['down'] = false;
    $check(!empty($down['unavailable']) && !array_filter(array_slice($calls, $before), static fn($c) => str_ends_with($c['path'], '/sweep')), 'executor unreachable: the reconciliation stops, nothing is cleaned');
    $type = Yii::$app->jobRegistry->get(skeeks\cms\ai\service\StorageSync::JOB_TYPE) ?? null;
    $schedule = Yii::$app->has('cmsAgent') ? (Yii::$app->cmsAgent->jobs[skeeks\cms\ai\service\StorageSync::JOB_TYPE] ?? null) : null;
    $check($type !== null && $type->queue === 'maintenance' && ($schedule['interval'] ?? 0) === 86400, 'the job type cms-ai.storage is registered on maintenance with a daily system schedule');

    echo "OK: $checks checks — attachments in the executor's store, answer files and the agent's proposal, the draft state, the project pointer, uploads, deletes, transfer with a divergence and decisions per file, paths, a chat without a draft, an unreachable executor; storage: 507 in the window and on a message, usage, screenshot expiry, the daily reconciliation.\n";
} catch (Throwable $error) {
    echo get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n";
    $exit = 1;
} finally {
    if ($db->getTransaction()) {
        $transaction->rollBack();
    }
    ExecutorClient::$transport = null;
}
exit($exit);
