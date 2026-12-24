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
use skeeks\cms\ai\service\ClientInvites;
use skeeks\cms\ai\service\ClientView;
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
    foreach (['ai-client-people', 'ai-client-site-open', 'ai-client-site-close', 'ai-client-view'] as $page) {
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

    // ---------- «Пробный доступ» (step К1-5) ----------
    $section = '/cmsAiService/admin-ai-client-invite/';
    $token = static fn(string $page): string => preg_match('/name="csrf-token" content="([^"]+)"/', $page, $m) ? html_entity_decode($m[1]) : '';
    $users[] = $guest = $person('Пробный');
    $users[] = $stranger = $person('Посторонний');
    $list = static fn(): array => (new Query())->from(ClientInvites::TABLE)->where(['user_id' => $users])->orderBy('id')->all();
    [$status, $page] = $get(1, $section . 'create');
    $csrf = $token($page);
    $ok($status === 200 && $csrf !== '' && str_contains($page, 'AiClientInvite[until_at]') && $get(1, $section . 'index')[0] === 200, 'an administrator: the list and the window');
    [, $own] = $get($keeper, 'view?pk=' . $a);
    $as = ['_csrf' => $token($own), 'AiClientInvite' => ['user_id' => $guest, 'until_at' => '', 'note' => '']];
    $closed = [$get($keeper, $section . 'index')[0], $get($keeper, $section . 'create')[0], $get($keeper, $section . 'create', $as)[0], $get($anna, $section . 'create', $as)[0]];
    $ok(!array_diff($closed, [403, 302, 404]) && $list() === [] && !str_contains($own, 'admin-ai-client-invite'), 'an employee without the right and a client: no section in the menu, no way in by a direct request ' . json_encode($closed));
    $answer = json_decode($get(1, $section . 'create', ['_csrf' => $csrf, 'AiClientInvite' => ['user_id' => $guest, 'until_at' => (string)strtotime('+3 days'), 'note' => '<b>заметка</b>', 'created_by' => $anna, 'removed_at' => 1]])[1], true);
    $ok(($answer['success'] ?? false) === true && count($list()) === 1 && (int)$list()[0]['created_by'] === 1 && $list()[0]['removed_at'] === null && (int)$list()[0]['until_at'] > time() + 2 * 86400, 'the administrator lets a person in');
    [, $page] = $get(1, $section . 'index');
    $ok(str_contains($page, 'Пробный') && str_contains($page, 'Телефон не подтверждён') && str_contains($page, 'Ещё не начинал') && str_contains($page, '&lt;b&gt;заметка') && !str_contains($page, '<b>заметка'), 'the list tells about him; the note is text');
    $answer = json_decode($get(1, $section . 'create', ['_csrf' => $csrf, 'AiClientInvite' => ['user_id' => $guest]])[1], true);
    $ok(($answer['success'] ?? null) === false && str_contains(json_encode($answer, JSON_UNESCAPED_UNICODE), 'уже впущен') && count($list()) === 1, 'the second time — an understandable refusal');
    $id = (int)$list()[0]['id'];
    $ok(!in_array($get($keeper, $section . "update?pk=$id", ['_csrf' => $token($own), 'AiClientInvite' => ['note' => 'x']])[0], [200], true) && !in_array($get($keeper, $section . "delete?pk=$id", ['_csrf' => $token($own)])[0], [200], true) && $list()[0]['note'] !== 'x' && $list()[0]['removed_at'] === null, 'nor can he change or take it back');
    $answer = json_decode($get(1, $section . "update?pk=$id", ['_csrf' => $csrf, 'AiClientInvite' => ['user_id' => $stranger, 'until_at' => '', 'note' => 'дальше']])[1], true);
    $ok(($answer['success'] ?? false) === true && $list()[0]['note'] === 'дальше' && $list()[0]['until_at'] === null && (int)$list()[0]['user_id'] === $guest, 'the term and the note are changed, the person is not');
    $get(1, $section . "delete?pk=$id", ['_csrf' => $csrf]);
    $ok((int)$list()[0]['removed_by'] === 1 && $list()[0]['current'] === null && !str_contains($get(1, $section . 'index')[1], 'дальше'), 'taken back: out of the list');
    $ok(!in_array($get(1, $section . "update?pk=$id", ['_csrf' => $csrf, 'AiClientInvite' => ['note' => 'x']])[0], [200], true) || $list()[0]['note'] === 'дальше', 'the history is not changed');

    // The window from the deal a request has become.
    $made = static function (string $ref, string $type = 'api') use ($db, &$leads, $anna): int {
        $db->createCommand()->insert('{{%cms_lead}}', ['name' => 'SkeekS AI, доступ', 'description' => 'Заявка от человека №' . $anna, 'source_type' => $type, 'source_name' => 'SkeekS AI', 'source_ref' => $ref, 'cms_user_id' => $anna, 'created_at' => time(), 'updated_at' => time()]
            + array_intersect_key((array)(new Query())->from('{{%cms_lead}}')->orderBy(['id' => SORT_DESC])->limit(1)->one(), ['cms_site_id' => 1, 'cms_lead_pipeline_id' => 1, 'cms_lead_stage_id' => 1, 'status' => 1, 'pipeline_id' => 1, 'stage_id' => 1]))->execute();
        return $leads[] = (int)$db->lastInsertID;
    };
    $lead = $made("skeeks-ai:$stranger:" . str_repeat('c', 16));
    $other = $made('form-1', 'form');
    [$status, $page] = $get(1, "/cms/admin-cms-lead/view?pk=$lead");
    $ok($status === 200 && str_contains($page, 'Впустить в SkeekS AI') && str_contains($page, 'Не впущен') && !str_contains($get(1, "/cms/admin-cms-lead/view?pk=$other")[1], 'Впустить в SkeekS AI'), 'the deal of a request has the action, another deal has not');
    [$status, $page] = $get(1, $section . "create?lead=$lead");
    $ok($status === 200 && str_contains($page, 'Посторонний') && !str_contains($page, 'AiClientInvite[user_id]'), 'the window shows the person of the request and offers no other');
    $ok($get(1, $section . "create?lead=$other")[0] === 404 && $get(1, $section . 'create?lead=999999999')[0] === 404 && $get(1, $section . 'create?lead=1x')[0] === 404, 'a deal from elsewhere — not found');
    $auth->assign($auth->getPermission(ClientInvites::PERMISSION), $other2 = $users[2]);
    $auth->invalidateCache();
    $ok(!str_contains($get($other2, $section . "create?lead=$lead")[1], 'Посторонний'), 'the right alone does not open a deal the employee does not see');
    $answer = json_decode($get(1, $section . "create?lead=$lead", ['_csrf' => $csrf, 'AiClientInvite' => ['user_id' => $guest, 'until_at' => '', 'note' => '']])[1], true);
    $ok(($answer['success'] ?? false) === true && (int)$list()[1]['user_id'] === $stranger, 'who is let in comes from the record of the request, whatever number is sent');
    [, $page] = $get(1, "/cms/admin-cms-lead/view?pk=$lead");
    $ok(str_contains($page, 'Впущен без срока') && !str_contains($page, 'Впустить в SkeekS AI'), 'let in already: the deal says so and offers nothing');
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    $exit = 1;
} finally {
    array_map('unlink', $jars);
    $accounts = $deals ? (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deals])->select('id')->column() : [];
    $users && $db->createCommand()->delete($auth->assignmentTable, ['cms_user_id' => $users])->execute();
    $auth->invalidateCache();
    $db->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    foreach ([[ChatApi::CHAT, ['space_deal_id' => $deals]], [Projects::TABLE, ['space_deal_id' => $deals]], [ClientView::TABLE, ['cms_deal_id' => $deals]], [ClientInvites::TABLE, ['user_id' => $users]], ['{{%cms_lead}}', ['id' => $leads]], [UnitAccount::ENTRY, ['account_id' => $accounts]], [UnitAccount::ACCOUNT, ['id' => $accounts]], ['{{%cms_deal}}', ['id' => $deals]],
        ['{{%cms_company2user}}', ['cms_company_id' => $companies]], ['{{%cms_company2manager}}', ['cms_company_id' => $companies]], ['{{%cms_company}}', ['id' => $companies]], ['{{%cms_user}}', ['id' => $users]]] as [$table, $where]) {
        reset($where) && $db->createCommand()->delete($table, $where)->execute();
    }
    $db->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
}
echo $exit ? "FAILED\n" : "OK: $checks checks\n";
exit($exit);
