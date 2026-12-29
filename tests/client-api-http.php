<?php
/**
 * The interface `skeeks-ai` over HTTP (platform-plan crm/ai-client.md, step К1-2): the whole sign-in of two people of two services at the
 * sign-in server of the stand — a guest, the screen of consent, the code, the key; every operation with numbers and profiles of the
 * other one; a request that becomes a deal, also with the door closed; a key revoked, expired, of another resource and of another application; the closed door; «Войти как пользователь»; files.
 *
 * Runs in the php container of a stand whose web application has clients on (params cmsAi.client.enabled, the accounting of units, an
 * executor or its double) and no worker of the queue `ai-agent`. Everything made is removed; the client `skeeks-ai-site` gets its former
 * row back. Not for a database with real clients.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_TEST_URL=http://nginx SKEEKS_AI_DOOR=/door/users.json php tests/client-api-http.php
 *
 * The web application declares the address the suite returns to as the site's own: params cmsAi.client.site.redirectUris =
 * ['http://localhost:8085/login/callback'] — the short screen of consent is checked with it, the ordinary one with another address.
 *
 * SKEEKS_AI_DOOR — a JSON file cmsAi.client.users of the web application is read from; without it the door has to be open for all and
 * its checks are left out.
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientModels;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\controllers\ClientApiController;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\Workspace;
use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use skeeks\cms\oauth2\models\CmsOauthClient;
use skeeks\cms\oauth2\services\OauthConnectionService;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
$base = getenv('SKEEKS_AI_TEST_URL') ?: 'http://nginx';
$host = 'localhost:8080';
$origin = 'http://' . $host;
$doorFile = getenv('SKEEKS_AI_DOOR') ?: null;
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
/** @return array{status:int,headers:array,body:string,json:mixed} */
$http = static function (string $method, string $path, array $headers = [], $body = null, ?string $jar = null) use ($base, $host): array {
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => array_merge(['Host: ' . $host, 'Expect:'], $headers)]
        + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []) + ($jar ? [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar] : []));
    $raw = (string)curl_exec($curl);
    $size = (int)curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $lines = [];
    foreach (explode("\r\n", substr($raw, 0, $size)) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $lines[strtolower(trim($name))] = trim($value);
        }
    }
    return ['status' => $status, 'headers' => $lines, 'body' => substr($raw, $size), 'json' => json_decode(substr($raw, $size), true)];
};
/** One operation of the interface; $data — a JSON body (POST), a string — the body as it is. */
$api = static function (?string $key, string $op, array $query = [], $data = null, array $headers = []) use ($http): array {
    $post = $data !== null;
    return $http($post ? 'POST' : 'GET', '/ai-client/' . $op . ($query ? '?' . http_build_query($query) : ''), array_merge($key !== null ? ['Authorization: Bearer ' . $key] : [], is_array($data) && !$headers ? ['Content-Type: application/json'] : $headers),
        $post ? (is_array($data) && !$headers ? json_encode($data ?: new stdClass()) : $data) : null);
};
$door = static function (array $users) use ($doorFile): void {
    $doorFile !== null && file_put_contents($doorFile, json_encode($users));
};
$jars = [];
$browser = static function (int $user) use ($http, &$jars): string {
    $jars[] = $jar = tempnam(sys_get_temp_dir(), 'ai-client-');
    $user && $http('GET', '/site?id=' . $user, [], null, $jar);
    return $jar;
};
$redirect = 'http://localhost:8085/login/callback';
$resource = $origin . '/ai-client';
/** The way of a person: the screen, «Разрешить», the code, the key. @return array the answer of the token endpoint */
$signIn = static function (string $jar, string $clientId, string $secret, string $to, string $for) use ($http): array {
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $url = '/cms/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $to, 'resource' => $for, 'state' => 'st-1',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256']);
    $screen = $http('GET', $url, [], null, $jar);
    preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)"~', $screen['body'], $m, PREG_SET_ORDER);
    $fields = ['decision' => 'allow'];
    foreach ($m as $one) {
        $fields[$one[1]] = html_entity_decode($one[2], ENT_QUOTES);
    }
    $answer = isset($screen['headers']['location']) ? $screen : $http('POST', $url, [], http_build_query($fields), $jar);
    parse_str((string)parse_url($answer['headers']['location'] ?? '', PHP_URL_QUERY), $back);
    $token = $http('POST', '/cms/oauth/token', [], http_build_query(['grant_type' => 'authorization_code', 'code' => $back['code'] ?? '', 'redirect_uri' => $to, 'client_id' => $clientId, 'client_secret' => $secret, 'code_verifier' => $verifier]));
    return ['screen' => $screen, 'back' => $back, 'token' => $token] + ($token['json'] ?? []);
};

Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne(1));
$former = ($row = CmsOauthClient::find()->andWhere(['client_id' => ClientSite::CLIENT_ID])->asArray()->one()) ?: null;
$users = $companies = $deals = $registered = [];
$exit = 0;
try {
    $openType();
    [$anna, $vera, $outside] = $users = [$person('Анна'), $person('Вера'), $person('Прохожий')];
    $companies = [$company('Ромашка http', [$anna]), $company('Василёк http', [$vera])];
    [$a, $b] = $deals = [$service($companies[0], null, 'SkeekS AI Ромашки'), $service($companies[1], null, 'SkeekS AI Василька')];
    $door([$anna, $vera]);

    // ---------- the constant client ----------
    foreach (['http://skeeks-ai.ru/login/callback', 'https://user@skeeks-ai.ru/cb', 'javascript:alert(1)', 'https://skeeks-ai.ru/cb#x'] as $bad) {
        try {
            ClientSite::save([$bad], true);
            throw new LogicException($bad);
        } catch (yii\base\InvalidArgumentException $e) {
        }
    }
    $secret = (string)ClientSite::save([$redirect], true);
    $kept = ClientSite::client();
    $ok(strlen($secret) === 48 && !str_contains(json_encode($kept->attributes), $secret) && $kept->getScopes() === [ClientSite::SCOPE] && !$kept->usesDynamicScopes() && ClientSite::save(null, false) === null, 'one client with one fixed right; its secret is told once and kept as a hash; addresses — https or this computer');
    $ok(Yii::$app->oauth2Server->getResource()['id'] === 'cms-mcp', 'a request without a resource means what it meant before');

    // ---------- the sign-in ----------
    $guest = $http('GET', '/cms/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => ClientSite::CLIENT_ID, 'redirect_uri' => $redirect, 'resource' => $resource, 'code_challenge' => str_repeat('a', 43)]), [], null, $browser(0));
    $ok($guest['status'] === 302 && !str_contains($guest['headers']['location'], '8085'), 'a guest is sent to sign in first');
    $annaJar = $browser($anna);
    $annaKeys = $signIn($annaJar, ClientSite::CLIENT_ID, $secret, $redirect, $resource);
    // ---------- the screen of consent: the site is the owner's own (ClientSite::ownApp), anything else is not ----------
    $shown = $annaKeys['screen']['body'];
    $ok($annaKeys['screen']['status'] === 200 && str_contains($shown, 'Войти в SkeekS AI') && str_contains($shown, '>Продолжить<') && str_contains($shown, '>Отмена<')
        && str_contains($shown, 'Сайт localhost:8085 получит доступ к вашим чатам, проектам и файлам SkeekS AI') && str_contains($shown, 'К другим данным localhost у сайта доступа не будет.')
        && str_contains($shown, 'Сотрудники SkeekS могут видеть вашу переписку и файлы, чтобы помогать вам и улучшать сервис.') && str_contains($shown, 'Войти под другой учётной записью'),
        'the site of the chat gets the short screen: who signs in, the site, what it gets, who else sees it (the web application has to declare the address: see the header)');
    $ok(!str_contains($shown, 'не проверено') && !str_contains($shown, 'Куда уйдёт ключ') && !str_contains($shown, 'skeeks-ai.chat') && !str_contains($shown, '>Разрешить<') && ($annaKeys['screen']['headers']['x-frame-options'] ?? '') === 'DENY',
        'no words for unknown applications on it; it still cannot be framed');
    $strict = static fn(array $screen): bool => $screen['status'] === 200 && str_contains($screen['body'], 'оно не проверено') && str_contains($screen['body'], 'Куда уйдёт ключ доступа')
        && str_contains($screen['body'], 'Чат SkeekS AI') && !str_contains($screen['body'], 'skeeks-ai.chat') && !str_contains($screen['body'], 'Войти в SkeekS AI') && !str_contains($screen['body'], '>Продолжить<');
    $ask = static fn(string $jar, string $clientId, string $to) => $http('GET', '/cms/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $to, 'resource' => $resource, 'code_challenge' => str_repeat('a', 43)]), [], null, $jar);
    // The same client with an address that is its own but not declared by the installation.
    $undeclared = 'http://localhost:8085/another/callback';
    ClientSite::save([$redirect, $undeclared], false);
    $ok($strict($ask($browser($vera), ClientSite::CLIENT_ID, $undeclared)), 'the same client returning to an address the installation did not declare gets the ordinary screen, in words');
    ClientSite::save([$redirect], false);
    // An application that registered itself with the same name and the same address.
    $twin = $http('POST', '/cms/oauth/register', ['Content-Type: application/json'], json_encode(['client_name' => 'SkeekS AI', 'redirect_uris' => [$redirect], 'scope' => ClientSite::SCOPE]))['json'];
    $registered[] = $twin['client_id'];
    $ok($twin['client_id'] !== ClientSite::CLIENT_ID && $strict($ask($browser($vera), $twin['client_id'], $redirect)), 'an application that registered itself with the same name, address and right gets the ordinary screen');
    $ok($annaKeys['token']['status'] === 200 && $annaKeys['scope'] === ClientSite::SCOPE && $annaKeys['back']['state'] === 'st-1' && !empty($annaKeys['refresh_token']), 'the code is changed for a key with one right');
    $annaKey = $annaKeys['access_token'];
    $veraKeys = $signIn($browser($vera), ClientSite::CLIENT_ID, $secret, $redirect, $resource);
    $veraKey = $veraKeys['access_token'];
    $wrong = $http('GET', '/cms/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => ClientSite::CLIENT_ID, 'redirect_uri' => $redirect, 'resource' => $origin . '/cms/rest-api', 'code_challenge' => str_repeat('a', 43)]), [], null, $annaJar);
    $ok($wrong['status'] === 400, 'this client cannot ask for REST of the CRM');
    $ok($http('GET', '/cms/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => ClientSite::CLIENT_ID, 'redirect_uri' => 'https://evil.example/cb', 'resource' => $resource, 'code_challenge' => str_repeat('a', 43)]), [], null, $annaJar)['status'] === 400, 'nor return to another address');

    // ---------- keys of one door do not open another ----------
    $ok(in_array($http('GET', '/cms/rest-api/context', ['Authorization: Bearer ' . $annaKey])['status'], [401, 403], true) && in_array($http('POST', '/cms/rest-api/tools/cms_company_list', ['Authorization: Bearer ' . $annaKey, 'Content-Type: application/json'], '{}')['status'], [401, 403], true)
        && in_array($http('POST', '/cms/mcp', ['Authorization: Bearer ' . $annaKey, 'Content-Type: application/json', 'Accept: application/json, text/event-stream'], '{"jsonrpc":"2.0","id":1,"method":"tools/list"}')['status'], [401, 403], true), 'the key of the chat opens neither REST nor MCP');
    $ok(in_array($http('POST', '/ai-chat-store', ['Authorization: Bearer ' . $annaKey, 'Content-Type: application/json'], '{"op":"get"}')['status'], [401, 403], true), 'nor the bridge of the executor');
    $issue = static function (string $for, array $scopes, ?string $clientId = null, int $life = 600) use ($anna): string {
        $plain = Yii::$app->security->generateRandomString(64);
        $client = CmsOauthClient::find()->andWhere(['client_id' => $clientId ?? ClientSite::CLIENT_ID])->one();
        (new CmsOauthAccessToken(['created_at' => time(), 'client_id' => $client->id, 'cms_user_id' => $anna, 'token_hash' => CmsOauthAccessToken::hashToken($plain), 'scopes' => json_encode($scopes), 'resource' => $for, 'expires_at' => time() + $life]))->save(false);
        return $plain;
    };
    $all = Yii::$app->oauth2Server->getScopesSupported();
    foreach (['REST' => $issue($origin . '/cms/rest-api', $all), 'MCP' => $issue($origin . '/cms/mcp', $all), 'no resource, all rights' => $issue('', $all), 'the chat without its right' => $issue($resource, ['cms.company.read']), 'an expired key' => $issue($resource, [ClientSite::SCOPE], null, -5)] as $what => $key) {
        $answer = $api($key, 'profiles');
        $ok($answer['status'] === 401 && $answer['json']['code'] === 'unauthorized' && !isset($answer['json']['profiles']), "$what: 401");
    }
    // Another application the person has agreed to: anybody can register one.
    $other = $http('POST', '/cms/oauth/register', ['Content-Type: application/json'], json_encode(['client_name' => 'SkeekS AI', 'redirect_uris' => ['https://other.example.test/cb']]))['json'];
    $registered[] = $other['client_id'];
    $foreign = $signIn($annaJar, $other['client_id'], $other['client_secret'], 'https://other.example.test/cb', $resource);
    $ok(!empty($foreign['access_token']) && $api($foreign['access_token'], 'profiles')['status'] === 401, 'a key of another application for this very resource — 401');
    $ok($api(null, 'profiles')['status'] === 401 && $http('GET', '/ai-client/profiles', [], null, $annaJar)['status'] === 401 && $api(str_repeat('x', 64), 'profiles')['status'] === 401, 'no key, a cookie of the CRM instead of a key, an invented key — 401');

    // ---------- profiles ----------
    $mine = $api($annaKey, 'profiles');
    $ok($mine['status'] === 200 && array_column($mine['json']['profiles'], 'key') === [(string)$a] && $mine['json']['person']['id'] === $anna && !isset($mine['headers']['set-cookie']), 'profiles of the person; no cookie is given');
    $pa = ['profile' => (string)$a];
    $pb = ['profile' => (string)$b];
    $ok($api($annaKey, 'sidebar')['status'] === 400 && $api($annaKey, 'sidebar', ['profile' => 'x y'])['status'] === 400 && $api($annaKey, 'sidebar', ['profile' => ['a']])['status'] === 400, 'every request names its profile');
    $alien = $api($veraKey, 'sidebar', $pa);
    $ok($alien['status'] === 404 && $alien['json'] === $api($veraKey, 'sidebar', ['profile' => '99999999'])['json'], 'another\'s profile — not found, word for word as one that does not exist');

    // ---------- a chat ----------
    $project = $api($annaKey, 'project-create', $pa, ['name' => 'Окна', 'key' => str_repeat('p', 20)])['json']['project'];
    $boundary = 'b' . bin2hex(random_bytes(8));
    $big = random_bytes(3000000);
    $multi = "--$boundary\r\nContent-Disposition: form-data; name=\"data\"\r\n\r\n" . json_encode(['message' => 'Смета на окна', 'clientKey' => 'http-' . bin2hex(random_bytes(9)), 'project' => $project['id'], 'model' => 'fast', 'engine' => 'claude', 'record' => 'cms_company:' . $companies[0]])
        . "\r\n--$boundary\r\nContent-Disposition: form-data; name=\"files[]\"; filename=\"смета.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n" . $big . "\r\n--$boundary--\r\n";
    $sent = $api($annaKey, 'message', $pa, $multi, ['Content-Type: multipart/form-data; boundary=' . $boundary]);
    $ok($sent['status'] === 200 && $sent['json']['status'] === 'queued' && $sent['json']['profile'] === (string)$a && $sent['json']['poll'] === 8000, 'a message with a file: the run is queued, the server says when to ask');
    $chat = $sent['json']['chatId'];
    $row = (new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->one();
    $ok((int)$row['space_deal_id'] === $a && $row['engine'] === 'codex' && $row['record_id'] === null, 'an engine and a record sent by hand mean nothing');
    $state = $api($annaKey, 'chat', $pa + ['chat' => $chat]);
    $ok($state['json']['model'] === 'fast' && $state['json']['poll'] === 8000 && !preg_match('/codex|claude|gpt|crm|движ|исполнител/iu', preg_replace('/"csrf[^,]*/', '', json_encode($state['json'], JSON_UNESCAPED_UNICODE))), 'the state of the chat: nothing of the engine or the CRM');
    $file = $state['json']['files'][0]['id'];
    $given = $api($annaKey, 'attachment', $pa + ['chat' => $chat, 'id' => $file]);
    $ok($given['body'] === $big && $given['headers']['content-type'] === 'application/octet-stream' && str_contains($given['headers']['content-security-policy'], 'sandbox') && $given['headers']['x-content-type-options'] === 'nosniff', 'the attachment comes back byte for byte, only to be saved');
    $events = $api($annaKey, 'events', $pa + ['chat' => $chat, 'after' => 0]);
    $ok($events['status'] === 200 && $events['json']['run']['status'] === 'queued' && $events['json']['poll'] === 8000, 'the progress');
    $five = "--$boundary\r\nContent-Disposition: form-data; name=\"data\"\r\n\r\n" . json_encode(['message' => 'x', 'clientKey' => 'http-' . bin2hex(random_bytes(9))]) . implode('', array_map(static fn(int $i) => "\r\n--$boundary\r\nContent-Disposition: form-data; name=\"files[]\"; filename=\"$i.txt\"\r\n\r\nx", range(1, 5))) . "\r\n--$boundary--\r\n";
    $ok($api($annaKey, 'message', $pa, $five, ['Content-Type: multipart/form-data; boundary=' . $boundary])['status'] === 400, 'five files — refused, as in the window of an employee');
    $ok($api($annaKey, 'message', $pa + [], str_repeat('x', 300000), ['Content-Type: application/json'])['status'] === 413 && $api($annaKey, 'message', $pa, '[1', ['Content-Type: application/json'])['status'] === 400, 'a body too large and one that is not JSON');
    $up = $api($annaKey, 'file-upload', $pa + ['project' => $project['id'], 'path' => 'docs/план.txt', 'expect' => 'none'], 'план работ', ['Content-Type: application/octet-stream']);
    $read = $api($annaKey, 'file', $pa + ['project' => $project['id'], 'path' => 'docs/index.html']);
    $ok($up['status'] === 200 && $read['status'] === 200 && $read['headers']['content-type'] === 'application/octet-stream' && str_starts_with($read['headers']['content-disposition'], 'attachment'), 'a file goes up as a stream; a page is never given to be opened');
    $ok($api($annaKey, 'file', $pa + ['project' => $project['id'], 'path' => '../../etc/passwd'])['status'] === 400, 'a path out of the project');

    // ---------- the other person, every operation ----------
    $message = (int)$state['json']['history'][0]['id'];
    $run = $sent['json']['id'];
    $p = $project['id'];
    $calls = [];
    foreach (['chat' => [], 'events' => ['after' => 0], 'usage' => [], 'attachment' => ['id' => $file], 'revert-plan' => ['message' => $message], 'files' => [], 'file' => ['path' => 'a.txt'], 'archive' => [], 'diff' => []] as $op => $more) {
        $calls[$op] = [$more + ['chat' => $chat], null];
    }
    foreach (['new', 'project', 'project-chats', 'project-people', 'project-settings', 'trash'] as $op) {
        $calls[$op] = [['project' => $p], null];
    }
    foreach (['files', 'file', 'archive'] as $op) {
        $calls[$op . ' of a project'] = [['project' => $p, 'path' => 'a.txt'], null];
    }
    foreach (['message' => ['message' => 'x', 'clientKey' => str_repeat('z', 20)], 'steer' => ['runId' => $run, 'message' => 'x'], 'cancel' => ['runId' => $run], 'confirm' => ['id' => 'x'], 'reject' => ['id' => 'x'], 'brief-save' => ['revision' => 1, 'field' => 'about.name', 'value' => 'x'], 'brief-build' => ['revision' => 1], 'memory-save' => ['id' => 'x'], 'memory-dismiss' => ['id' => 'x'], 'approval' => ['mode' => 'ask'], 'revert' => ['message' => $message], 'rename' => ['title' => 'x'],
        'pin' => ['pinned' => true], 'move' => ['project' => null], 'delete' => [], 'file-delete' => ['path' => 'a.txt'], 'file-transfer' => [], 'file-refresh' => [], 'file-dismiss' => [], 'file-save' => ['id' => $file, 'path' => 'a.txt']] as $op => $data) {
        $calls[$op] = [[], $data + ['chatId' => $chat]];
    }
    foreach (['project-update' => ['name' => 'x'], 'project-archive' => [], 'project-unarchive' => [], 'project-delete' => ['confirm' => 'Окна'], 'project-restore' => [], 'project-member-add' => ['user' => $vera], 'project-member-remove' => ['user' => $anna], 'project-site' => ['site' => null],
        'project-settings-save' => ['instructions' => 'x', 'skills' => '', 'revision' => 0], 'trash-files' => ['confirm' => 'Окна']] as $op => $data) {
        $calls[$op] = [[], $data + ['project' => $p]];
    }
    $calls['message into a project'] = [[], ['message' => 'x', 'clientKey' => str_repeat('y', 20), 'project' => $p]];
    $before = [(new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->one(), (new Query())->from(Projects::TABLE)->where(['id' => $p])->one()];
    foreach (['her own profile' => $pb, 'the profile of the other' => $pa] as $what => $profile) {
        $bad = [];
        foreach ($calls as $name => [$query, $data]) {
            $answer = $api($veraKey, explode(' ', $name)[0], $profile + $query, $data);
            if ($answer['status'] !== 404 || $answer['json']['code'] !== 'not_found') {
                $bad[] = $name . ' ' . $answer['status'];
            }
        }
        $ok($bad === [], count($calls) . ' operations with numbers of the other person, ' . $what . ' — not found' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));
    }
    $ok($before == [(new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->one(), (new Query())->from(Projects::TABLE)->where(['id' => $p])->one()], 'and nothing of hers has changed');
    $named = array_keys((new ReflectionClassConstant(ClientApiController::class, 'OPERATIONS'))->getValue());
    $tried = array_unique(array_map(static fn(string $n): string => explode(' ', $n)[0], array_keys($calls)));
    $ok(array_values(array_diff($named, $tried, ['profiles', 'logout', 'request', 'terms', 'talk-person', 'talk-send', 'sidebar', 'search', 'projects', 'project-create', 'project-sites', 'file-upload', 'trash-restore'])) === [], 'every operation that takes a number is in this list');
    $ok($api($veraKey, 'file-upload', $pb + ['project' => $p, 'path' => 'a.txt'], 'x', ['Content-Type: application/octet-stream'])['status'] === 404 && $api($veraKey, 'search', $pb + ['q' => 'окна'])['json']['chats'] === [] && $api($veraKey, 'sidebar', $pb)['json']['projects'] === [], 'an upload, the search and the lists');
    foreach (['records', 'payers', 'link', 'settings', 'account', 'send', 'index'] as $op) {
        $ok($api($annaKey, $op, $pa)['status'] === 404, "an operation that is not in the list: $op");
    }
    $ok($api($annaKey, 'delete', $pa + ['chat' => $chat])['status'] === 405, 'a change is not made by GET');
    $ok($api($annaKey, 'project-update', $pa, ['project' => $p, 'account' => 1, 'runMinutes' => 120, 'name' => 'Окна 2'])['json']['project']['name'] === 'Окна 2' && (new Query())->from(Projects::TABLE)->where(['id' => $p])->select('run_minutes')->scalar() === null, 'fields that are not a client\'s are not taken');

    // ---------- the key ends ----------
    $renewed = $http('POST', '/cms/oauth/token', [], http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $veraKeys['refresh_token'], 'client_id' => ClientSite::CLIENT_ID, 'client_secret' => $secret]))['json'];
    $ok($api($renewed['access_token'], 'profiles')['status'] === 200 && $http('POST', '/cms/oauth/token', [], http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $renewed['refresh_token'], 'client_id' => ClientSite::CLIENT_ID, 'client_secret' => 'wrong']))['status'] === 401, 'the key is renewed by the site with its secret only');
    $second = $signIn($browser($vera), ClientSite::CLIENT_ID, $secret, $redirect, $resource);
    $ok($api($renewed['access_token'], 'logout', [], [])['status'] === 200 && $api($renewed['access_token'], 'profiles')['status'] === 401 && $api($veraKey, 'profiles')['status'] === 401
        && $http('POST', '/cms/oauth/token', [], http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $renewed['refresh_token'], 'client_id' => ClientSite::CLIENT_ID, 'client_secret' => $secret]))['status'] === 400, '«Выйти»: all keys of this session stop, it cannot be renewed');
    $ok($api($second['access_token'], 'profiles')['status'] === 200, 'another session of the person goes on');
    (new OauthConnectionService())->revokeConnection($vera, ClientSite::client()->id);
    $ok($api($second['access_token'], 'profiles')['status'] === 401, 'taken back in the profile of SkeekS: stops at once');
    ClientSite::save(null, true);
    $ok($http('POST', '/cms/oauth/token', [], http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $annaKeys['refresh_token'], 'client_id' => ClientSite::CLIENT_ID, 'client_secret' => $secret]))['status'] === 401 && $api($annaKey, 'profiles')['status'] === 200, 'another secret: the former one stops, people stay signed in');

    // ---------- «Войти как пользователь» ----------
    if (Yii::$app->has('impersonation') && Yii::$app->impersonation->isReady()) {
        $links = [];
        try {
            [, $link] = Yii::$app->impersonation->issue(skeeks\cms\models\CmsUser::findOne($anna));
            $jar = $browser(0);
            $page = $http('GET', '/cms/impersonate', [], null, $jar);
            preg_match('/name="csrf-param" content="([^"]+)"/', $page['body'], $csrfName);
            preg_match('/name="csrf-token" content="([^"]+)"/', $page['body'], $csrf);
            $in = $http('POST', '/cms/impersonate', [], http_build_query([html_entity_decode($csrfName[1] ?? '_csrf') => html_entity_decode($csrf[1] ?? ''), 'token' => explode('#', $link)[1]]), $jar);
            $try = $http('GET', '/cms/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => ClientSite::CLIENT_ID, 'redirect_uri' => $redirect, 'resource' => $resource, 'code_challenge' => str_repeat('a', 43)]), [], null, $jar);
            $ok($in['status'] === 302 && $try['status'] === 403 && !str_contains($try['body'], 'consent_request'), 'an administrator signed in as the client gets no key of the chat');
        } catch (yii\web\ForbiddenHttpException $e) {
            echo 'skipped — «Войти как пользователь»: ' . $e->getMessage() . "\n";
        }
    }

    // ---------- a request becomes a deal ----------
    $phone($vera, '+7 926 800-00-01');
    $phone($vera, '+7 000 800-00-02');
    $phone($vera, '+7 926 800-00-03', false);
    $leads = static fn(): array => skeeks\cms\models\CmsLead::find()->andWhere(['like', 'source_ref', 'skeeks-ai:%', false])->andWhere(['cms_user_id' => $users])->orderBy('id')->all();
    $secret = (string)ClientSite::save(null, true);
    $veraKey = $signIn($browser($vera), ClientSite::CLIENT_ID, $secret, $redirect, $resource)['access_token'];
    $consent = ['accepted' => true, 'document' => 'https://skeeks-ai.ru/consent', 'version' => '2026-12-23'];
    $ask = ['kind' => 'tariff', 'key' => 'req-' . str_repeat('a', 20), 'phone' => '+7 000 999-99-99', 'comment' => "<script>alert(1)</script>\nhttps://evil.example/x\u{202E}", 'consent' => $consent];
    foreach (['no consent' => ['consent' => null], 'not accepted' => ['consent' => ['accepted' => false] + $consent], 'accepted as a word' => ['consent' => ['accepted' => 'true'] + $consent], 'no version' => ['consent' => ['version' => ''] + $consent], 'a document that is no address' => ['consent' => ['document' => 'javascript:x'] + $consent],
        'a long comment' => ['comment' => str_repeat('я', 1001)], 'a comment that is no text' => ['comment' => ['x']], 'a phone that is no phone' => ['phone' => 'позвоните'], 'another kind' => ['kind' => 'admin'], 'no key' => ['key' => 'x']] as $what => $change) {
        $ok($api($veraKey, 'request', [], $change + $ask)['status'] === 400, "a request with $what — refused");
    }
    $ok($leads() === [] && $api(null, 'request', [], $ask)['status'] === 401 && $api($veraKey, 'request', $pa, $ask)['status'] === 404 && $leads() === [], 'a guest leaves none, nor does anybody for a service that is not his');
    $one = $api($veraKey, 'request', $pb, $ask);
    $deal = $leads()[0] ?? null;
    $ok($one['status'] === 200 && $one['json'] === ['accepted' => true] && $deal && (int)$deal->cms_company_id === $companies[1] && $deal->source_type === 'api', 'accepted: a deal of the CRM; the answer says nothing more');
    $ok(str_contains($deal->description, "<script>alert(1)</script>\nhttps://evil.example/x") && !str_contains($deal->description, "\u{202E}") && str_contains($deal->description, 'версия «2026-12-23»') && $deal->source_data['consent']['version'] === '2026-12-23' && abs($deal->source_data['consent']['at'] - time()) < 60, 'the words are kept as text; the consent — document, version, time — is in the deal');
    $phones = array_map(static fn($p) => preg_replace('/\D/', '', $p->value), skeeks\cms\models\CmsLeadPhone::find()->andWhere(['cms_lead_id' => $deal->id])->all());
    $ok($phones === ['79268000001'] && str_contains($deal->description, '+7 000 999-99-99'), 'contacts are only confirmed phones the CRM finds right; the typed one is a line of the text');
    $ok(!$deal->executor_id || $deal->executor_id !== $vera, 'the responsible is chosen by the queue of the CRM');
    $adminJar = $browser(1);
    $card = $http('GET', '/~sxx/cms/admin-cms-lead/view?pk=' . $deal->id, [], null, $adminJar);
    $ok($card['status'] === 200 && str_contains($card['body'], '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($card['body'], '<script>alert(1)</script>') && !preg_match('/href="https:\/\/evil\.example/', $card['body']), 'in the card of the deal it is text: no markup, no link');
    $ok($api($veraKey, 'request', $pb, $ask)['json'] === ['accepted' => true] && count($leads()) === 1, 'the same request again: the same answer, no second deal');
    foreach ([1, 2] as $i) {
        $api($veraKey, 'request', [], ['key' => 'req-' . str_repeat((string)$i, 20)] + $ask);
    }
    $fourth = $api($veraKey, 'request', [], ['key' => 'req-' . str_repeat('4', 20)] + $ask);
    $ok(count($leads()) === 3 && $fourth['status'] === 429 && $fourth['json']['code'] === 'limit' && $api($veraKey, 'request', $pb, $ask)['status'] === 200, 'three a day for a person; a repeat of an accepted one is not refused');

    // ---------- the door ----------
    if ($doorFile !== null) {
        $late = $signIn($browser($outside), ClientSite::CLIENT_ID, (string)($secret = ClientSite::save(null, true)), $redirect, $resource);
        $closed = $api($late['access_token'], 'profiles');
        $ok($closed['status'] === 403 && $closed['json']['code'] === 'door_closed' && str_contains($closed['json']['error'], 'скоро откроется') && $api($late['access_token'], 'message', ['profile' => 'personal'], ['message' => 'x', 'clientKey' => str_repeat('q', 20)])['json']['code'] === 'door_closed', 'a person who is not listed signs in and is told that the door is closed');
        $reached = [];
        foreach ((new ReflectionClassConstant(ClientApiController::class, 'OPERATIONS'))->getValue() as $op => [$method, $needs]) {
            if (in_array($op, ['logout', 'request', 'talk-person', 'talk-send'], true)) {
                continue;
            }
            foreach ($needs ? ['personal', (string)$a] : [null] as $profile) {
                $answer = $api($late['access_token'], $op, $profile === null ? [] : ['profile' => $profile], $method === 'POST' ? ['chatId' => $chat, 'project' => $p, 'message' => 'x', 'clientKey' => str_repeat('w', 20), 'name' => 'x'] : null);
                $answer['status'] === 403 && $answer['json']['code'] === 'door_closed' && array_keys($answer['json']) === ['error', 'code'] || $reached[] = $op;
            }
        }
        $ok($reached === [], 'with the door closed every other operation is closed' . ($reached ? ' (' . implode(', ', $reached) . ')' : ''));
        $asked = $api($late['access_token'], 'request', [], ['kind' => 'access', 'phone' => null] + $ask);
        $ok($asked['json'] === ['accepted' => true] && count($leads()) === 4 && (int)$leads()[3]->cms_user_id === $outside && $leads()[3]->cms_company_id === null, 'the request is taken from a person the door is closed to');
        $ok($api($late['access_token'], 'request', $pa, ['key' => 'req-' . str_repeat('z', 20)] + $ask)['status'] === 404 && count($leads()) === 4, 'but tells him nothing of the profiles of others');
        $ok($api($late['access_token'], 'logout', [], [])['status'] === 200 && $api($late['access_token'], 'request', [], ['key' => 'req-' . str_repeat('y', 20)] + $ask)['status'] === 401, 'he can sign out; after that no request either');
        $door([]);
        $ok($api($annaKey, 'chat', $pa + ['chat' => $chat])['status'] === 200 && array_column($api($annaKey, 'profiles')['json']['profiles'], 'key') === [(string)$a], 'nobody on the list of the params: a person with access to a service of a company works on, in the profile of the company alone');
        $ok($api($annaKey, 'new', ['profile' => 'personal'])['status'] === 404 && $api($annaKey, 'message', ['profile' => 'personal'], ['message' => 'x', 'clientKey' => str_repeat('p', 20)])['status'] === 404, 'a personal profile remembered by the site — not found, no gift');
        $db->createCommand()->update('{{%cms_deal}}', ['end_at' => time() - 60], ['id' => $a])->execute();
        $over = $api($annaKey, 'profiles')['json']['profiles'];
        $ok(count($over) === 1 && !$over[0]['active'] && $over[0]['reason'] !== null && $api($annaKey, 'chat', $pa + ['chat' => $chat])['status'] === 200 && $api($annaKey, 'message', $pa, ['chatId' => $chat, 'message' => 'x', 'clientKey' => str_repeat('o', 20)])['status'] === 409, 'the service is over: he comes in, reads and is told to prolong it');
        $db->createCommand()->update('{{%cms_deal}}', ['end_at' => time() + 30 * 86400], ['id' => $a])->execute();
        // Access is given and taken from the next request on, a personal service of his own opens the door too.
        $guest = $signIn($browser($outside), ClientSite::CLIENT_ID, (string)ClientSite::save(null, true), $redirect, $resource)['access_token'];
        $ok($api($guest, 'profiles')['json']['code'] === 'door_closed', 'the other person is still outside');
        $deals[] = $own = $service(null, $outside, 'SkeekS AI Прохожего');
        $in = $api($guest, 'profiles');
        $ok($in['status'] === 200 && array_column($in['json']['profiles'], 'key') === [(string)$own], 'a personal service made for him: the next request answers');
        $foreign = [];
        foreach (['chat' => ['chat' => $chat], 'events' => ['chat' => $chat, 'after' => 0], 'files' => ['project' => $p], 'project' => ['project' => $p]] as $op => $query) {
            foreach (['personal', (string)$a] as $profile) {
                $answer = $api($guest, $op, ['profile' => $profile] + $query);
                in_array($answer['status'], [404, 409], true) && !str_contains($answer['body'], 'Ромашк') || $foreign[] = "$op $profile {$answer['status']}";
            }
        }
        $ok($foreign === [] && $api($guest, 'chat', ['profile' => 'personal', 'chat' => $chat])['status'] === 404, 'chats, files and projects of others stay not found' . ($foreign ? ': ' . implode(', ', $foreign) : ''));
        $db->createCommand()->update('{{%cms_deal}}', ['cms_user_id' => 1], ['id' => $own])->execute();
        $ok($api($guest, 'sidebar', ['profile' => 'personal'])['json']['code'] === 'door_closed' && $api($guest, 'message', ['profile' => (string)$own], ['message' => 'x', 'clientKey' => str_repeat('g', 20)])['json']['code'] === 'door_closed', 'the service is not his any more: closed at the next request');
        $given = $allow($outside, $a);
        $ok($api($guest, 'profiles')['json']['profiles'][0]['key'] === (string)$a && $api($guest, 'chat', $pa + ['chat' => $chat])['status'] === 404, 'access to a service of a company: in, and chats of its other people are not found');
        $given->delete();
        $ok($api($guest, 'profiles')['json']['code'] === 'door_closed', 'taken away: closed');
    }
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 0], ['id' => $anna])->execute();
    $ok($api($annaKey, 'profiles')['status'] === 401, 'an account switched off — 401');
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 1], ['id' => $anna])->execute();
    $ok($api($annaKey, 'cancel', $pa, ['chatId' => $chat, 'runId' => $run])['json']['status'] === 'canceled' && $api($annaKey, 'events', $pa + ['chat' => $chat, 'after' => 0])['json']['poll'] === null, 'stopped: nothing to ask about any more');
    $ok($api($annaKey, 'delete', $pa, ['chatId' => $chat])['status'] === 200 && $api($annaKey, 'chat', $pa + ['chat' => $chat])['status'] === 404, 'the chat is deleted by its owner');
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $door([]);
    array_map('unlink', $jars);
    $accounts = $deals ? (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deals])->select('id')->column() : [];
    $site = ClientSite::client();
    $made = $users ? (new Query())->from('{{%cms_lead}}')->where(['cms_user_id' => $users])->select('id')->column() : [];
    $db->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    foreach ([['{{%cms_log}}', ['model_code' => (new skeeks\cms\models\CmsLead())->skeeksModelCode, 'model_id' => $made]], ['{{%cms_web_notify}}', ['model_code' => (new skeeks\cms\models\CmsLead())->skeeksModelCode, 'model_id' => $made]], ['{{%cms_lead_phone}}', ['cms_lead_id' => $made]], ['{{%cms_lead}}', ['id' => $made]], ['{{%cms_user_phone}}', ['cms_user_id' => $users]],
        [ChatApi::CHAT, ['space_deal_id' => $deals]], [Projects::TABLE, ['space_deal_id' => $deals]], [UnitAccount::ENTRY, ['account_id' => $accounts]], [UnitAccount::ACCOUNT, ['id' => $accounts]], ['{{%cms_deal}}', ['id' => $deals]],
        ['cms_oauth_access_token', ['cms_user_id' => $users]], ['cms_oauth_refresh_token', ['cms_user_id' => $users]], ['cms_oauth_authorization_code', ['cms_user_id' => $users]], ['cms_oauth_consent', ['cms_user_id' => $users]], ['cms_oauth_client', ['client_id' => $registered]],
        ['{{%cms_company2user}}', ['cms_company_id' => $companies]], ['{{%cms_company}}', ['id' => $companies]], ['{{%cms_user}}', ['id' => $users]]] as [$table, $where]) {
        reset($where) && $db->createCommand()->delete($table, $where)->execute();
    }
    $site && ($former ? $db->createCommand()->update('cms_oauth_client', $former, ['id' => $site->id])->execute() : $site->delete());
    $db->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
}
echo $exit ? "FAILED\n" : "OK: $checks checks\n";
exit($exit);
