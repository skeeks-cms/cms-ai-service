<?php
/**
 * A request of a guest over HTTP (SiteRequests; platform-plan hosting/skeeks-site.md, stage С1): only the site with its secret, checks of
 * the fields, repeats, limits, the deal and its card. Runs like client-api-http.php; made deals and the client's former row are put back.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_TEST_URL=http://nginx php tests/site-request-http.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\SiteRequests;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsLeadPhone;
use skeeks\cms\oauth2\models\CmsOauthClient;

require __DIR__ . '/support/clients.php';
$base = getenv('SKEEKS_AI_TEST_URL') ?: 'http://nginx';
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    echo 'ok ' . ++$checks . " — $what\n";
};
$handle = static function (string $path, ?string $auth, $body, string $method, ?string $jar = null) use ($base) {
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => $jar !== null,
        CURLOPT_HTTPHEADER => array_merge(['Host: localhost:8080', 'Expect:', 'Content-Type: application/json'], $auth !== null ? ['Authorization: ' . $auth] : [])]
        + ($body !== null ? [CURLOPT_POSTFIELDS => is_array($body) ? json_encode($body) : $body] : []) + ($jar ? [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar] : []));
    return $curl;
};
$http = static function (string $path, ?string $auth, $body = null, string $method = 'POST', ?string $jar = null) use ($handle): array {
    $curl = $handle($path, $auth, $body, $method, $jar);
    $text = (string)curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return ['status' => $status, 'body' => $text, 'json' => json_decode($text, true)];
};
$leads = static fn(): array => CmsLead::find()->andWhere(['like', 'source_ref', 'skeeks-site:%', false])->orderBy(['id' => SORT_ASC])->all();
$phones = static fn(CmsLead $lead): array => array_map(static fn($p) => preg_replace('/\D/', '', $p->value), CmsLeadPhone::find()->andWhere(['cms_lead_id' => $lead->id])->all());

$before = array_map(static fn(CmsLead $l): int => (int)$l->id, $leads());
$former = CmsOauthClient::find()->andWhere(['client_id' => ClientSite::CLIENT_ID])->asArray()->one();
$formerOwn = CmsOauthClient::find()->andWhere(['client_id' => ClientSite::SITE_CLIENT_ID])->asArray()->one();
$jar = tempnam(sys_get_temp_dir(), 'site-request-');
$new = static fn(): array => array_values(array_filter($leads(), static fn(CmsLead $l): bool => !in_array((int)$l->id, $before, true)));
$exit = 0;
try {
    $secret = (string)ClientSite::save($former ? null : ['http://localhost:8085/login/callback'], true);
    $own = (string)ClientSite::save($formerOwn ? null : ['http://localhost:8086/ai/return'], true, ClientSite::SITE_CLIENT_ID);
    $site = 'Basic ' . base64_encode(ClientSite::CLIENT_ID . ':' . $secret);
    // Every run is another visitor with another phone: requests of the runs before are counted by the limits of the day.
    $visitor = bin2hex(random_bytes(16));
    $number = static fn(): string => '+7 926 ' . random_int(100, 999) . '-' . random_int(10, 99) . '-' . random_int(10, 99);
    $key = static fn(): string => 'test_' . bin2hex(random_bytes(12));
    $phone = $number();
    $ask = ['key' => $key(), 'visitor' => $visitor, 'text' => "Пекарня «Зерно» <script>alert(1)</script>\nhttps://evil.example/x \u{202E}хлеб", 'name' => 'Мария <b>', 'phone' => $phone,
        'consent' => ['accepted' => true, 'document' => 'https://skeeks-site.ru/~legal-consent', 'version' => '19.11.2026'], 'page' => 'https://skeeks-site.ru/?utm_source=test', 'utm' => ['utm_campaign' => 'winter', 'x' => 'y']];
    $send = static fn(array $change = [], ?string $auth = null): array => $http('/ai-client/site-request', $auth ?? $site, $change + $ask);

    // ---------- who may ----------
    foreach (['nobody' => '', 'a wrong secret' => 'Basic ' . base64_encode(ClientSite::CLIENT_ID . ':wrong'), 'another client' => 'Basic ' . base64_encode('other:' . $secret), 'a key instead' => 'Bearer ' . $secret, 'no secret' => 'Basic ' . base64_encode(ClientSite::CLIENT_ID)] as $who => $auth) {
        $answer = $send([], $auth);
        $ok($answer['status'] === 401 && $answer['json']['code'] === 'unauthorized', "$who — refused");
    }
    CmsOauthClient::updateAll(['is_active' => 0], ['client_id' => ClientSite::CLIENT_ID]);
    $ok($send()['status'] === 401, 'the client is switched off — refused');
    CmsOauthClient::updateAll(['is_active' => 1], ['client_id' => ClientSite::CLIENT_ID]);
    $other = 'Basic ' . base64_encode(ClientSite::SITE_CLIENT_ID . ':' . $own);
    $ok($send(['text' => ''], $other)['status'] === 400 && $send([], 'Basic ' . base64_encode(ClientSite::SITE_CLIENT_ID . ':' . $secret))['status'] === 401, 'the second site of ours is told by its own secret, not by the one of the first');
    $ok($http('/ai-client/site-request', $site, null, 'GET')['status'] === 405, 'not by GET');
    $ok($http('/ai-client/sidebar', $site, null, 'GET')['status'] === 401 && $http('/ai-client/request', $site, $ask)['status'] === 401, 'the secret of the site opens no other operation');

    // ---------- the fields ----------
    $consent = $ask['consent'];
    foreach (['no consent' => ['consent' => null], 'the consent as a word' => ['consent' => ['accepted' => 'true'] + $consent], 'the consent without a version' => ['consent' => ['version' => ''] + $consent], 'a document without https' => ['consent' => ['document' => 'http://skeeks-site.ru/x'] + $consent],
        'no text' => ['text' => ' '], 'a text too long' => ['text' => str_repeat('я', SiteRequests::TEXT + 1)], 'a text that is not a text' => ['text' => ['a']], 'no name' => ['name' => ''], 'a name too long' => ['name' => str_repeat('я', 101)],
        'no phone' => ['phone' => ''], 'a phone that is not a phone' => ['phone' => 'позвоните'], 'a short phone' => ['phone' => '+7 926 1'], 'no key' => ['key' => null], 'a wrong key' => ['key' => "aaaaaaaaaaaaaaaa%"], 'no visitor' => ['visitor' => null], 'an address instead of a hash' => ['visitor' => '127.0.0.1']] as $what => $change) {
        $answer = $send($change);
        $ok($answer['status'] === 400 && is_string($answer['json']['error'] ?? null), "$what — refused");
    }
    $ok($http('/ai-client/site-request', $site, 'not json')['status'] === 400 && $new() === [], 'a body that is not JSON; nothing has been made');

    // ---------- the deal ----------
    $one = $send();
    $deal = $new()[0] ?? null;
    $ok($one['status'] === 200 && $one['json'] === ['accepted' => true] && $deal && count($new()) === 1, 'accepted: one deal, the answer says nothing more');
    $ok($deal->source_name === 'SkeekS Сайт' && $deal->source_type === 'api' && $phones($deal) === [preg_replace('/\D/', '', $phone)] && $deal->status === CmsLead::STATUS_NEW || (int)$deal->executor_id > 0, 'the source, the phone as a contact, the route of inbound requests');
    $ok(str_contains($deal->description, "<script>alert(1)</script>\nhttps://evil.example/x") && !str_contains($deal->description, "\u{202E}") && str_contains($deal->description, 'версия «19.11.2026»') && abs($deal->source_data['consent']['at'] - time()) < 120, 'the words are kept as text without hidden signs, the consent with its time');
    $ok($deal->utm_source === 'test' && $deal->utm_campaign === 'winter' && !isset($deal->source_data['utm']['x']), 'the marks of the page');
    $http('/site?id=1', null, null, 'GET', $jar);
    $card = $http('/~sxx/cms/admin-cms-lead/view?pk=' . $deal->id, null, null, 'GET', $jar);
    $ok($card['status'] === 200 && str_contains($card['body'], '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($card['body'], '<script>alert(1)</script>') && !str_contains($card['body'], 'Мария <b>') && !preg_match('/href="https:\/\/evil\.example/', $card['body']), 'in the card it is text: no markup, no link');

    // ---------- repeats ----------
    $ok($send()['json'] === ['accepted' => true] && $send(['visitor' => bin2hex(random_bytes(16))])['status'] === 200 && count($new()) === 1, 'the same key, also from another address: no second deal');
    $ok($send(['text' => 'Другие слова', 'visitor' => bin2hex(random_bytes(16))])['status'] === 200 && count($new()) === 1, 'the same key with other words: it is the key that tells a repeat');
    $ok($send(['key' => $key()])['status'] === 200 && count($new()) === 1, 'the page opened anew, the same words and phone: no second deal');
    $together = static function (array $asks) use ($handle, $site, $ask): array {
        $many = curl_multi_init();
        $handles = array_map(static fn(array $one) => $handle('/ai-client/site-request', $site, $one + $ask, 'POST'), $asks);
        array_map(static fn($h) => curl_multi_add_handle($many, $h), $handles);
        do {
            curl_multi_exec($many, $running);
            curl_multi_select($many, 0.2);
        } while ($running);
        return array_count_values(array_map(static fn($h) => (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE), $handles));
    };
    $race = ['key' => $key(), 'text' => 'Одновременно', 'phone' => $number(), 'visitor' => bin2hex(random_bytes(16))];
    $ok($together(array_fill(0, 5, $race)) === [200 => 5] && count($new()) === 2, 'five at the same moment: one deal');
    $race = ['phone' => $number(), 'visitor' => bin2hex(random_bytes(16))];
    $codes = $together(array_map(static fn(int $i): array => ['key' => $key(), 'text' => 'Разные ' . $i] + $race, range(1, 6)));
    $ok(($codes[200] ?? 0) === 3 && ($codes[429] ?? 0) === 3 && count($new()) === 5, 'six different ones at the same moment do not pass the limit together');
    foreach (array_slice($new(), 2) as $lead) {
        $lead->delete();
    }

    // ---------- limits ----------
    $send(['key' => $key(), 'text' => 'Второй']);
    $send(['key' => $key(), 'text' => 'Третий']);
    $fourth = $send(['key' => $key(), 'text' => 'Четвёртый', 'visitor' => bin2hex(random_bytes(16))]);
    $ok(count($new()) === 4 && $fourth['status'] === 429 && $fourth['json']['code'] === 'limit', 'three a day with one phone');
    $ok($send()['status'] === 200 && count($new()) === 4, 'a repeat of an accepted one is not refused');
    $send(['key' => $key(), 'phone' => $number()]);
    $send(['key' => $key(), 'phone' => $number()]);
    $sixth = $send(['key' => $key(), 'phone' => $number()]);
    $ok(count($new()) === 6 && $sixth['status'] === 429, 'five a day from one address');
    $ok($send(['key' => $key(), 'phone' => $number(), 'visitor' => bin2hex(random_bytes(16))])['status'] === 200 && count($new()) === 7, 'another visitor is not in the way of it');
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    $exit = 1;
} finally {
    foreach ($new() as $lead) {
        $lead->delete();
    }
    CmsOauthClient::deleteAll(['client_id' => array_keys(ClientSite::CLIENTS)]);
    foreach (array_filter([$former, $formerOwn]) as $row) {
        $db->createCommand()->insert(CmsOauthClient::tableName(), $row)->execute();
    }
    @unlink($jar);
}
exit($exit);
