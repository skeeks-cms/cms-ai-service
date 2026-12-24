<?php
/**
 * The card of a client's SkeekS AI service over HTTP (platform-plan crm/ai-client.md, step К1-2): who sees the settings and the
 * conversation, numbers of another service, texts and files of a client shown as text, the headers of files, the journal.
 *
 * Runs in the php container of a stand whose web application has clients on. Everything made is removed.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_TEST_URL=http://nginx php tests/client-card-http.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientView;
use skeeks\cms\ai\service\Gifts;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\rbac\CmsManager;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
$base = getenv('SKEEKS_AI_TEST_URL') ?: 'http://nginx';
$auth = Yii::$app->authManager;
$checks = $exit = 0;
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, 'FAILED in the cleanup: ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    exit(1);
});
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$jars = $users = $companies = $deals = $leads = [];
$get = static function (int $user, string $path, ?array $post = null) use ($base, &$jars): array {
    $ask = static function (string $path, string $jar, ?array $post = null) use ($base): array {
        $headers = '';
        $curl = curl_init($base . $path);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => ['Host: localhost:8080'], CURLOPT_TIMEOUT => 60,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$headers): int { $headers .= strtolower($line); return strlen($line); }]);
        // As the form of the administration sends itself.
        $post !== null && curl_setopt_array($curl, [CURLOPT_POSTFIELDS => http_build_query($post), CURLOPT_HTTPHEADER => ['Host: localhost:8080', 'X-Requested-With: XMLHttpRequest', 'X-CSRF-Token: ' . ($post['_csrf'] ?? '')]]);
        $body = (string)curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return [$status, $body, $headers];
    };
    if (!isset($jars[$user])) {
        $jars[$user] = tempnam(sys_get_temp_dir(), 'ai-card-');
        $ask('/site?id=' . $user, $jars[$user]);
    }
    return $ask('/~sxx/' . (str_starts_with($path, '/') ? substr($path, 1) : 'cms/admin-cms-deal/' . $path), $jars[$user], $post);
};
try {
    $openType();
    [$anna, $keeper, $other] = $users = [$person('Анна'), $person('Ведущий', true), $person('Чужой', true)];
    foreach ([$keeper, $other] as $user) {
        foreach ([CmsManager::PERMISSION_ADMIN_ACCESS, 'cms/admin-company'] as $name) {
            $auth->assign($auth->getPermission($name), $user);
        }
    }
    $companies = [$company('Карточка А', [$anna]), $company('Карточка Б', [])];
    $db->createCommand()->insert('{{%cms_company2manager}}', ['cms_company_id' => $companies[0], 'cms_user_id' => $keeper, 'created_at' => time()])->execute();
    [$a, $b] = $deals = [$service($companies[0], null, 'SkeekS AI А'), $service($companies[1], null, 'SkeekS AI Б')];
    $chat = static function (int $deal) use ($db, $anna): int {
        $db->createCommand()->insert(Projects::TABLE, ['site_id' => Yii::$app->skeeks->site->id, 'space_deal_id' => $deal, 'kind' => 'personal', 'name' => 'x', 'owner_id' => $anna, 'source_key' => 'personal:card:' . $deal, 'created_at' => time(), 'instructions' => '', 'skills' => '', 'revision' => 0])->execute();
        $db->createCommand()->insert(ChatApi::CHAT, ['owner_id' => $anna, 'site_id' => Yii::$app->skeeks->site->id, 'space_deal_id' => $deal, 'ai_project_id' => (int)$db->lastInsertID, 'engine' => 'codex', 'title' => 'Чат <i>' . $deal . '</i>', 'updated_at' => time()])->execute();
        $id = (int)$db->lastInsertID;
        $db->createCommand()->insert(ChatApi::MESSAGE, ['chat_id' => $id, 'role' => 'user', 'text' => '<script>alert("' . $deal . '")</script>', 'created_at' => time()])->execute();
        return $id;
    };
    [$ca, $cb] = [$chat($a), $chat($b)];
    $lines = static fn(): int => (int)(new Query())->from(ClientView::TABLE)->where(['cms_deal_id' => [$a, $b]])->count();

    [$status, $body] = $get(1, "view?pk=$a");
    $ok($status === 200 && str_contains($body, 'Кто пользуется') && str_contains($body, 'Переписка клиента') && $lines() === 0, 'an administrator: the settings and the tab; the card itself opens nothing of the client');
    // The CRM of a stand may send a new employee to fill his profile (302): the page itself is in the answer.
    [, $body] = $get($keeper, "view?pk=$a");
    $ok(str_contains($body, 'Кто пользуется') && !str_contains($body, 'ai-client-view'), 'the manager of the service without the right: the settings, no conversation');
    $ok($get($keeper, "ai-client-view?pk=$a")[0] === 403 && $get($keeper, "ai-client-view?pk=$a&chat=$ca")[0] === 403 && $get($keeper, "ai-client-file?pk=$a&chat=$ca&path=a.txt")[0] === 403 && $lines() === 0, 'and no way to it by the address');
    foreach (['ai-client-site-open', 'ai-client-site-close', 'ai-client-view'] as $page) {
        $ok(in_array($get($other, "$page?pk=$a")[0], [403, 404], true), "an employee without this service: $page is closed");
    }
    $ok(!in_array($get($anna, "ai-client-view?pk=$a&chat=$ca")[0], [200], true), 'the client himself has no way into the administration');
    [$status, $body] = $get(1, "ai-client-view?pk=$a&chat=$ca");
    $ok($status === 200 && str_contains($body, '&lt;script&gt;alert(&quot;' . $a) && !str_contains($body, '<script>alert("' . $a) && !str_contains($body, 'Чат <i>'), 'words of the client are shown as text');
    $ok($lines() === 1, 'the opening is written');
    $ok($get(1, "ai-client-view?pk=$a&chat=$cb")[0] === 404 && $get(1, "ai-client-file?pk=$a&chat=$cb&path=a.txt")[0] === 404 && $get(1, "ai-client-view?pk=$a&project=999999999")[0] === 404 && $lines() === 1, 'a chat of another service under this address — not found, nothing written');
    [$status, , $headers] = $get(1, "ai-client-file?pk=$a&chat=$ca&path=" . urlencode('site/index.html'));
    $ok($status === 200 && str_contains($headers, "content-security-policy: default-src 'none'; sandbox") && str_contains($headers, 'content-disposition: attachment') && str_contains($headers, 'application/octet-stream') && str_contains($headers, 'nosniff'), 'a page of the client is only saved, never opened from the address of the CRM');
    [$status, $body] = $get(1, "ai-client-view?pk=$a&chat=$ca&path=" . urlencode('site/index.html'));
    $ok($status === 200 && preg_match('/<iframe[^>]*sandbox=""/', $body) === 1 && $lines() === 3, 'on the page of the CRM — in a frame with an empty sandbox; every file is written');

    // ---------- «Кто пользуется» and «Впустить» from the deal of a request (step К1-5) ----------
    $ok($get(1, "ai-client-people?pk=$a")[0] === 404 && str_contains($get(1, "view?pk=$a")[1], '«Доступ и уведомления» этой карточки'), 'who uses the service is told by the block of access of the core, there is no window of our own');
    $token = static fn(string $page): string => preg_match('/name="csrf-token" content="([^"]+)"/', $page, $m) ? html_entity_decode($m[1]) : '';
    $users[] = $guest = $person('Гость');
    $users[] = $stranger = $person('Посторонний');
    $phone($guest, '+7 926 910-00-01');
    $own = static fn(int $user): array => array_map('intval', (new Query())->from('{{%cms_deal}}')->where(['cms_user_id' => $user, 'cms_company_id' => null])->select('id')->column());
    $made = static function (string $ref, int $user, string $type = 'api') use ($db, &$leads): int {
        $db->createCommand()->insert('{{%cms_lead}}', ['name' => 'SkeekS AI, доступ', 'description' => 'Заявка от человека №1', 'source_type' => $type, 'source_name' => 'SkeekS AI', 'source_ref' => $ref, 'cms_user_id' => $user, 'created_at' => time(), 'updated_at' => time()]
            + array_intersect_key((array)(new Query())->from('{{%cms_lead}}')->orderBy(['id' => SORT_DESC])->limit(1)->one(), ['cms_site_id' => 1, 'cms_lead_pipeline_id' => 1, 'cms_lead_stage_id' => 1, 'status' => 1]))->execute();
        return $leads[] = (int)$db->lastInsertID;
    };
    $window = '/cmsAiService/admin-ai-unit-account/let-in';
    $lead = $made("skeeks-ai:$guest:" . str_repeat('c', 16), $guest);
    $other = $made('form-1', $guest, 'form');
    [$status, $page] = $get(1, "/cms/admin-cms-lead/view?pk=$lead");
    $ok($status === 200 && str_contains($page, 'Впустить в SkeekS AI') && str_contains($page, 'Не впущен') && !str_contains($get(1, "/cms/admin-cms-lead/view?pk=$other")[1], 'Доступ к SkeekS AI'), 'the deal of a request has the action, another deal has not');
    [$status, $page] = $get(1, "$window?lead=$lead");
    $csrf = $token($page);
    preg_match('/name="AiLetIn\[form_key\]" value="([^"]+)"/', $page, $key);
    $ok($status === 200 && str_contains($page, 'Гость') && str_contains($page, 'value="500000"') && !str_contains($page, 'AiLetIn[person]') && !str_contains($page, 'не подтверждён') && isset($key[1]), 'the window: the person of the request, units and the day of a gift, nobody to choose');
    $ok($get(1, "$window?lead=$other")[0] === 404 && $get(1, "$window?lead=999999999")[0] === 404 && $get(1, "$window?lead=1x")[0] === 404 && $get(1, $window)[0] === 404, 'a deal from elsewhere or none — not found');
    $form = ['form_key' => $key[1], 'units' => '100 000', 'end_date' => date('Y-m-d', time() + 5 * 86400)];
    [, $cardOfKeeper] = $get($keeper, 'view?pk=' . $a);
    $closed = [$get($keeper, "$window?lead=$lead", ['_csrf' => $token($cardOfKeeper), 'AiLetIn' => $form])[0], $get($anna, "$window?lead=$lead", ['_csrf' => 'x', 'AiLetIn' => $form])[0]];
    $ok($closed === [404, 403] && $own($guest) === [], 'an employee who sees neither the deal nor the person, and a client: refused, nothing is made ' . json_encode($closed));
    $post = ['_csrf' => $csrf, 'AiLetIn' => $form + ['person' => $stranger, 'user_id' => $stranger, 'cms_user_id' => $stranger]];
    $answer = json_decode($get(1, "$window?lead=$lead", $post)[1], true);
    $ok(($answer['success'] ?? false) === true && count($own($guest)) === 1 && $own($stranger) === [], 'made for the person of the request, whatever number is sent');
    $deals = array_merge($deals, $own($guest));
    $again = json_decode($get(1, "$window?lead=$lead", $post)[1], true);
    $second = json_decode($get(1, "$window?lead=$lead", ['_csrf' => $csrf, 'AiLetIn' => ['form_key' => 'form:' . bin2hex(random_bytes(16))] + $form])[1], true);
    $ok(($again['success'] ?? false) === true && ($second['success'] ?? null) === false && str_contains(json_encode($second, JSON_UNESCAPED_UNICODE), 'уже есть личная услуга') && count($own($guest)) === 1, 'the same form again changes nothing, another one is refused with words');
    [, $page] = $get(1, "/cms/admin-cms-lead/view?pk=$lead");
    $ok(str_contains($page, 'Есть личная услуга №' . $own($guest)[0]) && !str_contains($page, 'Впустить в SkeekS AI') && str_contains($page, 'Открыть услугу №'), 'the deal says so and offers the service instead of the action');
    // An ordinary employee: the deal is his, the person is his client.
    $users[] = $mine = $person('Клиент ведущего');
    $db->createCommand()->insert('{{%cms_user2manager}}', ['client_id' => $mine, 'worker_id' => $keeper])->execute();
    $lead = $made("skeeks-ai:$mine:" . str_repeat('e', 16), $mine);
    $db->createCommand()->update('{{%cms_lead}}', ['executor_id' => $keeper], ['id' => $lead])->execute();
    $auth->assign($auth->getPermission('cms/admin-lead'), $keeper);
    $auth->invalidateCache();
    [, $page] = $get($keeper, "$window?lead=$lead");
    preg_match('/name="AiLetIn\[form_key\]" value="([^"]+)"/', $page, $key);
    [$status, $body] = $get($keeper, "$window?lead=$lead", ['_csrf' => $token($page), 'AiLetIn' => ['form_key' => $key[1] ?? ''] + $form]);
    $ok((json_decode($body, true)['success'] ?? false) === true && count($own($mine)) === 1, 'an employee who works with services lets in his own client, without a right of its own ' . $status . ' ' . mb_substr(strip_tags($body), 0, 200));
    $deals = array_merge($deals, $own($mine));
    // A contact of a company whose service he was given no access to.
    $companies[] = $third = $company('Карточка В', [$stranger], false);
    $deals[] = $c = $service($third, null, 'SkeekS AI В');
    $lead = $made("skeeks-ai:$stranger:" . str_repeat('d', 16), $stranger);
    [, $page] = $get(1, "/cms/admin-cms-lead/view?pk=$lead");
    $answer = json_decode($get(1, "$window?lead=$lead", ['_csrf' => $csrf, 'AiLetIn' => ['form_key' => 'form:' . bin2hex(random_bytes(16))] + $form])[1], true);
    $ok(str_contains($page, 'доступ к ней не выдан') && !str_contains($page, 'Впустить в SkeekS AI') && ($answer['success'] ?? null) === false && $own($stranger) === [], 'a contact without access: told to give it in the service, no personal one by a direct request either');
    $allow($stranger, $c);
    $ok(str_contains($get(1, "/cms/admin-cms-lead/view?pk=$lead")[1], 'Работает за счёт услуги №' . $c), 'access given: the deal says whose service he works in');
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    $exit = 1;
} finally {
    array_map('unlink', $jars);
    $accounts = $deals ? (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deals])->select('id')->column() : [];
    $users && $db->createCommand()->delete($auth->assignmentTable, ['cms_user_id' => $users])->execute();
    $auth->invalidateCache();
    $db->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    foreach ([[ChatApi::CHAT, ['space_deal_id' => $deals]], [Projects::TABLE, ['space_deal_id' => $deals]], [ClientView::TABLE, ['cms_deal_id' => $deals]], ['{{%cms_client_access}}', ['cms_user_id' => $users]], [Gifts::TABLE, ['user_id' => $users]], ['{{%cms_user_phone}}', ['cms_user_id' => $users]], ['{{%cms_lead}}', ['id' => $leads]], [UnitAccount::ENTRY, ['account_id' => $accounts]], [UnitAccount::ACCOUNT, ['id' => $accounts]], ['{{%cms_deal}}', ['id' => $deals]],
        ['{{%cms_company2user}}', ['cms_company_id' => $companies]], ['{{%cms_company2manager}}', ['cms_company_id' => $companies]], ['{{%cms_company}}', ['id' => $companies]], ['{{%cms_user2manager}}', ['client_id' => $users]], ['{{%cms_user}}', ['id' => $users]]] as [$table, $where]) {
        reset($where) && $db->createCommand()->delete($table, $where)->execute();
    }
    $db->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
}
echo $exit ? "FAILED\n" : "OK: $checks checks\n";
exit($exit);
