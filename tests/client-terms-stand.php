<?php
/**
 * What a client agrees to before his first message and a telephone confirmed by a person who came without one, over HTTP: the words and the version, every
 * changing operation closed until then and the free ones open, a repeat, a new version, a person whose service the studio has made, the closed door; the page
 * /ai-phone — a wrong code, the attempts, a number of another account, the free units after it.
 *
 * Runs in the php container of a stand: clients on, the door open, params cmsAi.client.terms read from SKEEKS_AI_TERMS (a JSON file with the version), a double of
 * the SMS provider. Everything made is removed.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_TEST_URL=http://nginx SKEEKS_AI_TERMS=/door/version.json php tests/client-terms-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ClientPhone;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\ClientTerms;
use skeeks\cms\ai\service\controllers\ClientApiController;
use skeeks\cms\ai\service\Gifts;
use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
$base = getenv('SKEEKS_AI_TEST_URL') ?: 'http://nginx';
$file = getenv('SKEEKS_AI_TERMS') ?: throw new RuntimeException('Set SKEEKS_AI_TERMS.');
$checks = $exit = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    echo 'ok ' . ++$checks . " — $what\n";
};
$key = static function (int $user): string {
    $client = ClientSite::client() ?? throw new RuntimeException('Make the site first: cms-ai-client/site.');
    $plain = bin2hex(random_bytes(32));
    $token = new CmsOauthAccessToken(['token_hash' => CmsOauthAccessToken::hashToken($plain), 'client_id' => (int)$client->id, 'cms_user_id' => $user, 'resource' => 'http://localhost:8080' . ClientSite::ROUTE,
        'scopes' => json_encode([ClientSite::SCOPE]), 'expires_at' => time() + 600]);
    if (!$token->save(false)) {
        throw new RuntimeException('No token.');
    }
    return $plain;
};
$ask = static function (string $key, string $op, ?array $data = null, string $query = '') use ($base): array {
    $curl = curl_init($base . '/ai-client/' . $op . $query);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Host: localhost:8080', 'Authorization: Bearer ' . $key, 'Content-Type: application/json']]
        + ($data !== null ? [CURLOPT_POSTFIELDS => json_encode((object)$data)] : []));
    $body = json_decode((string)curl_exec($curl), true) ?: [];
    return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body];
};
$was = is_file($file) ? file_get_contents($file) : null;
$version = static fn(string $v) => file_put_contents($file, json_encode($v));
$users = $deals = [];
try {
    $openType();
    $version('test-1');
    [$guest, $owner, $mail, $other] = $users = [$person('Согласие'), $person('Владелец'), $person('Почта'), $person('Чужой')];
    $phone($guest, '+7 900 562-01-01');
    $phone($other, '+7 900 562-04-04');
    $deals[] = $service(null, $owner, 'SkeekS AI согласие');
    $a = $key($guest);
    [$status, $d] = $ask($a, 'profiles');
    $ok($status === 200 && $d['terms']['version'] === 'test-1' && array_column($d['terms']['items'], 'document') === ['terms', 'consent'] && $d['terms']['about'] && $d['needsPhone'] === false, 'a new person is told what to agree to');
    $ok(str_contains($d['terms']['items'][1]['words'], 'Китай') && str_contains($d['terms']['items'][1]['words'], 'США') && !preg_match('/deepseek|openai/i', json_encode($d['terms'])), 'both countries are named beside the checkbox, the suppliers are not');
    $operations = (new ReflectionClassConstant(ClientApiController::class, 'OPERATIONS'))->getValue();
    $wrong = [];
    foreach ($operations as $op => [$method, $profile]) {
        if ($method !== 'POST' || in_array($op, ['logout', 'terms'], true)) {
            continue;
        }
        [$status, $d] = $ask($a, $op, [], $profile ? '?profile=personal' : '');
        (($d['code'] ?? '') === 'terms_required') === !in_array($op, ClientTerms::FREE, true) || $wrong[] = $op;
    }
    $ok($wrong === [], 'every changing operation but the free ones is closed: ' . implode(', ', $wrong));
    $message = static fn(): array => ['message' => 'Первое', 'clientKey' => 'terms-' . bin2hex(random_bytes(12))];
    $ok($ask($a, 'message', $message(), '?profile=personal')[1]['code'] === 'terms_required' && Clients::personal($guest) === null, 'no message, no service and no gift without the agreement');
    foreach ([['version' => 'test-1', 'terms' => true], ['version' => 'test-1', 'terms' => true, 'consent' => 'true'], ['version' => 'test-1', 'terms' => 1, 'consent' => true]] as $half) {
        $ok($ask($a, 'terms', $half)[0] === 400, 'both and only true: ' . json_encode($half));
    }
    $ok($ask($a, 'terms', ['version' => 'other', 'terms' => true, 'consent' => true])[1]['code'] === 'terms_required', 'another version is not what was shown');
    $yes = ['version' => 'test-1', 'terms' => true, 'consent' => true];
    $ok($ask($a, 'terms', $yes)[0] === 200 && $ask($a, 'terms', $yes)[0] === 200, 'agreed, and a repeat');
    $rows = (new Query())->from(ClientTerms::TABLE)->where(['user_id' => $guest])->indexBy('document')->all();
    $ok(count($rows) === 2 && $rows['consent']['words'] === ClientTerms::WORDS['consent'] && str_starts_with($rows['terms']['url'], 'https://') && abs(time() - (int)$rows['terms']['accepted_at']) < 60, 'kept once: the words, the address, the version and the time');
    $ok($ask($a, 'profiles')[1]['terms'] === null && $ask($a, 'message', $message(), '?profile=personal')[0] === 200 && ($deals[] = Clients::personal($guest)) !== null, 'and now the first message is taken');
    $version('test-2');
    $deal = '?profile=' . Clients::personal($guest);
    $ok($ask($a, 'message', $message(), $deal)[1]['code'] === 'terms_required' && $ask($a, 'sidebar', null, $deal)[0] === 200, 'a new version is asked for again; chats can be read');
    $b = $key($owner);
    $ok($ask($b, 'message', $message(), '?profile=' . $deals[0])[1]['code'] === 'terms_required', 'a person whose service the studio has made is asked too');

    // A telephone.
    $c = $key($mail);
    $ok($ask($c, 'profiles')[1]['needsPhone'] === true, 'a person without a telephone is led to it');
    $jar = tempnam(sys_get_temp_dir(), 'ai-phone-');
    $page = static function (string $path, ?array $post = null) use ($base, $jar): array {
        $curl = curl_init($base . $path);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Host: localhost:8080']] + ($post !== null ? [CURLOPT_POSTFIELDS => http_build_query($post)] : []));
        $body = (string)curl_exec($curl);
        return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body, (string)curl_getinfo($curl, CURLINFO_REDIRECT_URL)];
    };
    $ok($page('/ai-phone')[0] === 302 && $page('/ai-phone/send', ['phone' => '1'])[0] === 404 || $page('/ai-phone/send', ['phone' => '1'])[0] === 400, 'a guest is sent to sign in');
    $page('/site?id=' . $mail);
    [$status, $html] = $page('/ai-phone?person=' . $mail . '&window=' . str_repeat('a', 32));
    preg_match('/token=\["([^"]+)","([^"]+)"\]/', $html, $csrf);
    $ok($status === 200 && $csrf && str_contains($html, 'id="phone"'), 'the page');
    $ok(!str_contains($page('/ai-phone?person=' . $guest)[1], 'id="phone"'), 'the CRM is open under another account: no form, an explanation');
    $token = [$csrf[1] => json_decode('"' . $csrf[2] . '"')];
    $proof = static function () use ($page): string {
        $task = json_decode($page('/cms/auth/challenge')[1], true);
        for ($n = 0; $n <= $task['max'] && hash('sha256', $task['nonce'] . '.' . $n) !== $task['challenge']; $n++);
        return json_encode(['nonce' => $task['nonce'], 'time' => $task['time'], 'challenge' => $task['challenge'], 'signature' => $task['signature'], 'number' => $n]);
    };
    $post = static fn(string $what, array $data): array => json_decode($page('/ai-phone/' . $what, $token + $data)[1], true) ?? [];
    $sent = static fn(string $value): ?string => preg_match('/: (\d{4})\./', (string)(new Query())->from('{{%cms_sms_message}}')->where(['phone' => $value])->orderBy(['id' => SORT_DESC])->select('message')->scalar(), $m) ? $m[1] : null;
    $ok($post('send', ['phone' => '+7 900 562-03-03'])['ok'] === false && $sent('+7 900 562-03-03') === null, 'no code without the browser check');
    $ok($post('send', ['phone' => 'abc', 'auth_protect' => $proof()])['ok'] === false, 'not a number');
    $ok($post('send', ['phone' => '+7 900 562-04-04', 'auth_protect' => $proof()])['ok'] === true, 'whose number it is, is not said before the code');
    $said = $post('check', ['code' => $sent('+7 900 562-04-04')]);
    $ok($said['ok'] === false && str_contains($said['error'], 'другой учётной записи') && (int)(new Query())->from('{{%cms_user_phone}}')->where(['value' => '+7 900 562-04-04'])->select('cms_user_id')->scalar() === $other, 'a number of another account stays with it');
    $ok($post('send', ['phone' => '+7 900 562-03-03', 'auth_protect' => $proof()])['ok'] === true, 'a free number');
    $code = $sent('+7 900 562-03-03');
    $wrongCode = $code === '1111' ? '2222' : '1111';
    $ok($post('check', ['code' => $wrongCode])['ok'] === false && !Gifts::phoneConfirmed($mail), 'a wrong code confirms nothing');
    $done = $post('check', ['code' => $code]);
    $ok($done['ok'] === true && str_contains($done['back'], '/ai/phone?how=phone') && Gifts::phoneConfirmed($mail), 'the right one does, and leads back to the site');
    $ok($post('check', ['code' => $code])['ok'] === false, 'the code works once');
    $after = $ask($c, 'profiles')[1];
    $ok($after['needsPhone'] === false && !empty($after['profiles'][0]['gift']), 'the free units wait for the first message');
    echo "PASSED $checks\n";
} catch (Throwable $e) {
    $exit = 1;
    echo $e->getMessage(), ' at ', basename($e->getFile()), ':', $e->getLine(), "\n";
} finally {
    $was === null ? @unlink($file) : file_put_contents($file, $was);
    $db->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    $made = array_map('intval', (new Query())->from('{{%cms_deal}}')->where(['cms_user_id' => $users])->select('id')->column());
    $chats = array_map('intval', (new Query())->from('{{%cms_ai_chat}}')->where(['owner_id' => $users])->select('id')->column());
    foreach (['cms_ai_run' => ['chat_id' => $chats], 'cms_ai_message' => ['chat_id' => $chats], 'cms_ai_chat' => ['id' => $chats], 'cms_ai_project' => ['owner_id' => $users], 'cms_ai_gift' => ['user_id' => $users], 'cms_ai_account' => ['cms_deal_id' => $made],
        'cms_deal' => ['id' => $made], 'cms_ai_client_terms' => ['user_id' => $users], 'cms_oauth_access_token' => ['cms_user_id' => $users], 'cms_user_phone' => ['cms_user_id' => $users], 'cms_user' => ['id' => $users]] as $table => $where) {
        reset($where) && $db->getTableSchema($table) && $db->createCommand()->delete($table, $where)->execute();
    }
    $db->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
}
exit($exit);
