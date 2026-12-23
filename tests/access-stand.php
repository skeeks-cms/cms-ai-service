<?php
/**
 * SkeekS AI rights over HTTP on the local Windows stand (first launch, step З2).
 *
 * Every entry point of the panel (ai-panel/*), the executor bridge (ai-chat-store) and the
 * preview (ai-preview) is called as a guest, a client with the only role "user", an employee
 * without the SkeekS AI right, and an employee with the right on another employee's chat,
 * attachment and run. The keys of a run are told apart: the link key opens its bridge and nothing of REST and MCP, the CRM
 * token opens REST and not the bridge. Positive controls prove that the refusals are the rights, not broken
 * requests. Fixtures (two chats, a message, an attachment, a finished run, a temporary right
 * of one employee, run tokens, companies with a card block) are removed at the end. No engine, no executor, no external
 * network: nothing is queued (each sending call is refused before the queue).
 *
 * Run in the php container of the stand:
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/access-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\Projects;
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
    // A project of the owner with his chat in it; the grantee's chat is without a project.
    $db->createCommand()->insert('{{%cms_ai_project}}', ['site_id' => $site, 'kind' => 'project', 'name' => 'Проверка прав ' . $now, 'owner_id' => $owner, 'created_at' => $now,
        'instructions' => '', 'skills' => '', 'revision' => 0])->execute();
    $project = $created['project'] = (int)$db->lastInsertID;
    $hidden = Projects::personal($site, $owner);
    $chat = static function (int $userId, string $engine, int $project) use ($db, $site, $now, &$created): int {
        $db->createCommand()->insert('{{%cms_ai_chat}}', [
            'owner_id' => $userId, 'site_id' => $site, 'ai_project_id' => $project, 'engine' => $engine,
            'title' => 'Проверка прав SkeekS AI ' . $now, 'updated_at' => $now,
        ])->execute();
        return $created['chats'][] = (int)$db->lastInsertID;
    };
    $chatA = $chat($owner, 'codex', $project);
    $db->createCommand()->insert('{{%cms_ai_chat_message}}', ['chat_id' => $chatA, 'role' => 'user', 'text' => 'Проверка прав', 'created_at' => $now])->execute();
    $messageA = (int)$db->lastInsertID;
    // Attachment bytes live in the executor's store (step З1в-7: no content column); the stand's executor keeps them.
    $secret = \skeeks\cms\ai\service\Workspace::store($project, 'secret');
    $db->createCommand()->insert('{{%cms_ai_attachment}}', ['message_id' => $messageA, 'name' => 'access.txt', 'size' => 6, 'kind' => 'file',
        'store_key' => $secret['key'], 'sha256' => $secret['sha256'], 'mime' => 'text/plain'])->execute();
    $fileA = (int)$db->lastInsertID;
    $db->createCommand()->insert('{{%cms_ai_run}}', [
        'chat_id' => $chatA, 'message_id' => $messageA, 'request_key' => hash('sha256', 'access|' . $now), 'engine' => 'codex',
        'status' => 'succeeded', 'state' => '{}', 'created_by' => $owner, 'created_at' => $now, 'updated_at' => $now, 'finished_at' => $now,
    ])->execute();
    $runA = (int)$db->lastInsertID;
    $chatB = $chat($grantee, 'codex', Projects::personal($site, $grantee));

    // A run of each user with its link key and its CRM token. It is going only while the bridge is called: a working run would
    // close the chat for the other checks.
    $tokens = $links = $runs = [];
    foreach (['owner' => [$owner, $chatA], 'employee' => [$employee, $chatA], 'client' => [$client, $chatA], 'grantee' => [$grantee, $chatB]] as $name => [$id, $chatOf]) {
        $tokens[$name] = $created['tokens'][] = RunCredentials::issue($id);
        [$links[$name], $hash] = RunCredentials::link();
        $db->createCommand()->insert('{{%cms_ai_run}}', ['chat_id' => $chatOf, 'message_id' => $messageA, 'request_key' => hash('sha256', $name . $now), 'engine' => 'codex', 'status' => 'succeeded', 'state' => '{}',
            'created_by' => $id, 'created_at' => $now, 'updated_at' => $now, 'finished_at' => $now, 'credential' => RunCredentials::encrypt($tokens[$name]), 'link_hash' => $hash, 'lease' => 'lease-' . $name])->execute();
        $runs[$name] = (int)$db->lastInsertID;
    }
    $bridge = static function (string $who, array $data, ?string $key = null, string $status = 'running') use ($db, $links, $runs): int {
        $db->createCommand()->update('{{%cms_ai_run}}', ['status' => $status], ['id' => $runs[$who]])->execute();
        try {
            return http('POST', '/ai-chat-store/index', null, ['Content-Type: application/json', 'X-Skeeks-AI-Bridge: ' . AiAccess::bridgeKey(), 'Authorization: Bearer ' . ($key ?? $links[$who])],
                json_encode($data + ['run' => $runs[$who], 'lease' => 'lease-' . $who]))[0];
        } finally {
            $db->createCommand()->update('{{%cms_ai_run}}', ['status' => 'succeeded'], ['id' => $runs[$who]])->execute();
        }
    };
    $bearer = static function (?string $token, array $data): int {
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
        '/ai-panel/sidebar?q=x', '/ai-panel/api?op=history&new=1', '/ai-panel/projects?op=list', '/ai-panel/projects?op=get&id={P}', '/ai-panel/projects?op=chats&id={P}',
        '/ai-panel/projects?op=candidates&id={P}', '/ai-panel/projects?op=payers', '/ai-panel/projects?op=target&id={P}', '/ai-panel/projects?op=sites', '/ai-panel/projects?op=free', '/ai-panel/projects?op=record&record=quick_site:1', '/ai-panel/projects?op=card&record=quick_site:1',
        '/ai-panel/projects?op=records&kind=cms_company', '/ai-panel/projects?op=record&record=cms_company:1', '/ai-panel/projects?op=card&record=cms_company:1',
    ];
    $posts = [
        '/ai-panel/api?op=message' => ['message' => 'Проверка', 'clientKey' => 'access-check-0000000001', 'engine' => 'codex'],
        '/ai-panel/api?op=confirm' => ['chatId' => '{A}', 'id' => 'x'],
        '/ai-panel/api?op=reject' => ['chatId' => '{A}', 'id' => 'x'],
        '/ai-panel/api?op=cancel' => ['chatId' => '{A}', 'runId' => '{R}'],
        '/ai-panel/api?op=steer' => ['chatId' => '{A}', 'runId' => '{R}', 'message' => 'x'],
        '/ai-panel/api?op=approval' => ['chatId' => '{A}', 'mode' => 'ask'],
        '/ai-panel/api?op=revert' => ['chatId' => '{A}', 'message' => 1],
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
        '/ai-panel/projects?op=create' => ['name' => 'x'],
        '/ai-panel/projects?op=update' => ['id' => '{P}', 'name' => 'x'],
        '/ai-panel/projects?op=archive' => ['id' => '{P}'],
        '/ai-panel/projects?op=unarchive' => ['id' => '{P}'],
        '/ai-panel/projects?op=delete' => ['id' => '{P}', 'confirm' => 'x'],
        '/ai-panel/projects?op=restore' => ['id' => '{P}'],
        '/ai-panel/projects?op=addMember' => ['id' => '{P}', 'user' => 1],
        '/ai-panel/projects?op=removeMember' => ['id' => '{P}', 'user' => 1],
        '/ai-panel/projects?op=link' => ['id' => '{P}', 'record' => 'cms_company:1'],
        '/ai-panel/projects?op=unlink' => ['id' => '{P}', 'link' => 1],
        '/ai-panel/projects?op=target' => ['id' => '{P}', 'record' => 'quick_site:1'],
        '/ai-panel/projects?op=createFor' => ['record' => 'cms_company:1', 'name' => 'x', 'after' => 0],
    ];
    $fill = static function ($value) use ($chatA, $fileA, $runA, $project) {
        $map = ['{A}' => $chatA, '{F}' => $fileA, '{R}' => $runA, '{P}' => $project];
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
    expect('bridge owner own chat (control)', $bridge('owner', ['op' => 'get', 'id' => $chatA]), 200);
    expect('bridge without the key', http('POST', '/ai-chat-store/index', null, ['Authorization: Bearer ' . $links['owner']], json_encode(['op' => 'get', 'id' => $chatA, 'run' => $runs['owner'], 'lease' => 'lease-owner']))[0], 403);
    expect('bridge employee without the right', $bridge('employee', ['op' => 'get', 'id' => $chatA]), 403);
    expect('bridge client', $bridge('client', ['op' => 'get', 'id' => $chatA]), 403);
    expect('bridge employee without the right, file', $bridge('employee', ['op' => 'file', 'id' => $chatA, 'fileId' => $fileA]), 403);

    // The link key: this run, this chat, the latest lease, while the run is going, operations of a run only.
    expect('link key: the attachment of its chat (control)', $bridge('owner', ['op' => 'file', 'id' => $chatA, 'fileId' => $fileA]), 200);
    expect('link key: another lease', $bridge('owner', ['op' => 'get', 'id' => $chatA, 'lease' => 'lease-old']), 403);
    expect('link key: no lease', $bridge('owner', ['op' => 'get', 'id' => $chatA, 'lease' => null]), 403);
    expect('link key: another run of the chat', $bridge('owner', ['op' => 'get', 'id' => $chatA, 'run' => $runA]), 403);
    expect('link key: another chat', $bridge('owner', ['op' => 'get', 'id' => $chatB]), 403);
    expect('link key: a finished run', $bridge('owner', ['op' => 'get', 'id' => $chatA], null, 'succeeded'), 403);
    // An ordinary run never writes on a site by itself, and nobody's action is reported by another run's key.
    expect('link key: a change of the site by an ordinary run', $bridge('owner', ['op' => 'agentAct', 'id' => $chatA, 'ref' => str_repeat('a', 20), 'tool' => 'cms_tree_update', 'args' => ['id' => 1]]), 403);
    expect('link key: a change of the site in another chat', $bridge('owner', ['op' => 'agentActed', 'id' => $chatB, 'ref' => str_repeat('a', 20), 'state' => 'done']), 403);
    foreach (['settings', 'saveSettings', 'draftStep', 'nothing'] as $op) {
        expect("link key: $op is no operation of a run", $bridge('owner', ['op' => $op, 'id' => $chatA, 'project' => $project]), 403);
    }
    expect('link key: of another employee\'s run', $bridge('owner', ['op' => 'get', 'id' => $chatA], $links['grantee']), 403);
    expect('no JSON in the bridge', http('POST', '/ai-chat-store/index', null, ['X-Skeeks-AI-Bridge: ' . AiAccess::bridgeKey(), 'Authorization: Bearer ' . $links['owner']], 'x')[0], 400);
    // The two keys of one run open different doors.
    $db->createCommand()->update('{{%cms_ai_run}}', ['status' => 'running'], ['id' => $runs['owner']])->execute();
    $rest = static fn(string $key, string $path, ?string $body = null): int => http($body === null ? 'GET' : 'POST', $path, null, ['Content-Type: application/json', 'Authorization: Bearer ' . $key, 'X-Skeeks-AI-Bridge: ' . AiAccess::bridgeKey()], $body)[0];
    $mcp = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    expect('CRM token: REST of the CRM (control)', $rest($tokens['owner'], '/cms/rest-api/tools/index'), 200);
    expect('link key: REST of the CRM', [$rest($links['owner'], '/cms/rest-api/tools/index'), $rest($links['owner'], '/cms/rest-api/tools/cms_task_list', '{}'), $rest($links['owner'], '/cms/rest-api')], [[401, 401, 401]]);
    expect('link key: MCP of the CRM', $rest($links['owner'], '/cms/mcp', $mcp), 401);
    expect('a key of a site: REST and MCP of the CRM', [$rest('qs' . bin2hex(random_bytes(24)), '/cms/rest-api/tools/index'), $rest('qs' . bin2hex(random_bytes(24)), '/cms/mcp', $mcp)], [[401, 401]]);
    foreach (['get', 'file', 'agentStart', 'agentEvent', 'agentFinish', 'previewTree'] as $op) {
        expect("CRM token: the bridge, $op", $bridge('owner', ['op' => $op, 'id' => $chatA, 'fileId' => $fileA, 'treeId' => 1], $tokens['owner']), 403);
    }
    // A run handed over by the service before link keys goes on with its only key after the update; no other run does.
    $db->createCommand()->update('{{%cms_ai_run}}', ['link_hash' => null], ['id' => $runs['owner']])->execute();
    expect('CRM token: a run handed over before link keys', $bridge('owner', ['op' => 'get', 'id' => $chatA], $tokens['owner']), 200);
    expect('CRM token: the same key for another run', $bridge('owner', ['op' => 'get', 'id' => $chatA, 'run' => $runs['employee']], $tokens['owner']), 403);
    $db->createCommand()->update('{{%cms_ai_run}}', ['link_hash' => hash('sha256', $links['owner'])], ['id' => $runs['owner']])->execute();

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
    expect('grantee mode of other', [$post('approval', ['chatId' => $chatA, 'mode' => 'auto']), $post('approval', ['chatId' => $chatA, 'mode' => 'ask'])], [[404, 404]]);
    expect('grantee: take back changes in a chat of another', [$post('revert', ['chatId' => $chatA, 'message' => 1]), http('GET', "/ai-panel/api?op=revertPlan&chat=$chatA&message=1", $jar)[0], http('GET', "/ai-panel/api?op=revert&chat=$chatB&message=1", $jar)[0]], [[404, 404, 405]]);
    expect('grantee: nothing to take back in the own chat', [$post('revert', ['chatId' => $chatB, 'message' => 1]), http('GET', "/ai-panel/api?op=revertPlan&chat=$chatB&message=1", $jar)[0]], [[409, 200]]);
    expect('grantee steer other', $post('steer', ['chatId' => $chatA, 'runId' => $runA, 'message' => 'x']), 404);
    expect('grantee rename other', $post('rename', ['chatId' => $chatA, 'title' => 'x']), 404);
    expect('grantee delete other', $post('delete', ['chatId' => $chatA]), 404);
    expect('grantee message to other chat', $post('message', ['chatId' => $chatA, 'message' => 'x', 'clientKey' => 'access-check-0000000002']), 404);
    expect('grantee pin other chat', http('POST', '/ai-panel/sidebar', $jar, ['Content-Type: application/json', 'X-CSRF-Token: ' . $token], json_encode(['id' => $chatA, 'pin' => true]))[0], 404);
    expect('grantee new chat without the engine right', $post('message', ['message' => 'x', 'clientKey' => 'access-check-0000000003', 'engine' => 'codex']), 403);
    expect('grantee own chat without the engine right', $post('message', ['chatId' => $chatB, 'message' => 'x', 'clientKey' => 'access-check-0000000004']), 403);
    expect('grantee settings save without a project', $post('settings', ['instructions' => '', 'skills' => '', 'revision' => 0]), 404);
    expect('bridge grantee other chat', $bridge('grantee', ['op' => 'get', 'id' => $chatA]), 403);
    expect('bridge grantee own chat (control)', $bridge('grantee', ['op' => 'get', 'id' => $chatB]), 200);
    // 4. Files of the project and of chats (step З1в-5): another employee's draft, its changes, transfer and attachments
    //    are not found.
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
    // The project's trash (step З1в-7) without a project of his own, and an entry of the trash by its number.
    expect('grantee: the trash list', http('GET', '/ai-panel/files?op=trash', $jar)[0], 404);
    expect('grantee: delete the project\'s files', $files('removeProject', ['confirm' => 'x']), 404);
    $db->createCommand()->insert('{{%cms_ai_workspace_trash}}', ['site_id' => $site, 'ai_project_id' => $project, 'trash_id' => $project . '-' . $now . '000', 'trashed_at' => $now, 'purge_at' => $now + 86400, 'updated_at' => $now])->execute();
    expect('grantee: restore from the trash', $files('restore', ['id' => (int)$db->lastInsertID]), 404);
    $db->createCommand()->delete('{{%cms_ai_workspace_trash}}', ['ai_project_id' => $project])->execute();
    expect('grantee save other attachment through own chat', $files('save', ['chat' => $chatB, 'id' => $fileA, 'path' => 'a.txt']), 404);
    // 5. A SkeekS AI project the grantee is not in, by its number at every address that takes one: not found. The chats of
    //    his own cannot be put into it either.
    foreach (['/ai-panel/files?op=list', '/ai-panel/files?op=read&path=a.txt', '/ai-panel/files?op=archive', '/ai-panel/files?op=trash', '/ai-panel/api?op=settings'] as $path) {
        foreach (['another project' => $project, 'the hidden project of the owner\'s chats' => $hidden, 'no such project' => 999999999, 'zero' => 0] as $what => $number) {
            expect("grantee $path, $what", http('GET', $path . '&project=' . $number, $jar)[0], 404);
        }
    }
    $upload = static function (array $fields) use ($jar, $token): int {
        $temp = tempnam(sys_get_temp_dir(), 'ai-up-');
        file_put_contents($temp, 'x');
        return http('POST', '/ai-panel/files?op=upload', $jar, ['X-CSRF-Token: ' . $token], $fields + ['path' => 'a.txt', 'file' => new CURLFile($temp, 'text/plain', 'a.txt')])[0];
    };
    foreach (['another project' => $project, 'the hidden project of the owner\'s chats' => $hidden] as $what => $number) {
        expect("grantee upload into $what", $upload(['project' => $number]), 404);
        expect("grantee delete a file in $what", $files('delete', ['project' => $number, 'path' => 'a.txt']), 404);
        expect("grantee delete the files of $what", $files('removeProject', ['project' => $number, 'confirm' => 'Проверка прав ' . $now]), 404);
        expect("grantee settings of $what", $post('settings', ['project' => $number, 'instructions' => '', 'skills' => '', 'revision' => 0]), 404);
        expect("grantee new chat in $what", $post('message', ['message' => 'x', 'clientKey' => 'access-check-0000000005', 'engine' => 'codex', 'project' => $number]), 404);
        expect("grantee own chat into $what", http('POST', '/ai-panel/sidebar', $jar, ['Content-Type: application/json', 'X-CSRF-Token: ' . $token], json_encode(['id' => $chatB, 'project' => $number]))[0], 404);
    }
    // 6. The operations of the window on projects (step П2): by the number of a project he is not in, of a hidden one, of none.
    $change = static fn(string $op, array $data): int => http('POST', '/ai-panel/projects?op=' . $op, $jar, ['Content-Type: application/json', 'X-CSRF-Token: ' . $token], json_encode($data))[0];
    $name = 'Проверка прав ' . $now;
    $manage = ['update' => ['name' => 'Угнан'], 'archive' => [], 'unarchive' => [], 'delete' => ['confirm' => $name], 'restore' => [], 'addMember' => ['user' => $grantee], 'removeMember' => ['user' => $owner], 'link' => ['record' => 'cms_company:1'], 'unlink' => ['link' => 1], 'target' => ['record' => null]];
    foreach (['another project' => $project, 'the hidden project of the owner\'s chats' => $hidden, 'the hidden project of the site' => $site, 'no such project' => 999999999, 'zero' => 0] as $what => $number) {
        foreach (['projects?op=get&id=', 'projects?op=target&id=', 'projects?op=chats&id=', 'projects?op=candidates&id='] as $path) {
            expect("grantee $path, $what", http('GET', '/ai-panel/' . $path . $number, $jar)[0], 404);
        }
        foreach ($manage as $op => $data) {
            expect("grantee projects $op, $what", $change($op, ['id' => $number] + $data), 404);
        }
        if ($number > 0) {
            expect("grantee a new chat in $what", http('GET', '/ai-panel/api?op=history&new=1&project=' . $number, $jar)[0], 404);
        }
    }
    foreach (['archived', 'deleted', 'active'] as $state) {
        expect("grantee projects of the state $state", http('GET', '/ai-panel/projects?op=list&state=' . $state, $jar), [[200, '{"projects":[]}']]);
    }
    $found = json_decode(http('GET', '/ai-panel/sidebar?q=' . rawurlencode($name), $jar)[1], true);
    expect('grantee search by the name of another project', [$found['projects'] ?? null, $found['chats'] ?? null], [[[], []]]);
    expect('grantee: a wrong method', [http('GET', '/ai-panel/projects?op=archive&id=' . $project, $jar)[0], $change('get', ['id' => $project]), $change('nothing', [])], [[405, 405, 405]]);
    expect('grantee: without the CSRF token', http('POST', '/ai-panel/projects?op=create', $jar, ['Content-Type: application/json'], json_encode(['name' => 'x']))[0], 400);
    expect('grantee upload into other draft', $upload(['chat' => $chatA]), 404);
    expect('grantee sees no project in the list', json_decode(http('GET', '/ai-panel/sidebar', $jar)[1], true)['projects'] ?? null, [[]]);
    expect('grantee own draft before any run', http('GET', "/ai-panel/files?op=list&chat=$chatB", $jar)[0], 200);
    expect('grantee transfer of own chat without a project', $files('transfer', ['chat' => $chatB]), 409);

    // A member of it: reads and writes, does not manage; the right on the site's sections is not asked.
    $db->createCommand()->insert('{{%cms_ai_project_member}}', ['ai_project_id' => $project, 'user_id' => $grantee, 'role' => 'member', 'created_at' => $now])->execute();
    expect('member: no right on the site\'s sections (control)', $auth->checkAccess($grantee, 'cms/admin-tree/index'), false);
    [$status, $body] = http('GET', '/ai-panel/files?op=list&project=' . $project, $jar);
    expect('member: the files of the project', [$status, json_decode($body, true)['canWrite'] ?? null, json_decode($body, true)['canAdmin'] ?? null], [[200, true, false]]);
    expect('member: upload', $upload(['project' => $project]), 200);
    expect('member: the file', http('GET', '/ai-panel/files?op=read&path=a.txt&project=' . $project, $jar), [[200, 'x']]);
    expect('member: delete a file', $files('delete', ['project' => $project, 'path' => 'a.txt']), 200);
    expect('member: saves the memory', $post('settings', ['project' => $project, 'instructions' => 'x', 'skills' => '', 'revision' => 0]), 200);
    expect('member: the trash', http('GET', '/ai-panel/files?op=trash&project=' . $project, $jar)[0], 403);
    expect('member: delete the project\'s files', $files('removeProject', ['project' => $project, 'confirm' => 'Проверка прав ' . $now]), 403);
    expect('member: another member\'s chat', http('GET', '/ai-panel/api?op=history&chat=' . $chatA, $jar)[0], 404);
    expect('member: another member\'s attachment', http('GET', "/ai-panel/api?op=file&chat=$chatA&id=$fileA", $jar)[0], 404);
    expect('member: own chat into the project', http('POST', '/ai-panel/sidebar', $jar, ['Content-Type: application/json', 'X-CSRF-Token: ' . $token], json_encode(['id' => $chatB, 'project' => $project]))[0], 200);
    // The page of the project: what a member sees, what he may not do.
    [$status, $body] = http('GET', '/ai-panel/projects?op=get&id=' . $project, $jar);
    $page = json_decode($body, true);
    expect('member: the page of the project', [$status, $page['project']['role'] ?? null, $page['project']['canEdit'] ?? null, $page['project']['canManage'] ?? null, array_column($page['chats'] ?? [], 'id')],
        [[200, 'member', true, false, [$chatB]]]);
    foreach (array_diff_key($manage, ['removeMember' => 1, 'link' => 1, 'unlink' => 1, 'target' => 1]) + ['removeMember' => ['user' => $owner]] as $op => $data) {
        expect("member: projects $op", $change($op, ['id' => $project] + $data), 403);
    }
    expect('member: candidates', http('GET', '/ai-panel/projects?op=candidates&id=' . $project, $jar)[0], 403);
    expect('member: the search finds the project', array_column(json_decode(http('GET', '/ai-panel/sidebar?q=' . rawurlencode($name), $jar)[1], true)['projects'] ?? [], 'id'), [[$project]]);
    expect('member: the bridge gives his chat', $bridge('grantee', ['op' => 'get', 'id' => $chatB]), 200);
    $db->createCommand()->delete('{{%cms_ai_project_member}}', ['ai_project_id' => $project])->execute();
    foreach (['get', 'file', 'previewTree', 'bindEngine', 'agentStart'] as $op) {
        expect("removed from the project: the bridge, $op", $bridge('grantee', ['op' => $op, 'id' => $chatB, 'fileId' => $fileA, 'treeId' => 1]), 403);
    }
    expect('removed from the project: the bridge, settings of it', $bearer($tokens['grantee'], ['op' => 'settings', 'project' => $project]), 404);
    expect('removed from the project: his draft', http('GET', "/ai-panel/files?op=list&chat=$chatB", $jar)[0], 403);
    expect('removed from the project: his chat stays as history', http('GET', '/ai-panel/api?op=history&chat=' . $chatB, $jar)[0], 200);

    $ownerJar = login($owner);
    // 7. Links to records of the CRM (step П3). Two companies: «secret» the grantee does not see, «own» is his. He has the
    //    section of companies; the name of the secret one is looked for in every answer and in the page of his card.
    $secretName = 'Тайная Фирма ' . $now;
    $company = static function (string $name) use ($db, &$created): int {
        $row = ['name' => $name];
        foreach ($db->getTableSchema('{{%cms_company}}')->columns as $key => $column) {
            if (!isset($row[$key]) && !$column->allowNull && $column->defaultValue === null && !$column->autoIncrement) {
                $row[$key] = $column->phpType === 'string' ? '' : 0;
            }
        }
        $db->createCommand()->insert('{{%cms_company}}', $row)->execute();
        return $created['companies'][] = (int)$db->lastInsertID;
    };
    $secretId = $company($secretName);
    $own = $company('Своя Фирма ' . $now);
    $db->createCommand()->insert('{{%cms_company2manager}}', ['cms_company_id' => $own, 'cms_user_id' => $grantee, 'access_level' => 'full'])->execute();
    $created['permissions'] = array_values(array_filter(['cms/admin-company', 'cms/admin-company/manage'], static fn(string $permission): bool => !$auth->checkAccess($grantee, $permission)));
    foreach ($created['permissions'] as $permission) {
        $auth->assign($auth->getPermission($permission), $grantee);
    }
    $auth->invalidateCache();
    $ownerToken = csrf($ownerJar);
    $call = static fn(string $who, string $op, array $data): array => http('POST', '/ai-panel/projects?op=' . $op, $who === 'owner' ? $ownerJar : $jar,
        ['Content-Type: application/json', 'X-CSRF-Token: ' . ($who === 'owner' ? $ownerToken : $token)], json_encode($data));
    [$status, $body] = $call('owner', 'link', ['id' => $project, 'record' => 'cms_company:' . $secretId]);
    $link = json_decode($body, true)['links'][0] ?? [];
    expect('owner links the project (control)', [$status, $link['name'] ?? null], [[200, $secretName]]);
    $link = $link['id'] ?? 0;
    $call('owner', 'link', ['id' => $project, 'record' => 'cms_company:' . $own]);
    expect('not in the project: link, unlink', [$call('grantee', 'link', ['id' => $project, 'record' => 'cms_company:' . $own])[0], $call('grantee', 'unlink', ['id' => $project, 'link' => $link])[0]], [[404, 404]]);
    foreach (['record', 'card'] as $op) {
        $missing = http('GET', "/ai-panel/projects?op=$op&record=cms_company:999999999", $jar);
        expect("a closed record, $op: the same answer as for none", http('GET', "/ai-panel/projects?op=$op&record=cms_company:$secretId", $jar), [$missing]);
        expect("a closed record, $op: 404", $missing[0], 404);
    }
    expect('a closed record: a project for it, a chat about it', [$call('grantee', 'createFor', ['record' => 'cms_company:' . $secretId, 'name' => 'x', 'after' => 0])[0],
        http('GET', '/ai-panel/api?op=history&new=1&record=cms_company:' . $secretId, $jar)[0]], [[404, 404]]);
    expect('the search of records: his own only', array_column(json_decode(http('GET', '/ai-panel/projects?op=records&kind=cms_company&q=' . $now, $jar)[1], true)['records'] ?? [], 'id'), [[$own]]);
    [$status, $html] = http('GET', '/~sxx/cms/admin-cms-company/view?pk=' . $own, $jar);
    // 302 with the whole page: the CMS sends an employee without a password of his own to set one.
    expect('his card: the block, who leads the project, not its name', [in_array($status, [200, 302], true), substr_count($html, 'data-sx-ai-card="cms_company:' . $own . '"'), str_contains($html, 'Проект ведёт '), str_contains($html, $name), str_contains($html, $secretName)], [[true, 1, true, false, false]]);
    $db->createCommand()->insert('{{%cms_ai_project_member}}', ['ai_project_id' => $project, 'user_id' => $grantee, 'role' => 'member', 'created_at' => $now])->execute();
    [$status, $body] = http('GET', '/ai-panel/projects?op=get&id=' . $project, $jar);
    $links = json_decode($body, true)['project']['links'] ?? [];
    expect('a member: the closed link has nothing of the record', [$status, $links[0] ?? null, $links[1]['name'] ?? null], [[200, ['id' => $link, 'closed' => true, 'canRemove' => false], 'Своя Фирма ' . $now]]);
    $answers = [$body, http('GET', '/ai-panel/api?op=history&new=1&project=' . $project, $jar)[1], $call('grantee', 'link', ['id' => $project, 'record' => 'cms_company:' . $own])[1]];
    expect('a member: the name of the closed record in no answer', array_map(static fn(string $s): bool => str_contains(json_encode(json_decode($s, true), JSON_UNESCAPED_UNICODE), 'Своя Фирма') && !str_contains(json_encode(json_decode($s, true), JSON_UNESCAPED_UNICODE), 'Тайная'), $answers), [[true, true, true]]);
    expect('a member: takes a closed link away', $call('grantee', 'unlink', ['id' => $project, 'link' => $link])[0], 403);
    [, $html] = http('GET', '/~sxx/cms/admin-cms-company/view?pk=' . $own, $jar);
    expect('a member: his card names the project', [str_contains($html, $name), str_contains($html, 'data-sx-ai-project="' . $project . '"')], [[true, true]]);
    // Without the section of the CRM: no links and no names, though he is in the project.
    $sections = static function (bool $give) use ($auth, $grantee, &$created): void {
        foreach ($created['permissions'] as $permission) {
            $give ? $auth->assign($auth->getPermission($permission), $grantee) : $auth->revoke($auth->getPermission($permission), $grantee);
        }
        $auth->invalidateCache();
    };
    $sections(false);
    if (!array_filter(['cms/admin-company', 'cms/admin-user', 'cms/admin-lead'], static fn(string $permission): bool => $auth->checkAccess($grantee, $permission))) {
        $page = json_decode(http('GET', '/ai-panel/projects?op=get&id=' . $project, $jar)[1], true)['project'] ?? [];
        expect('without the CRM: no links and nothing to link', [$page['links'] ?? null, $page['linkKinds'] ?? null, http('GET', '/ai-panel/projects?op=records&kind=cms_company', $jar)[0], $call('grantee', 'link', ['id' => $project, 'record' => 'cms_company:' . $own])[0]], [[[], [], 404, 404]]);
    }
    $sections(true);

    // 8. «Создать проект» pressed at the same moment by two employees, three times each: one project; the one who is not in it is
    //    told who leads it (an administrator sees every project, so only the other one can be refused).
    $third = $company('Общая Фирма ' . $now);
    $db->createCommand()->insert('{{%cms_company2manager}}', ['cms_company_id' => $third, 'cms_user_id' => $grantee, 'access_level' => 'full'])->execute();
    $multi = curl_multi_init();
    $handles = [];
    foreach (['owner', 'grantee', 'owner', 'grantee', 'owner', 'grantee'] as $who) {
        $curl = curl_init($base . '/ai-panel/projects?op=createFor');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => $who === 'owner' ? $ownerJar : $jar,
            CURLOPT_HTTPHEADER => ['Host: ' . $host, 'Content-Type: application/json', 'X-CSRF-Token: ' . ($who === 'owner' ? $ownerToken : $token)],
            CURLOPT_POSTFIELDS => json_encode(['record' => 'cms_company:' . $third, 'name' => 'Одновременный ' . $now, 'after' => 0])]);
        curl_multi_add_handle($multi, $curl);
        $handles[] = $curl;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.1);
    } while ($running);
    $results = array_map(static fn($curl): array => [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string)curl_multi_getcontent($curl)], $handles);
    $made = (new yii\db\Query())->from('{{%cms_ai_project}}')->where(['name' => 'Одновременный ' . $now])->all();
    $created['projects'] = array_column($made, 'id');
    $codes = array_column($results, 0);
    sort($codes);
    expect('six presses at once: one project with one link', [count($made), (int)(new yii\db\Query())->from('{{%cms_ai_project_link}}')->where(['kind' => 'cms_company', 'record_id' => $third])->count()], [[1, 1]]);
    expect('and an answer to each', $codes, (int)($made[0]['owner_id'] ?? 0) === $grantee ? [[200, 200, 200, 200, 200, 200]] : [[200, 200, 200, 409, 409, 409]]);
    foreach ($results as [$status, $answer]) {
        if ($status === 409) {
            $error = (string)(json_decode($answer, true)['error'] ?? '');
            expect('409 names the author, not the project', [str_contains($error, 'его ведёт'), str_contains($error, 'Одновременный')], [[true, false]]);
        }
    }

    [$status, $body] = http('GET', "/ai-panel/files?op=list&chat=$chatA", $ownerJar);
    expect('owner own draft before any run (control): no draft, executor not asked', [$status, json_decode($body, true)['draft'] ?? null], [[200, false]]);
    expect('owner own attachment (control)', http('GET', "/ai-panel/api?op=file&chat=$chatA&id=$fileA", $ownerJar), [[200, 'secret']]);
    expect('owner project list (control)', http('GET', '/ai-panel/files?op=list&project=' . $project, $ownerJar)[0], 200);
    expect('owner (administrator) trash list (control)', http('GET', '/ai-panel/files?op=trash&project=' . $project, $ownerJar)[0], 200);
    $ownerPage = json_decode(http('GET', '/ai-panel/projects?op=get&id=' . $project, $ownerJar)[1], true);
    expect('owner page of the project (control): his own chat only', [$ownerPage['project']['canManage'] ?? null, array_column($ownerPage['chats'] ?? [], 'id')], [[true, [$chatA]]]);
    $ownerPost = static fn(string $op, array $body) => http('POST', '/ai-panel/files?op=' . $op, $ownerJar, ['Content-Type: application/json', 'X-CSRF-Token: ' . csrf($ownerJar)], json_encode($body))[0];
    expect('owner: deleting the project\'s files needs the project\'s name typed (control, nothing deleted)', $ownerPost('removeProject', ['project' => $project, 'confirm' => 'не то название']), 400);

    expect('owner chat untouched', (new yii\db\Query())->from('{{%cms_ai_chat}}')->where(['id' => $chatA])->select('title')->scalar(), 'Проверка прав SkeekS AI ' . $now);
    expect('no run was created', (int)(new yii\db\Query())->from('{{%cms_ai_run}}')->where(['chat_id' => $created['chats']])->count(), 5);

    echo $failures ? '' : "OK: $checks checks — guest, client, employee without the right, another employee's chat, attachment and run, the bridge, the link key and the CRM token of a run, engine rights, files of the project and of another employee's draft, a project of SkeekS AI by its number: a stranger, a member, a removed member; links to records of the CRM, the card of a company, six presses of «Создать проект» at once.\n";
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
    foreach ($created['permissions'] ?? [] as $permission) {
        $auth->getAssignment($permission, $grantee) && $auth->revoke($auth->getPermission($permission), $grantee);
    }
    $auth->invalidateCache();
    $db->createCommand()->delete('{{%cms_ai_project}}', ['id' => $created['projects'] ?? []])->execute();
    $db->createCommand()->delete('{{%cms_company}}', ['id' => $created['companies'] ?? []])->execute();
    foreach ($created['tokens'] as $plain) {
        RunCredentials::revoke($plain);
    }
    if ($created['chats']) {
        $db->createCommand()->delete('{{%cms_ai_chat}}', ['id' => $created['chats']])->execute();
    }
    if (!empty($created['project'])) {
        foreach (['{{%cms_ai_workspace_file}}', '{{%cms_ai_workspace}}', '{{%cms_ai_project_rules_edition}}'] as $table) {
            $db->createCommand()->delete($table, ['ai_project_id' => $created['project']])->execute();
        }
        $db->createCommand()->delete('{{%cms_ai_project}}', ['id' => $created['project']])->execute();
    }
}
exit($exit);
