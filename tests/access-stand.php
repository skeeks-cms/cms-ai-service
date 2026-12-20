<?php
/**
 * SkeekS AI rights over HTTP on the local Windows stand (first launch, step З2).
 *
 * Every entry point of the panel (ai-panel/*), the executor bridge (ai-chat-store) and the
 * preview (ai-preview) is called as a guest, a client with the only role "user", an employee
 * without the SkeekS AI right, and an employee with the right on another employee's chat,
 * attachment and run. Positive controls prove that the refusals are the rights, not broken
 * requests. Fixtures (two chats, a message, an attachment, a finished run, a temporary right
 * of one employee, run tokens) are removed at the end. No engine, no executor, no external
 * network: nothing is queued (each sending call is refused before the queue).
 *
 * Run in the php container of the stand:
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/access-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\RunCredentials;

if (getenv('SKEEKS_AI_TEST') !== 'local') {
    throw new RuntimeException('Set SKEEKS_AI_TEST=local.');
}
define('ROOT_DIR', '/app');
require ROOT_DIR . '/vendor/skeeks/cms/bootstrap.php';
if (!defined('SKEEKS_LOCAL_STAND') || SKEEKS_LOCAL_STAND !== true) {
    throw new RuntimeException('Local stand required.');
}
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [
    Yiisoft\Config\Modifier\RecursiveMerge::groups('console', 'console-' . ENV, 'params', 'params-console-' . ENV),
], 'params-console-' . ENV);
new yii\console\Application($config->get('console-' . ENV));
Yii::$app->urlManager->hostInfo = 'http://localhost:8080';
Yii::$app->urlManager->baseUrl = '';
Yii::$app->urlManager->scriptUrl = '/index.php';

if (!AiAccess::configured()) {
    throw new RuntimeException('SkeekS AI is off on this stand: params cmsAi and the bridge key are required.');
}
$auth = Yii::$app->authManager;
$db = Yii::$app->db;
$base = getenv('SKEEKS_AI_TEST_URL') ?: 'http://nginx';
$host = 'localhost:8080';
$checks = 0;
$failures = [];

function expect(string $label, $actual, $expected): void
{
    global $checks, $failures;
    $checks++;
    $ok = is_array($expected) ? in_array($actual, $expected, true) : $actual === $expected;
    if (!$ok) {
        $failures[] = "$label: got " . var_export($actual, true) . ', expected ' . var_export($expected, true);
    }
}

/** @return array{0:int,1:string} status and body */
function http(string $method, string $path, ?string $jar, array $headers = [], $body = null): array
{
    global $base, $host;
    $curl = curl_init($base . $path);
    $options = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30,
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => array_merge(['Host: ' . $host], $headers),
    ];
    if ($jar !== null) {
        $options[CURLOPT_COOKIEJAR] = $jar;
        $options[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return [$status, is_string($response) ? $response : ''];
}

function login(int $userId): string
{
    $jar = tempnam(sys_get_temp_dir(), 'ai-access-');
    [$status] = http('GET', '/site?id=' . $userId, $jar);
    if (!in_array($status, [200, 302], true)) {
        throw new RuntimeException("Local login of user $userId failed ($status).");
    }
    return $jar;
}

function csrf(string $jar): string
{
    [$status, $html] = http('GET', '/~sxx/', $jar);
    if ($status === 302) {
        [$status, $html] = http('GET', '/~sxx/admin/admin-index/dashboard?pk=1', $jar);
    }
    if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $m)) {
        throw new RuntimeException('No CSRF token on the administration page.');
    }
    return html_entity_decode($m[1]);
}

function adminPage(string $jar): array
{
    $result = http('GET', '/~sxx/', $jar);
    return $result[0] === 302 ? http('GET', '/~sxx/admin/admin-index/dashboard?pk=1', $jar) : $result;
}

// Users of the stand by their roles: no fixed IDs.
$rolesOf = static fn(int $id): array => array_values(array_diff(array_keys($auth->getRolesByUser($id)), ['guest']));
$assigned = (new yii\db\Query())->from($auth->assignmentTable)->select('cms_user_id')->distinct()->column();
$client = $employee = $grantee = null;
foreach ($assigned as $id) {
    $id = (int)$id;
    $roles = $rolesOf($id);
    $active = (new yii\db\Query())->from('{{%cms_user}}')->where(['id' => $id, 'is_active' => 1])->exists();
    if (!$active) {
        continue;
    }
    if ($client === null && $roles === ['user']) {
        $client = $id;
    }
    $staff = !array_intersect($roles, ['root', 'admin']) && $auth->checkAccess($id, skeeks\cms\rbac\CmsManager::PERMISSION_ADMIN_ACCESS)
        && !$auth->checkAccess($id, AiAccess::PERMISSION);
    if ($staff && $employee === null) {
        $employee = $id;
    } elseif ($staff && $grantee === null) {
        $grantee = $id;
    }
}
$owner = 1;
if (!$client || !$employee || !$grantee || !$auth->checkAccess($owner, AiAccess::PERMISSION)) {
    throw new RuntimeException('The stand needs a client, two employees without the SkeekS AI right and user 1 with it (rbac/init).');
}

// The site the stand answers on localhost:8080: the one of the existing panel chats, else the default site.
$site = (int)((new yii\db\Query())->from('{{%cms_ai_chat}}')->orderBy(['id' => SORT_DESC])->select('site_id')->scalar()
    ?: (new yii\db\Query())->from('{{%cms_site}}')->where(['is_default' => 'Y'])->select('id')->scalar());
$created = ['chats' => [], 'tokens' => []];
$exit = 0;
try {
    // Fixtures: the owner's chat with a message, an attachment and a finished run; the grantee's chat.
    $now = time();
    $chat = static function (int $userId, string $engine) use ($db, $site, $now, &$created): int {
        $db->createCommand()->insert('{{%cms_ai_chat}}', [
            'owner_id' => $userId, 'site_id' => $site, 'engine' => $engine,
            'title' => 'Проверка прав SkeekS AI ' . $now, 'updated_at' => $now,
        ])->execute();
        return $created['chats'][] = (int)$db->lastInsertID;
    };
    $chatA = $chat($owner, 'codex');
    $db->createCommand()->insert('{{%cms_ai_chat_message}}', ['chat_id' => $chatA, 'role' => 'user', 'text' => 'Проверка прав', 'created_at' => $now])->execute();
    $messageA = (int)$db->lastInsertID;
    // Attachment bytes live in the executor's store (step З1в-7: no content column); the stand's executor keeps them.
    $secret = \skeeks\cms\ai\service\Workspace::store($site, 'secret');
    $db->createCommand()->insert('{{%cms_ai_attachment}}', ['message_id' => $messageA, 'name' => 'access.txt', 'size' => 6, 'kind' => 'file',
        'store_key' => $secret['key'], 'sha256' => $secret['sha256'], 'mime' => 'text/plain'])->execute();
    $fileA = (int)$db->lastInsertID;
    $db->createCommand()->insert('{{%cms_ai_run}}', [
        'chat_id' => $chatA, 'message_id' => $messageA, 'request_key' => hash('sha256', 'access|' . $now), 'engine' => 'codex',
        'status' => 'succeeded', 'state' => '{}', 'created_by' => $owner, 'created_at' => $now, 'updated_at' => $now, 'finished_at' => $now,
    ])->execute();
    $runA = (int)$db->lastInsertID;
    $chatB = $chat($grantee, 'codex');

    // Run tokens of the executor bridge for each user (the bridge checks the token, then the right).
    $tokens = [];
    foreach (['owner' => $owner, 'employee' => $employee, 'client' => $client, 'grantee' => $grantee] as $name => $id) {
        $tokens[$name] = $created['tokens'][] = RunCredentials::issue($id);
    }
    $bridge = static function (?string $token, array $data): int {
        $headers = ['Content-Type: application/json', 'X-Skeeks-AI-Bridge: ' . AiAccess::bridgeKey()];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        return http('POST', '/ai-chat-store/index', null, $headers, json_encode($data))[0];
    };

    // Every entry point; {A} is the owner's chat, {F} its attachment, {R} its run.
    $gets = [
        '/ai-panel/api?op=history', '/ai-panel/api?op=history&chat={A}', '/ai-panel/api?op=events&chat={A}&after=0',
        '/ai-panel/api?op=file&chat={A}&id={F}', '/ai-panel/api?op=settings', '/ai-panel/api?op=usage&chat={A}',
        '/ai-panel/sidebar', '/ai-panel/files?op=list', '/ai-panel/files?op=list&chat={A}', '/ai-panel/files?op=read&path=a.txt',
        '/ai-panel/files?op=read&path=a.txt&chat={A}', '/ai-panel/files?op=archive', '/ai-panel/files?op=diff&chat={A}',
    ];
    $posts = [
        '/ai-panel/api?op=message' => ['message' => 'Проверка', 'clientKey' => 'access-check-0000000001', 'engine' => 'codex'],
        '/ai-panel/api?op=confirm' => ['chatId' => '{A}', 'id' => 'x'],
        '/ai-panel/api?op=reject' => ['chatId' => '{A}', 'id' => 'x'],
        '/ai-panel/api?op=cancel' => ['chatId' => '{A}', 'runId' => '{R}'],
        '/ai-panel/api?op=steer' => ['chatId' => '{A}', 'runId' => '{R}', 'message' => 'x'],
        '/ai-panel/api?op=settings' => ['instructions' => '', 'skills' => '', 'revision' => 0],
        '/ai-panel/api?op=rename' => ['chatId' => '{A}', 'title' => 'x'],
        '/ai-panel/api?op=delete' => ['chatId' => '{A}'],
        '/ai-panel/sidebar' => ['id' => '{A}', 'pin' => true],
        '/ai-panel/files?op=upload' => ['path' => 'a.txt'],
        '/ai-panel/files?op=delete' => ['path' => 'a.txt'],
        '/ai-panel/files?op=transfer' => ['chat' => '{A}'],
        '/ai-panel/files?op=refresh' => ['chat' => '{A}'],
        '/ai-panel/files?op=dismiss' => ['chat' => '{A}'],
        '/ai-panel/files?op=save' => ['chat' => '{A}', 'id' => '{F}', 'path' => 'a.txt'],
    ];
    $fill = static function ($value) use ($chatA, $fileA, $runA) {
        $map = ['{A}' => $chatA, '{F}' => $fileA, '{R}' => $runA];
        if (is_string($value)) {
            return $map[$value] ?? strtr($value, array_map('strval', $map));
        }
        return is_array($value) ? array_map(static fn($v) => is_array($v) ? $v : ($map[$v] ?? $v), $value) : $value;
    };

    // 1. Guest, client and employee without the right: 403 on every panel point, the button is absent.
    $denied = ['guest' => null, 'client' => login($client), 'employee' => login($employee)];
    foreach ($denied as $who => $jar) {
        foreach ($gets as $path) {
            expect("$who GET $path", http('GET', $fill($path), $jar)[0], 403);
        }
        foreach ($posts as $path => $data) {
            expect("$who POST $path", http('POST', $path, $jar, ['Content-Type: application/json'], json_encode($fill($data)))[0], 403);
        }
        expect("$who preview", http('GET', '/ai-preview/view?id=1', $jar)[0], 404);
    }
    [$status, $html] = adminPage($denied['employee']);
    expect('employee admin page opens', $status, 200);
    expect('employee admin page has no SkeekS AI button', substr_count($html, 'data-sx-ai-open'), 0);
    [$status, $html] = adminPage($denied['client']);
    expect('client admin page has no SkeekS AI button', substr_count($html, 'data-sx-ai-open'), 0);

    // 2. The executor bridge: the owner's token reads the owner's chat (control); a token of a user
    //    without the right is refused, a token of another employee with the right finds nothing.
    expect('bridge owner own chat (control)', $bridge($tokens['owner'], ['op' => 'get', 'id' => $chatA]), 200);
    expect('bridge without the key', http('POST', '/ai-chat-store/index', null, ['Authorization: Bearer ' . $tokens['owner']], json_encode(['op' => 'get', 'id' => $chatA]))[0], 403);
    expect('bridge employee without the right', $bridge($tokens['employee'], ['op' => 'get', 'id' => $chatA]), 403);
    expect('bridge client', $bridge($tokens['client'], ['op' => 'get', 'id' => $chatA]), 403);
    expect('bridge employee without the right, file', $bridge($tokens['employee'], ['op' => 'file', 'id' => $chatA, 'fileId' => $fileA]), 403);

    // 3. An employee with the right (temporary assignment) on the owner's chat, attachment and run.
    $auth->assign($auth->getPermission(AiAccess::PERMISSION), $grantee);
    $auth->invalidateCache();
    $jar = login($grantee);
    [$status, $html] = adminPage($jar);
    expect('grantee admin page has the SkeekS AI button', substr_count($html, 'data-sx-ai-open') > 0, true);
    $token = csrf($jar);
    $post = static fn(string $op, array $data) => http('POST', '/ai-panel/api?op=' . $op, $jar,
        ['Content-Type: application/json', 'X-CSRF-Token: ' . $token], json_encode($data))[0];
    [$status, $body] = http('GET', '/ai-panel/api?op=history', $jar);
    expect('grantee history (control)', $status, 200);
    expect('grantee without engine rights sees no engine', json_encode(json_decode($body, true)['engines'] ?? null), '[]');
    expect('grantee own chat (control)', http('GET', '/ai-panel/api?op=history&chat=' . $chatB, $jar)[0], 200);
    expect('grantee other chat', http('GET', '/ai-panel/api?op=history&chat=' . $chatA, $jar)[0], 404);
    expect('grantee other events', http('GET', '/ai-panel/api?op=events&chat=' . $chatA . '&after=0', $jar)[0], 404);
    expect('grantee other attachment', http('GET', "/ai-panel/api?op=file&chat=$chatA&id=$fileA", $jar)[0], 404);
    expect('grantee other attachment through own chat', http('GET', "/ai-panel/api?op=file&chat=$chatB&id=$fileA", $jar)[0], 404);
    expect('grantee other usage', http('GET', '/ai-panel/api?op=usage&chat=' . $chatA, $jar)[0], 404);
    expect('grantee confirm other', $post('confirm', ['chatId' => $chatA, 'id' => 'x']), 404);
    expect('grantee reject other', $post('reject', ['chatId' => $chatA, 'id' => 'x']), 404);
    expect('grantee cancel other', $post('cancel', ['chatId' => $chatA, 'runId' => $runA]), 404);
    expect('grantee cancel other run through own chat', $post('cancel', ['chatId' => $chatB, 'runId' => $runA]), 404);
    expect('grantee steer other', $post('steer', ['chatId' => $chatA, 'runId' => $runA, 'message' => 'x']), 404);
    expect('grantee rename other', $post('rename', ['chatId' => $chatA, 'title' => 'x']), 404);
    expect('grantee delete other', $post('delete', ['chatId' => $chatA]), 404);
    expect('grantee message to other chat', $post('message', ['chatId' => $chatA, 'message' => 'x', 'clientKey' => 'access-check-0000000002']), 404);
    expect('grantee pin other chat', http('POST', '/ai-panel/sidebar', $jar, ['Content-Type: application/json', 'X-CSRF-Token: ' . $token], json_encode(['id' => $chatA, 'pin' => true]))[0], 404);
    expect('grantee new chat without the engine right', $post('message', ['message' => 'x', 'clientKey' => 'access-check-0000000003', 'engine' => 'codex']), 403);
    expect('grantee own chat without the engine right', $post('message', ['chatId' => $chatB, 'message' => 'x', 'clientKey' => 'access-check-0000000004']), 403);
    expect('grantee settings save (administrators only)', $post('settings', ['instructions' => '', 'skills' => '', 'revision' => 0]), 403);
    expect('bridge grantee other chat', $bridge($tokens['grantee'], ['op' => 'get', 'id' => $chatA]), 404);
    expect('bridge grantee own chat (control)', $bridge($tokens['grantee'], ['op' => 'get', 'id' => $chatB]), 200);
    // 4. Files of the project and of chats (step З1в-5): another employee's draft, its changes, transfer and attachments
    //    are not found; without the right on the site's sections the project's files are refused (403).
    $files = static fn(string $op, array $data) => http('POST', '/ai-panel/files?op=' . $op, $jar,
        ['Content-Type: application/json', 'X-CSRF-Token: ' . $token], json_encode($data))[0];
    foreach (['list', 'diff', 'archive'] as $op) {
        expect("grantee files $op of other chat", http('GET', "/ai-panel/files?op=$op&chat=$chatA", $jar)[0], 404);
    }
    expect('grantee files read in other draft', http('GET', "/ai-panel/files?op=read&path=a.txt&chat=$chatA", $jar)[0], 404);
    expect('grantee transfer other chat', $files('transfer', ['chat' => $chatA]), 404);
    expect('grantee refresh other chat', $files('refresh', ['chat' => $chatA]), 404);
    expect('grantee dismiss proposal of other chat', $files('dismiss', ['chat' => $chatA]), 404);
    expect('grantee delete in other draft', $files('delete', ['chat' => $chatA, 'path' => 'a.txt']), 404);
    expect('grantee save other attachment', $files('save', ['chat' => $chatA, 'id' => $fileA, 'path' => 'a.txt']), 404);
    // The project's trash (step З1в-7): the administrator's right, checked by the service.
    expect('grantee (not an administrator): the trash list', http('GET', '/ai-panel/files?op=trash', $jar)[0], 403);
    expect('grantee (not an administrator): delete the project\'s files', $files('removeProject', ['confirm' => 'x']), 403);
    expect('grantee (not an administrator): restore from the trash', $files('restore', ['id' => 1]), 403);
    expect('grantee save other attachment through own chat', $files('save', ['chat' => $chatB, 'id' => $fileA, 'path' => 'a.txt']), 404);
    [$status, $body] = http('GET', '/ai-panel/files?op=list', $jar);
    $readable = $status === 200;
    $writable = $readable && !empty(json_decode($body, true)['canWrite']);
    expect('grantee project list: allowed only with the right on the site sections', $status, $readable ? 200 : 403);
    expect('grantee own draft before any run', http('GET', "/ai-panel/files?op=list&chat=$chatB", $jar)[0], $readable ? 200 : 403);
    if (!$writable) {
        expect('grantee without the write right: delete in the project', $files('delete', ['path' => 'a.txt']), 403);
        expect('grantee without the write right: transfer of own chat', $files('transfer', ['chat' => $chatB]), 403);
        expect('grantee without the write right: save own attachment', $files('save', ['chat' => $chatB, 'id' => $fileA, 'path' => 'a.txt']), [403, 404]);
    }
    $ownerJar = login($owner);
    [$status, $body] = http('GET', "/ai-panel/files?op=list&chat=$chatA", $ownerJar);
    expect('owner own draft before any run (control): no draft, executor not asked', [$status, json_decode($body, true)['draft'] ?? null], [[200, false]]);
    expect('owner own attachment (control)', http('GET', "/ai-panel/api?op=file&chat=$chatA&id=$fileA", $ownerJar), [[200, 'secret']]);
    expect('owner project list (control)', http('GET', '/ai-panel/files?op=list', $ownerJar)[0], 200);
    expect('owner (administrator) trash list (control)', http('GET', '/ai-panel/files?op=trash', $ownerJar)[0], 200);
    $ownerPost = static fn(string $op, array $body) => http('POST', '/ai-panel/files?op=' . $op, $ownerJar, ['Content-Type: application/json', 'X-CSRF-Token: ' . csrf($ownerJar)], json_encode($body))[0];
    expect('owner: deleting the project\'s files needs the project\'s name typed (control, nothing deleted)', $ownerPost('removeProject', ['confirm' => 'не то название']), 400);

    expect('owner chat untouched', (new yii\db\Query())->from('{{%cms_ai_chat}}')->where(['id' => $chatA])->select('title')->scalar(), 'Проверка прав SkeekS AI ' . $now);
    expect('no run was created', (int)(new yii\db\Query())->from('{{%cms_ai_run}}')->where(['chat_id' => $created['chats']])->count(), 1);

    echo $failures ? '' : "OK: $checks checks — guest, client, employee without the right, another employee's chat, attachment and run, the bridge, engine rights, files of the project and of another employee's draft (grantee: " . ($readable ? 'reads' : 'cannot read') . ' the project, ' . ($writable ? 'writes' : 'cannot write') . ").\n";
    if ($failures) {
        fwrite(STDERR, implode("\n", $failures) . "\nFAILED: " . count($failures) . " of $checks\n");
        $exit = 1;
    }
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n");
    $exit = 1;
} finally {
    if ($auth->getAssignment(AiAccess::PERMISSION, $grantee)) {
        $auth->revoke($auth->getPermission(AiAccess::PERMISSION), $grantee);
        $auth->invalidateCache();
    }
    foreach ($created['tokens'] as $plain) {
        RunCredentials::revoke($plain);
    }
    if ($created['chats']) {
        $db->createCommand()->delete('{{%cms_ai_chat}}', ['id' => $created['chats']])->execute();
    }
}
exit($exit);
