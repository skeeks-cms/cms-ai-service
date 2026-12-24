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
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\Workspace;
use yii\db\Query;

if (getenv('SKEEKS_AI_TEST') !== 'local') {
    throw new RuntimeException('Set SKEEKS_AI_TEST=local.');
}
define('ROOT_DIR', '/app');
require __DIR__ . '/support/projects.php';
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
if (!AiAccess::configured() || !in_array('codex', ChatApi::engines(1), true) || !Projects::isAdmin(1)) {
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
    // The former project of the site as an ordinary one: its files are what this suite is about.
    $site = testSiteProject((int)Yii::$app->skeeks->site->id);

    // --- attachments of a message go to the executor's store ---
    $brief = "Бриф: лендинг для пекарни\n";
    $sent = ChatApi::send(['message' => 'Сделай страницу по брифу', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex', 'project' => $site],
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
    $check($throws(fn() => ChatApi::send(['message' => 'x', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex', 'project' => $site],
        [['name' => 'big.bin', 'bytes' => str_repeat('x', Workspace::MAX_ATTACHMENT + 1)]]), yii\web\BadRequestHttpException::class) && count($calls) === $before,
        'an attachment above 25 MB is refused before the executor is asked');
    $answers['down'] = true;
    $messages = (int)(new Query())->from(ChatApi::MESSAGE)->count();
    $check($throws(fn() => ChatApi::send(['message' => 'x', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex', 'project' => $site],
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
    $pointer = (new Query())->from(Workspace::FILE)->where(['ai_project_id' => $site])->indexBy('path')->all();
    $ws = (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $site])->one();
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
    $added = (new Query())->from(Workspace::FILE)->where(['ai_project_id' => $site, 'path' => 'docs/brief.txt'])->one();
    $check($upload['headers']['X-Skeeks-AI-Expect'] === 'none' && $upload['headers']['X-Skeeks-AI-User'] === '1' && str_contains($upload['path'], 'path=docs%2Fbrief.txt')
        && (int)$added['changed_by'] === 1 && $added['sha'] === $sha('3'), 'upload: a new file only (expect none), author sent, the pointer has who added it');
    $answers['~^PUT /workspaces/~'] = [409, ['error' => 'Файл изменился с тех пор, как его открыли.', 'sha' => $sha('9')]];
    unset($answers['~^PUT /workspaces/' . $site . '/files~']);
    $check($throws(fn() => Workspace::upload(null, 'docs/brief.txt', 'x', $sha('3')), yii\web\ConflictHttpException::class), 'upload over a newer version — conflict');
    $answers['~^DELETE /workspaces/' . $site . '/files~'] = [200, ['scope' => 'project', 'main' => $sha('a'), 'changes' => [['path' => 'docs/brief.txt', 'op' => 'delete', 'size' => 0, 'sha' => null, 'kind' => 'text']]]];
    Workspace::delete(null, 'docs/brief.txt');
    $check(!(new Query())->from(Workspace::FILE)->where(['ai_project_id' => $site, 'path' => 'docs/brief.txt'])->exists(), 'delete: the file leaves the pointer');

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
    $moved = (new Query())->from(Workspace::FILE)->where(['ai_project_id' => $site, 'path' => 'site/index.html'])->one();
    $chat = ChatApi::find($chatId);
    $check($done['state'] === 'transferred' && $body['resolutions'] === ['site/index.html' => 'mine'] && !isset($body['files'])
        && $moved['sha'] === $sha('7') && (int)$moved['chat_id'] === $chatId && (int)$moved['changed_by'] === 1,
        'transfer with a decision: the pointer has the new version, the chat and the employee');
    $check($chat['transfer_proposal'] === null && (int)$chat['workspace_changed'] === 0 && $chat['workspace_state'] === 'active' && $done['workspace']['changed'] === 0,
        'after the transfer the proposal is gone and the draft state comes from the answer');
    $check($throws(fn() => Workspace::transfer($chatId, [], ['site/index.html' => 'agent']), yii\web\BadRequestHttpException::class), 'transfer: «agent» is a decision of a refresh only');

    // --- a chat whose runs never reached the executor has no draft yet ---
    $fresh = ChatApi::send(['message' => 'Новый', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex', 'project' => $site], []);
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
    try { ChatApi::send(['message' => 'x', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex', 'project' => $site], [['name' => 'b.txt', 'bytes' => 'b']]); }
    catch (yii\web\HttpException $e) { $full = $e; }
    $check($full !== null && $full->statusCode === 507 && str_contains($full->getMessage(), 'В проекте занято'), 'a full quota: a message with an attachment is refused with what is full');
    $answers['~^GET /workspaces/' . $site . '/usage~'] = [200, ['project' => $site, 'used' => 3 * 1048576, 'quota' => 2048 * 1048576, 'percent' => 0.1,
        'measuredAt' => (int)(microtime(true) * 1000), 'chats' => [], 'backup' => ['ok' => true, 'at' => 1797000000, 'snapshot' => 'abc']]];
    $withUsage = Workspace::listing(null);
    $ws = (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $site])->one();
    $check($withUsage['usage']['used'] === 3 * 1048576 && $withUsage['usage']['quota'] === 2048 * 1048576 && empty($withUsage['usage']['stale'])
        && (int)$ws['used_bytes'] === 3 * 1048576 && (int)$ws['quota_bytes'] === 2048 * 1048576 && (int)$ws['backup_at'] === 1797000000, 'the project list carries «used / quota», kept on the workspace with the last backup');
    unset($answers['~^GET /workspaces/' . $site . '/usage~']);
    $check(Workspace::usage($site)['stale'] === true && Workspace::usage($site)['used'] === 3 * 1048576, 'usage without an answer of the executor: the kept value, marked stale');

    unset($answers['~^PUT /store/~']);
    $shotRun = ChatApi::send(['message' => 'Сними страницу', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex', 'project' => $site], []);
    $db->createCommand()->update(ChatApi::RUN, ['lease' => str_repeat('S', 43)], ['id' => $shotRun['id']])->execute();
    $shotRun = ChatApi::findRun((int)$shotRun['id']);
    $bridge('agentStart', $shotRun);
    $jpg = Workspace::store($site, "\xFF\xD8\xFFснимок");
    $shot = ['name' => 'preview-1-phone.jpg', 'kind' => 'screenshot'] + $jpg;
    $check($throws(fn() => $bridge('agentFinish', $shotRun, ['text' => 'x', 'attachments' => [$shot + ['expiresAt' => time() - 5]]]), yii\web\BadRequestHttpException::class)
        && $throws(fn() => $bridge('agentFinish', $shotRun, ['text' => 'x', 'attachments' => [['name' => 'r.txt', 'kind' => 'file', 'expiresAt' => time() + 60] + $report]]), yii\web\BadRequestHttpException::class),
        'agentFinish: an expiry in the past, or on a file that is not a screenshot, is refused');
    $check($throws(fn() => $bridge('agentFinish', $shotRun, ['text' => 'x', 'attachments' => [['name' => 'web-a/b-phone.jpg'] + $shot]]), yii\web\BadRequestHttpException::class)
        && $throws(fn() => $bridge('agentFinish', $shotRun, ['text' => 'x', 'attachments' => [['name' => 'web-labtile.ru-phone.html'] + $shot]]), yii\web\BadRequestHttpException::class),
        'agentFinish: a screenshot is a .jpg with a plain name');
    // Names as the executor gives them: browser_check, then web_view of a site, of an address and of a national name.
    $other = Workspace::store($site, "\xFF\xD8\xFFчужой сайт");
    $views = array_map(static fn(string $name): array => ['name' => $name, 'expiresAt' => time() + 90 * 86400] + $other + $shot, ['web-labtile.ru-desktop.jpg', 'web-xn--e1afmkfd.xn--p1ai-phone.jpg', 'web-page-phone.jpg']);
    $bridge('agentFinish', $shotRun, ['text' => 'Снимок готов', 'usage' => null, 'attachments' => [$shot + ['expiresAt' => time() + 90 * 86400], ...$views]]);
    $check(array_column(array_filter(ChatApi::chat((int)$shotRun['chat_id'])['files'], static fn($f) => ($f['kind'] ?? '') === 'screenshot'), 'name') === ['preview-1-phone.jpg', ...array_column($views, 'name')],
        'screenshots of the project\'s pages and of other sites are both kept with the answer');
    $shotRow = (new Query())->from(ChatApi::ATTACHMENT . ' a')->innerJoin(ChatApi::MESSAGE . ' m', 'm.id = a.message_id')
        ->where(['m.chat_id' => $shotRun['chat_id'], 'a.kind' => 'screenshot'])->select('a.*')->one();
    $check(abs((int)$shotRow['expires_at'] - (time() + 90 * 86400)) < 60 && $shotRow['store_key'] === $jpg['key'], 'a screenshot keeps its expiry date from the executor (90 days)');
    $db->createCommand()->update(ChatApi::ATTACHMENT, ['expires_at' => time() - 1], ['id' => $shotRow['id']])->execute();

    // The daily reconciliation: the pointer differs from the executor's list, the store gets the live keys, usage and archived drafts.
    $db->createCommand()->insert(Workspace::FILE, ['site_id' => $site, 'ai_project_id' => $site, 'path' => 'ghost/old.txt', 'size' => 1, 'kind' => 'text', 'sha' => $sha('8'), 'updated_at' => time()])->execute();
    $answers['~^GET /workspaces/' . $site . '/index$~'] = [200, ['scope' => 'project', 'main' => $sha('6'), 'files' => [
        ['path' => 'site/index.html', 'name' => 'index.html', 'type' => 'file', 'size' => 20, 'sha' => $sha('7'), 'kind' => 'text'],
        ['path' => 'site/new.css', 'name' => 'new.css', 'type' => 'file', 'size' => 4, 'sha' => $sha('4'), 'kind' => 'text']]]];
    $answers['~^POST /store/' . $site . '/sweep$~'] = [200, ['project' => $site, 'kept' => 3, 'marked' => 1, 'removed' => 2, 'young' => 0, 'freedBytes' => 1234]];
    $answers['~^GET /workspaces/' . $site . '/usage~'] = [200, ['project' => $site, 'used' => 5 * 1048576, 'quota' => 2048 * 1048576, 'percent' => 0.2,
        'measuredAt' => (int)(microtime(true) * 1000), 'chats' => [['chat' => $chatId, 'state' => 'archived', 'bytes' => 100]]]];
    $journal = [];
    $before = count($calls);
    $summary = skeeks\cms\ai\service\StorageSync::run(static function (string $level, string $message, array $data) use (&$journal): void { $journal[] = [$level, $message, $data]; });
    $pointer = (new Query())->from(Workspace::FILE)->where(['ai_project_id' => $site])->select('path')->column();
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
    $ws = (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $site])->one();
    $check((int)$ws['used_bytes'] === 5 * 1048576 && (int)$ws['swept_at'] > 0 && ChatApi::find($chatId)['workspace_state'] === 'archived' && $summary['removed'] >= 2 && $summary['expired'] >= 1,
        'reconciliation: usage and the time of the cleanup kept, the archived draft marked on its chat, the summary for the job');
    $db->createCommand()->update(Workspace::TABLE, ['main' => $sha('9'), 'updated_at' => time()], ['ai_project_id' => $site])->execute();
    $check(Workspace::reconcile($site, [], $sha('6'), ['main' => $sha('6')]) === null && (new Query())->from(Workspace::FILE)->where(['ai_project_id' => $site])->exists(),
        'a list read before a newer change of the project is not applied (the pointer is not emptied)');
    $answers['down'] = true;
    $before = count($calls);
    $down = skeeks\cms\ai\service\StorageSync::run();
    $answers['down'] = false;
    $check(!empty($down['unavailable']) && !array_filter(array_slice($calls, $before), static fn($c) => str_ends_with($c['path'], '/sweep')), 'executor unreachable: the reconciliation stops, nothing is cleaned');
    $type = Yii::$app->jobRegistry->get(skeeks\cms\ai\service\StorageSync::JOB_TYPE) ?? null;
    $schedule = Yii::$app->has('cmsAgent') ? (Yii::$app->cmsAgent->jobs[skeeks\cms\ai\service\StorageSync::JOB_TYPE] ?? null) : null;
    $check($type !== null && $type->queue === 'maintenance' && ($schedule['interval'] ?? 0) === 86400, 'the job type cms-ai.storage is registered on maintenance with a daily system schedule');

    // --- life cycle (step З1в-7): deleting the project's files into the trash, chats «without files», restore, a deleted chat ---
    $user = (int)Yii::$app->user->id;
    $check(Workspace::listing(null)['canAdmin'] === true, 'the administrator may delete the project\'s files and bring them back');
    $before = count($calls);
    $check($throws(fn() => Workspace::trashProject('не то название'), yii\web\BadRequestHttpException::class) && count($calls) === $before,
        'deleting the project\'s files needs the project\'s name typed; a wrong one asks nothing of the executor');
    $name = (string)Projects::row($site)['name'];
    $busy = ChatApi::send(['message' => 'Поручение идёт', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex', 'project' => $site], []);
    $check($throws(fn() => Workspace::trashProject($name), yii\web\ConflictHttpException::class) && count($calls) === $before,
        'deleting the project\'s files is refused while a run of its chats is going (the executor is not asked)');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['chat_id' => $busy['chatId']])->execute();
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['status' => ChatApi::ACTIVE, 'chat_id' => (new Query())->from(ChatApi::CHAT)->where(['site_id' => $site])->select('id')])->execute();
    $now = (int)(microtime(true) * 1000);
    $trashId = $site . '-' . $now;
    $answers['~^POST /workspaces/' . $site . '/trash$~'] = [200, ['state' => 'trashed', 'project' => $site, 'trash' => ['id' => $trashId, 'project' => $site, 'state' => 'trashed',
        'reason' => 'deleted', 'trashedAt' => $now, 'purgeAt' => $now + 30 * 86400000, 'chats' => [$chatId, 999999999], 'bytes' => 4096]]];
    $trashed = Workspace::trashProject(mb_strtoupper($name));
    $call = end($calls);
    $row = (new Query())->from(Workspace::TRASH)->where(['trash_id' => $trashId])->one();
    $check($trashed['state'] === 'trashed' && $call['path'] === '/workspaces/' . $site . '/trash' && json_decode((string)$call['body'], true) === ['reason' => 'deleted', 'user' => $user]
        && $row && $row['state'] === 'trashed' && json_decode($row['chats'], true) === [$chatId] && (int)$row['purge_at'] - (int)$row['trashed_at'] === 30 * 86400,
        'the project\'s files go to the executor\'s trash; the record keeps who, when, until when and its chats (only chats of this site)');
    $check(ChatApi::find($chatId)['workspace_state'] === 'removed' && !(new Query())->from(Workspace::FILE)->where(['ai_project_id' => $site])->exists()
        && (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $site])->select('main')->scalar() === null,
        'its chats become «without files», the pointer is emptied');
    $refused = null;
    try { ChatApi::send(['chatId' => $chatId, 'message' => 'Ещё', 'clientKey' => 'ws-' . bin2hex(random_bytes(8))], []); } catch (yii\web\ConflictHttpException $e) { $refused = $e->getMessage(); }
    $check($refused !== null && str_contains($refused, 'Файлы этого чата удалены вместе с файлами проекта') && str_contains($refused, 'до ' . date('d.m.Y', (int)$row['purge_at'])),
        'a new run in such a chat is refused, saying the files are gone and until when the administrator can bring them back');
    $list = Workspace::listing($chatId);
    $check($list['draft'] === false && $list['files'] === [] && ($list['workspace']['removed']['until'] ?? 0) === (int)$row['purge_at'] && Workspace::diff($chatId, null)['draft'] === false,
        '«Файлы проекта» of such a chat: no draft, the window is told why');
    $gone = null;
    $fileRow = (new Query())->from(ChatApi::ATTACHMENT . ' a')->innerJoin(ChatApi::MESSAGE . ' m', 'm.id = a.message_id')->where(['m.chat_id' => $chatId])->andWhere(['not', ['a.store_key' => null]])->select('a.*')->one();
    $storeBackup = $store;
    $store = [];
    try { ChatApi::file($chatId, (int)$fileRow['id']); } catch (yii\web\HttpException $e) { $gone = $e; }
    $store = $storeBackup;
    $check($gone !== null && $gone->statusCode === 410, 'an attachment of such a chat, no longer at the executor: «удалён вместе с файлами проекта» (410)');
    $answers['~^GET /trash~'] = [200, ['items' => [['id' => $trashId, 'project' => $site, 'state' => 'trashed', 'bytes' => 8192, 'trashedAt' => $now, 'purgeAt' => $now + 30 * 86400000, 'chats' => [$chatId]]]]];
    $trashList = Workspace::trashList();
    $check(count($trashList['items']) === 1 && $trashList['items'][0]['until'] === (int)$row['purge_at'] && $trashList['items'][0]['bytes'] === 8192 && $trashList['name'] === $name,
        'the trash for the window: the entry, until when, its size from the executor');
    $answers['~^POST /trash/' . $trashId . '/restore$~'] = [409, ['error' => 'После удаления в проекте появились новые файлы или черновики чатов. Чтобы вернуть прежние файлы, сначала удалите текущие файлы проекта в корзину, затем верните нужные.']];
    $refused = null;
    try { Workspace::restoreProject((int)$row['id']); } catch (yii\web\ConflictHttpException $e) { $refused = $e->getMessage(); }
    $check($refused !== null && str_contains($refused, 'появились новые файлы') && ChatApi::find($chatId)['workspace_state'] === 'removed', 'restore refused by the executor (new files): its text as is, nothing changes');
    $answers['~^POST /trash/' . $trashId . '/restore$~'] = [200, ['state' => 'restored', 'project' => $site, 'trash' => $trashId, 'chats' => [$chatId]]];
    $back = Workspace::restoreProject((int)$row['id']);
    $check($back['state'] === 'restored' && ChatApi::find($chatId)['workspace_state'] === 'active' && (new Query())->from(Workspace::TRASH)->where(['id' => $row['id']])->select('state')->scalar() === 'restored',
        'restore: the chats have their files again, the record says «restored»');
    $check($throws(fn() => Workspace::restoreProject((int)$row['id']), yii\web\NotFoundHttpException::class), 'a restored entry is no longer in the trash');
    // Purged by its term at the executor: the record follows at the next look at the trash.
    $db->createCommand()->update(Workspace::TRASH, ['state' => 'trashed'], ['id' => $row['id']])->execute();
    $answers['~^GET /trash~'] = [200, ['items' => []]];
    $check(Workspace::trashList()['items'] === [] && (new Query())->from(Workspace::TRASH)->where(['id' => $row['id']])->select('state')->scalar() === 'purged',
        'an entry the executor removed by its term becomes «purged» (the service never removes files itself)');

    // A deleted chat: its draft leaves the executor after the records; an unreachable executor does not keep the chat.
    $deleted = ChatApi::send(['message' => 'Удаляемый чат', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex', 'project' => $site], []);
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'deliveries' => 1, 'finished_at' => time()], ['chat_id' => $deleted['chatId']])->execute();
    $answers['~^DELETE /workspaces/' . $site . '/chats/' . $deleted['chatId'] . '$~'] = [200, ['deleted' => true]];
    $before = count($calls);
    ChatApi::delete((int)$deleted['chatId']);
    $sent = array_slice($calls, $before);
    $check(!(new Query())->from(ChatApi::CHAT)->where(['id' => $deleted['chatId']])->exists() && count($sent) === 1 && $sent[0]['method'] === 'DELETE'
        && $sent[0]['path'] === '/workspaces/' . $site . '/chats/' . $deleted['chatId'], 'deleting a chat: the records go, then its draft at the executor (DELETE by project and chat)');
    $quiet = ChatApi::send(['message' => 'Чат без поручений у исполнителя', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex', 'project' => $site], []);
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['chat_id' => $quiet['chatId']])->execute();
    $before = count($calls);
    ChatApi::delete((int)$quiet['chatId']);
    $check(count($calls) === $before, 'a chat no run of which reached the executor is deleted without asking it');
    $offline = ChatApi::send(['message' => 'Исполнитель недоступен', 'clientKey' => 'ws-' . bin2hex(random_bytes(8)), 'engine' => 'codex', 'project' => $site], []);
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'deliveries' => 1, 'finished_at' => time()], ['chat_id' => $offline['chatId']])->execute();
    $answers['down'] = true;
    ChatApi::delete((int)$offline['chatId']);
    $answers['down'] = false;
    $check(!(new Query())->from(ChatApi::CHAT)->where(['id' => $offline['chatId']])->exists(), 'the executor unreachable: the chat is deleted anyway (its draft goes at the daily reconciliation)');

    // The daily reconciliation: an orphan draft, a site with attachments only, a deleted site, a disabled site coming back.
    $answers['~^GET /workspaces/' . $site . '/usage~'] = [200, ['project' => $site, 'used' => 5 * 1048576, 'quota' => 2048 * 1048576, 'percent' => 0.2, 'parts' => ['repo' => 100],
        'measuredAt' => $now, 'chats' => [['chat' => $chatId, 'state' => 'active', 'bytes' => 100], ['chat' => (int)$offline['chatId'], 'state' => 'active', 'bytes' => 50]]]];
    $answers['~^DELETE /workspaces/' . $site . '/chats/' . $offline['chatId'] . '$~'] = [200, ['deleted' => true]];
    $otherSite = (int)(new Query())->from('{{%cms_site}}')->where(['!=', 'id', $site])->orderBy('id')->select('id')->scalar();
    $db->createCommand()->insert(ChatApi::CHAT, ['owner_id' => $user, 'site_id' => $otherSite, 'ai_project_id' => testSiteProject($otherSite), 'engine' => 'codex', 'title' => 'Только вложение', 'updated_at' => time()])->execute();
    $onlyAttachments = (int)$db->lastInsertID;
    $db->createCommand()->insert(ChatApi::MESSAGE, ['chat_id' => $onlyAttachments, 'role' => 'user', 'text' => 'x', 'created_at' => time()])->execute();
    $db->createCommand()->insert(ChatApi::ATTACHMENT, ['message_id' => (int)$db->lastInsertID, 'name' => 'a.txt', 'size' => 1, 'kind' => 'file',
        'store_key' => $otherSite . '/' . hash('sha256', 'a'), 'sha256' => hash('sha256', 'a')])->execute();
    $answers['~^GET /workspaces/' . $otherSite . '/usage~'] = [200, ['project' => $otherSite, 'used' => 1, 'quota' => 2048 * 1048576, 'parts' => ['repo' => 0, 'store' => 1], 'chats' => [], 'measuredAt' => $now]];
    $answers['~^POST /store/' . $otherSite . '/sweep$~'] = [200, ['project' => $otherSite, 'kept' => 1, 'marked' => 0, 'removed' => 0]];
    $gone = 980000 + random_int(0, 9999); // below the numbers of new projects: an explicit number moves the counter
    $db->createCommand()->insert(ChatApi::CHAT, ['owner_id' => $user, 'site_id' => $gone, 'ai_project_id' => testSiteProject($gone), 'engine' => 'codex', 'title' => 'Чат удалённого сайта', 'updated_at' => time()])->execute();
    $goneChat = (int)$db->lastInsertID;
    $goneTrash = $gone . '-' . $now;
    $answers['~^POST /workspaces/' . $gone . '/trash$~'] = [200, ['state' => 'trashed', 'project' => $gone, 'trash' => ['id' => $goneTrash, 'project' => $gone, 'state' => 'trashed',
        'reason' => 'site_deleted', 'trashedAt' => $now, 'purgeAt' => $now + 30 * 86400000, 'chats' => [$goneChat], 'bytes' => 1]]];
    $answers['~^GET /trash~'] = [200, ['items' => [['id' => $goneTrash, 'project' => $gone, 'state' => 'trashed', 'bytes' => 1, 'trashedAt' => $now, 'purgeAt' => $now + 30 * 86400000, 'chats' => [$goneChat]]]]];
    $before = count($calls);
    $summary = skeeks\cms\ai\service\StorageSync::run();
    $sent = array_map(static fn($c) => $c['method'] . ' ' . $c['path'], array_slice($calls, $before));
    $check(in_array('DELETE /workspaces/' . $site . '/chats/' . $offline['chatId'], $sent, true) && $summary['orphanDrafts'] === 1,
        'reconciliation: a draft of a chat no longer in the CRM is given back to the executor');
    $check(in_array('POST /store/' . $otherSite . '/sweep', $sent, true) && !in_array('GET /workspaces/' . $otherSite . '/index', $sent, true),
        'reconciliation: a project with attachments only (no run reached the executor) gets its store cleaned, no folder is opened for it');
    $goneRow = (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $gone])->one();
    $check(in_array('POST /workspaces/' . $gone . '/trash', $sent, true) && ($goneRow['state'] ?? '') === 'site_deleted',
        'reconciliation: the project of a deleted site goes to the trash, the project marked «site_deleted»');
    $goneChatRow = (new Query())->from(ChatApi::CHAT)->where(['id' => $goneChat])->one();
    $check($goneChatRow['workspace_state'] === 'removed' && $summary['trashed'] >= 1, 'its chats are «without files»');
    $before = count($calls);
    skeeks\cms\ai\service\StorageSync::run();
    $check(!in_array('POST /workspaces/' . $gone . '/trash', array_map(static fn($c) => $c['method'] . ' ' . $c['path'], array_slice($calls, $before)), true)
        && (new Query())->from(ChatApi::CHAT)->where(['id' => $goneChat])->exists(), 'the next pass does not trash again; the chats stay while the files are in the trash');
    $answers['~^GET /trash~'] = [200, ['items' => []]];
    $db->createCommand()->update(Workspace::TABLE, ['state_at' => time() - 31 * 86400], ['ai_project_id' => $gone])->execute();
    $removed = skeeks\cms\ai\service\StorageSync::run();
    $check(!(new Query())->from(ChatApi::CHAT)->where(['id' => $goneChat])->exists() && !(new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $gone])->exists()
        && !(new Query())->from(Workspace::TRASH)->where(['ai_project_id' => $gone])->exists() && $removed['chatsRemoved'] === 1,
        'a deleted site, its files removed by the term and 30 days passed: its chats and records go (owner decision 6)');
    // A disabled site keeps its files (owner decision 20.12.2026): nothing is trashed, it is reconciled as before.
    $db->createCommand()->update('{{%cms_site}}', ['is_active' => 0], ['id' => $otherSite])->execute();
    $before = count($calls);
    skeeks\cms\ai\service\StorageSync::run();
    $sent = array_map(static fn($c) => $c['method'] . ' ' . $c['path'], array_slice($calls, $before));
    $check(!in_array('POST /workspaces/' . $otherSite . '/trash', $sent, true) && in_array('POST /store/' . $otherSite . '/sweep', $sent, true)
        && (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $otherSite])->select('state')->scalar() !== 'site_disabled'
        && (new Query())->from(ChatApi::CHAT)->where(['id' => $onlyAttachments])->select('workspace_state')->scalar() !== 'removed'
        && !(new Query())->from(Workspace::TRASH)->where(['ai_project_id' => $otherSite])->exists(),
        'a disabled site: its files are not trashed, its chats keep their files, its store is still cleaned');
    // An entry trashed as «site_disabled» before that decision comes back by itself, the site still disabled.
    $offTrash = $otherSite . '-' . $now;
    $answers['~^POST /workspaces/' . $otherSite . '/trash$~'] = [200, ['state' => 'trashed', 'project' => $otherSite, 'trash' => ['id' => $offTrash, 'project' => $otherSite, 'state' => 'trashed',
        'reason' => 'site_disabled', 'trashedAt' => $now, 'purgeAt' => $now + 30 * 86400000, 'chats' => [$onlyAttachments], 'bytes' => 1]]];
    $answers['~^GET /trash~'] = [200, ['items' => [['id' => $offTrash, 'project' => $otherSite, 'state' => 'trashed', 'bytes' => 1, 'trashedAt' => $now, 'purgeAt' => $now + 30 * 86400000, 'chats' => [$onlyAttachments]]]]];
    Workspace::moveToTrash($otherSite, 'site_disabled', null);
    $check((new Query())->from(ChatApi::CHAT)->where(['id' => $onlyAttachments])->select('workspace_state')->scalar() === 'removed', 'an older entry «site_disabled»: its chats are «without files»');
    $answers['~^POST /trash/' . $offTrash . '/restore$~'] = [200, ['state' => 'restored', 'project' => $otherSite, 'trash' => $offTrash, 'chats' => [$onlyAttachments]]];
    $backSummary = skeeks\cms\ai\service\StorageSync::run();
    $check($backSummary['restored'] === 1 && (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $otherSite])->select('state')->scalar() === 'active'
        && (new Query())->from(ChatApi::CHAT)->where(['id' => $onlyAttachments])->select('workspace_state')->scalar() === 'active', 'an older entry «site_disabled» comes back from the trash at the next pass, the chats have their files again');

    echo "OK: $checks checks — attachments in the executor's store, answer files and the agent's proposal, the draft state, the project pointer, uploads, deletes, transfer with a divergence and decisions per file, paths, a chat without a draft, an unreachable executor; storage: 507 in the window and on a message, usage, screenshot expiry, the daily reconciliation; life cycle: the project's trash (name typed, busy refused, chats without files, restore and its refusal, purged by the term), deleted chats at the executor, orphan drafts, attachments-only projects, deleted and disabled sites.\n";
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
