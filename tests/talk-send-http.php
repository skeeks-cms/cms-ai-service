<?php
/**
 * The brief of a talk sent by a person who has signed in, over HTTP (SiteTalk::sendAs, ClientSite::allows; docs/site-talk.md, «Отправка через вход»): what the key of
 * the page «SkeekS Сайт» opens and what it does not, whose the deal is, somebody else's talk, two at once, a talk that is over, an account without contacts,
 * a stranger who signs up with a code. The model is not called: the talks are written here. Everything made is removed.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_TEST_URL=http://crm:8080 php tests/talk-send-http.php
 *
 * The web application declares the address of return: params cmsAi.client.siteTalk.redirectUris = ['http://localhost:18586/ai/return'].
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\controllers\ClientApiController;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteTalk;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsLeadEmail;
use skeeks\cms\models\CmsLeadPhone;
use skeeks\cms\models\CmsUser;
use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use skeeks\cms\oauth2\models\CmsOauthClient;

require __DIR__ . '/support/clients.php';
$base = getenv('SKEEKS_AI_TEST_URL') ?: 'http://nginx';
$origin = 'http://localhost:8080';
$redirect = 'http://localhost:18586/ai/return';
$checks = 0;
$ok = static function (bool $condition, string $what, $more = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ' ' . mb_substr(json_encode($more, JSON_UNESCAPED_UNICODE) ?: '', 0, 900));
    }
    echo 'ok ' . ++$checks . " — $what\n";
};
$handle = static function (string $method, string $path, array $headers = [], $body = null, ?string $jar = null) use ($base) {
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => array_merge(['Host: localhost:8080', 'Expect:'], $headers)]
        + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []) + ($jar ? [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar] : []));
    return $curl;
};
$read = static function ($curl, string $raw): array {
    $size = (int)curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    preg_match('/^location:\s*(\S+)/mi', substr($raw, 0, $size), $m);
    return ['status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'location' => $m[1] ?? null, 'body' => substr($raw, $size), 'json' => json_decode(substr($raw, $size), true)];
};
$http = static function (...$ask) use ($handle, $read): array {
    $curl = $handle(...$ask);
    $answer = $read($curl, (string)curl_exec($curl));
    curl_close($curl);
    return $answer;
};
$together = static function (array $curls) use ($read): array {
    $multi = curl_multi_init();
    array_map(static fn($c) => curl_multi_add_handle($multi, $c), $curls);
    do {
        curl_multi_exec($multi, $active);
        $active && curl_multi_select($multi, 0.2);
    } while ($active);
    return array_map(static fn($c): array => $read($c, (string)curl_multi_getcontent($c)), $curls);
};
$api = static fn(?string $key, string $op, ?array $data = null, string $query = ''): array => [$data === null ? 'GET' : 'POST', '/ai-client/' . $op . $query, array_merge($key !== null ? ['Authorization: Bearer ' . $key] : [], ['Content-Type: application/json']), $data === null ? null : json_encode($data ?: new stdClass())];
$jars = [];
$signIn = static function (string $jar, string $secret) use ($http, $origin, $redirect): array {
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $url = '/cms/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => ClientSite::SITE_CLIENT_ID, 'redirect_uri' => $redirect, 'resource' => $origin . '/ai-client', 'state' => 'st', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256']);
    $screen = $http('GET', $url, [], null, $jar);
    preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)"~', $screen['body'], $m, PREG_SET_ORDER);
    $fields = ['decision' => 'allow'] + array_combine(array_column($m, 1), array_map(static fn(string $v): string => html_entity_decode($v, ENT_QUOTES), array_column($m, 2)));
    $answer = $screen['location'] !== null ? $screen : $http('POST', $url, [], http_build_query($fields), $jar);
    parse_str((string)parse_url((string)$answer['location'], PHP_URL_QUERY), $back);
    $token = $http('POST', '/cms/oauth/token', [], http_build_query(['grant_type' => 'authorization_code', 'code' => $back['code'] ?? '', 'redirect_uri' => $redirect, 'client_id' => ClientSite::SITE_CLIENT_ID, 'client_secret' => $secret, 'code_verifier' => $verifier]));
    return ['screen' => $screen['body'], 'key' => $token['json']['access_token'] ?? null];
};
$newJar = static function (int $user) use ($http, &$jars): string {
    $jars[] = $jar = tempnam(sys_get_temp_dir(), 'talk-send-');
    $user && $http('GET', '/site?id=' . $user, [], null, $jar);
    return $jar;
};
$db = Yii::$app->db;
$formerClient = CmsOauthClient::find()->andWhere(['client_id' => ClientSite::SITE_CLIENT_ID])->asArray()->one();
$formerSwitch = SiteTalk::switched();
$before = (int)CmsLead::find()->max('id');
$leads = static fn(): array => CmsLead::find()->andWhere(['>', 'id', $before])->andWhere(['like', 'source_ref', 'skeeks-site:%', false])->orderBy(['id' => SORT_ASC])->all();
$users = [];
$talks = [];
$exit = 0;
try {
    $secret = (string)ClientSite::save([$redirect], true, ClientSite::SITE_CLIENT_ID);
    SiteTalk::turn(true, 1);
    // A talk as SiteTalk writes it, with what the tests of the talk itself have checked.
    $seal = new ReflectionMethod(SiteTalk::class, 'seal');
    $talk = static function (bool $ready = true, int $age = 0) use ($db, $seal, &$talks): string {
        $key = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        [$brief] = SiteBrief::merge(SiteBrief::blank(), ['kind' => 'venue', 'set' => array_map(static fn(string $f, $v): array => ['field' => $f, 'value' => $v, 'from' => 'said'], array_keys($set = ['about.what' => 'Кофейня', 'about.name' => 'Зерно', 'contact.address' => 'Тестовая улица, 5', 'contact.phone' => '[телефон 1]'] + ($ready ? ['contact.hours' => '8:00–20:00'] : [])), $set)]);
        $data = ['messages' => [['role' => 'user', 'id' => 'x', 'text' => 'Кофейня «Зерно», звоните [телефон 1]'], ['role' => 'assistant', 'text' => 'Ясно.']], 'brief' => $brief, 'marks' => ['[телефон 1]' => ['79000000077', '8 900 000-00-77']], 'asks' => [], 'again' => [], 'consent' => ['document' => 'https://skeeks-site.ru/talk-consent', 'version' => '1', 'at' => time()], 'page' => 'https://skeeks-site.ru/', 'utm' => []];
        $db->createCommand()->insert(SiteTalk::TABLE, ['key_hash' => hash('sha256', $key), 'visitor' => bin2hex(random_bytes(16)), 'browser' => bin2hex(random_bytes(16)), 'said' => 1, 'data' => $seal->invoke(null, $data, $key), 'created_at' => time() - $age])->execute();
        $talks[] = hash('sha256', $key);
        return $key;
    };
    $consent = ['accepted' => true, 'document' => 'https://skeeks-site.ru/~legal-consent', 'version' => '19.11.2026'];
    $number = static fn(): string => '+7 926 ' . random_int(100, 999) . '-' . random_int(10, 99) . '-' . random_int(10, 99);
    $users = [$anna = $person('Анна'), $vera = $person('Вера'), $bare = $person('Без контактов')];
    $phone($anna, $annaPhone = $number());
    $phone($anna, '+7 926 111-22-33', false);
    $phone($vera, $veraPhone = $number());

    // ---------- the sign-in and what its key opens ----------
    $in = $signIn($newJar($anna), $secret);
    $ok($in['key'] !== null && str_contains($in['screen'], 'Войти, чтобы отправить бриф сайта') && str_contains($in['screen'], 'передаст бриф сайта сотрудникам SkeekS от вашего имени') && !str_contains($in['screen'], 'вашим чатам') && !str_contains($in['screen'], 'не проверено'), 'незнакомому с чатом человеку вход открыт, экран — короткий и о брифе, а не о чатах', [$in['key'] !== null, mb_substr(trim(preg_replace('~\s+~u', ' ', strip_tags(preg_replace('~<style.*?</style>~s', '', $in['screen'])))), 0, 700)]);
    $a = $in['key'];
    $v = $signIn($newJar($vera), $secret)['key'];
    $who = $http(...$api($a, 'talk-person'));
    $ok($who['status'] === 200 && $who['json']['name'] === 'Анна Проверка' && $who['json']['contacts'] === ['•••-' . substr($annaPhone, -5, 2) . '-' . substr($annaPhone, -2)], 'странице — имя и часть подтверждённого телефона; неподтверждённого нет', $who);
    $ok($http(...$api(null, 'talk-person'))['status'] === 401 && $http(...$api(null, 'talk-send', []))['status'] === 401 && $http(...$api(str_repeat('x', 64), 'talk-send', []))['status'] === 401, 'без ключа и с выдуманным — 401');
    // Whoever is let into the chat, by this key he is not: every other operation, also with a service of his own.
    $openType();
    $deal = $service(null, $anna, 'SkeekS AI проверка');
    $list = (new ReflectionClass(ClientApiController::class))->getConstant('OPERATIONS');
    $opened = [];
    foreach (array_diff_key($list, array_flip(ClientSite::SITE_OPERATIONS)) as $op => [$method, $profile]) {
        $r = $http(...$api($a, $op, $method === 'POST' ? [] : null, $profile ? '?profile=' . $deal : ''));
        $r['status'] === 404 && $r['json'] === ['error' => $r['json']['error'], 'code' => 'not_found'] || $opened[] = $op . ' ' . $r['status'];
    }
    $ok($opened === [] && count($list) > 40, 'даже человеку с услугой SkeekS AI этот ключ не открывает ни чата, ни юнитов, ни проектов', $opened);

    // ---------- the deal ----------
    $key = $talk();
    $send = ['key' => $key, 'name' => 'Анна', 'consent' => $consent, 'text' => ''];
    $ok($http(...$api($a, 'talk-send', ['consent' => null] + $send))['status'] === 400 && $http(...$api($a, 'talk-send', ['consent' => ['accepted' => false] + $consent] + $send))['status'] === 400 && !$leads(), 'без согласия сделки нет', [$http(...$api($a, 'talk-send', ['consent' => null] + $send)), count($leads())]);
    $three = $together([$handle(...$api($a, 'talk-send', $send)), $handle(...$api($a, 'talk-send', $send)), $handle(...$api($v, 'talk-send', $send))]);
    $codes = array_column($three, 'status');
    $ok(count($leads()) === 1 && in_array(200, $codes, true) && !array_diff($codes, [200, 409]), 'два нажатия и чужой вход сразу — одна сделка', $codes);
    $db->createCommand()->delete(CmsLead::tableName(), ['id' => (int)$leads()[0]->id])->execute();

    $key = $talk();
    // What the body says of the person means nothing; a phone he has typed is no contact while his account has one.
    $r = $http(...$api($a, 'talk-send', ['key' => $key, 'user' => $vera, 'user_id' => $vera, 'cms_user_id' => $vera, 'phone' => $veraPhone, 'email' => 'vera@example.org'] + $send));
    $lead = $leads()[0] ?? null;
    $phones = array_map(static fn($p): string => (string)preg_replace('/\D/', '', $p->value), CmsLeadPhone::find()->andWhere(['cms_lead_id' => (int)$lead?->id])->all());
    $ok($r['json'] === ['accepted' => true] && count($leads()) === 1 && (int)$lead->cms_user_id === $anna && $phones === [preg_replace('/\D/', '', $annaPhone)] && !CmsLeadEmail::find()->andWhere(['cms_lead_id' => $lead->id])->exists(), 'сделка того, чей ключ: подмена человека и чужой телефон в запросе ничего не дают', [$r, $phones]);
    $data = (array)$lead->source_data;
    $ok($data['brief']['kind'] === 'venue' && $data['brief']['fields']['contact.phone']['v'] === '8 900 000-00-77' && $data['user_id'] === $anna && str_contains($lead->description, 'телефон и почта — из неё') && !str_contains($lead->description, substr($veraPhone, -5)), 'бриф по схеме с настоящими контактами; откуда телефон — сказано', $lead->description);
    $ok($http(...$api($a, 'talk-send', ['key' => $key] + $send))['json'] === ['accepted' => true] && $http(...$api($v, 'talk-send', ['key' => $key] + $send))['json'] === ['accepted' => true] && count($leads()) === 1, 'повтор и чужое повторение отправленного — сделка одна, и она прежняя');
    $ok((int)CmsUser::find()->andWhere(['>', 'id', max($users)])->count() === 0, 'новых людей не появилось');

    // ---------- a talk that is not his, or is over ----------
    $alien = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $none = $http(...$api($a, 'talk-send', ['key' => $alien] + $send));
    foreach (['просроченный' => $talk(true, SiteTalk::KEEP + 5), 'короткий' => 'abc', 'не строка' => ['a']] as $what => $bad) {
        $r = $http(...$api($a, 'talk-send', ['key' => $bad] + $send));
        $ok($r['status'] === 404 && $r['body'] === $none['body'] && count($leads()) === 1, "ключ $what: ответ тот же, что у несуществующего", $r);
    }

    // ---------- the switch, an unfinished talk, an account without contacts, the limit ----------
    SiteTalk::turn(false, 1);
    $r = $http(...$api($v, 'talk-send', ['key' => $talk(false), 'name' => '', 'text' => 'Кофейня «Зерно», часы скажу потом'] + $send));
    $lead = $leads()[1] ?? null;
    $ok($r['status'] === 200 && (int)$lead->cms_user_id === $vera && str_contains($lead->name, 'Вера') && str_contains($lead->description, 'Не хватает') && str_contains($lead->description, 'часы скажу потом'), 'разговоры выключены: недособранный бриф всё равно уходит, имя взято из учётной записи', [$r, $lead?->description]);
    SiteTalk::turn(true, 1);
    $b = $signIn($newJar($bare), $secret)['key'];
    $key = $talk();
    $ok($http(...$api($b, 'talk-person'))['json']['contacts'] === [] && $http(...$api($b, 'talk-send', ['key' => $key] + $send))['status'] === 400 && count($leads()) === 2, 'в учётной записи нет подтверждённых контактов: просим телефон или почту');
    $typed = $number();
    $r = $http(...$api($b, 'talk-send', ['key' => $key, 'phone' => $typed] + $send));
    $lead = $leads()[2] ?? null;
    $ok($r['status'] === 200 && (int)$lead->cms_user_id === $bare && !CmsLeadPhone::find()->andWhere(['cms_lead_id' => $lead->id])->exists() && str_contains($lead->description, $typed), 'указанный телефон — строка в сделке, а не контакт: чужой номер не привяжет её к другому клиенту', $lead?->description);
    $codes = [];
    for ($i = 0; $i < 3; $i++) {
        $codes[] = $http(...$api($a, 'talk-send', ['key' => $last = $talk()] + $send))['status'];
    }
    $ok($codes === [200, 200, 429] && (new yii\db\Query())->from(SiteTalk::TABLE)->where(['key_hash' => hash('sha256', $last), 'state' => 'talk'])->exists(), 'три сделки в день на человека; отказ разговора не стирает', $codes);

    // ---------- a guest as before; out ----------
    $site = 'Authorization: Basic ' . base64_encode(ClientSite::SITE_CLIENT_ID . ':' . $secret);
    $r = $http('POST', '/ai-client/site-talk', [$site, 'Content-Type: application/json'], json_encode(['op' => 'send', 'key' => $last, 'phone' => $guest = $number(), 'user' => $anna] + $send));
    $lead = $leads()[5] ?? null;
    $ok($r['status'] === 200 && $lead && !$lead->cms_user_id && CmsLeadPhone::find()->andWhere(['cms_lead_id' => $lead->id])->exists(), 'без входа — прежняя отправка с телефоном, человек из запроса не берётся', $r);
    $ok($http(...$api($a, 'logout', []))['status'] === 200 && $http(...$api($a, 'talk-send', ['key' => $talk()] + $send))['status'] === 401, 'вышел — ключ больше ничего не отправит');
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n");
    $exit = 1;
} finally {
    foreach ($leads() as $lead) {
        $db->createCommand()->delete('{{%cms_log}}', ['model_code' => $lead->skeeksModelCode, 'model_id' => (int)$lead->id])->execute();
        $db->createCommand()->delete(CmsLead::tableName(), ['id' => (int)$lead->id])->execute();
    }
    $talks && $db->createCommand()->delete(SiteTalk::TABLE, ['key_hash' => $talks])->execute();
    CmsOauthAccessToken::deleteAll(['cms_user_id' => $users ?: 0]);
    isset($deal) && $db->createCommand()->delete('{{%cms_deal}}', ['id' => $deal])->execute();
    $users && $db->createCommand()->delete('{{%cms_user}}', ['id' => $users])->execute();
    $formerClient ? $db->createCommand()->update(CmsOauthClient::tableName(), $formerClient, ['id' => $formerClient['id']])->execute() : CmsOauthClient::deleteAll(['client_id' => ClientSite::SITE_CLIENT_ID]);
    SiteTalk::turn((bool)(int)$formerSwitch['is_on'], 1);
    array_map('unlink', $jars);
}
echo $exit ? "FAILED after $checks checks\n" : "$checks checks, all passed\n";
exit($exit);
