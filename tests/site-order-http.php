<?php
/**
 * «Собрать сайт» of a deal over HTTP, with sites of the package installed (cms-hosting, QuickSiteTarget): five presses at one moment, whose site it is, the cards of the
 * deal and of the site leading to each other, no token of the page. The site is only written down and queued: a stand without a worker makes nothing on any server.
 * What is made is removed.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_TEST_URL=http://crm:8080 php tests/site-order-http.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteOrders;
use skeeks\cms\models\CmsLead;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
$base = getenv('SKEEKS_AI_TEST_URL') ?: 'http://nginx';
$checks = $exit = 0;
$ok = static function (bool $condition, string $what, $more = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ' ' . mb_substr(json_encode($more, JSON_UNESCAPED_UNICODE) ?: '', 0, 900));
    }
    echo 'ok ' . ++$checks . " — $what\n";
};
$jar = tempnam(sys_get_temp_dir(), 'site-order-');
$handle = static function (string $path, ?array $post = null, string $token = '') use ($base, $jar) {
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => $post === null, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_HTTPHEADER => ['Host: localhost:8080', 'Expect:', 'Content-Type: application/json', 'X-CSRF-Token: ' . $token]]
        + ($post !== null ? [CURLOPT_POSTFIELDS => json_encode($post)] : []));
    return $curl;
};
$http = static function (string $path, ?array $post = null, string $token = '') use ($handle): array {
    $curl = $handle($path, $post, $token);
    $body = (string)curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return ['status' => $status, 'body' => $body, 'json' => json_decode($body, true)];
};
$db = Yii::$app->db;
$former = SiteOrders::switched();
$sites = '{{%hosting_vps_site}}';
$before = (int)(new Query())->from($sites)->max('id');
$new = static fn(): array => (new Query())->from($sites)->where(['>', 'id', $before])->all();
$users = $leads = $projects = [];
try {
    Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne(1));
    SiteOrders::turn(true, 1);
    $users[] = $anna = $person('Анна');
    [$brief] = SiteBrief::merge(SiteBrief::blank(), ['kind' => 'venue', 'set' => array_map(static fn(string $f, string $v): array => ['field' => $f, 'value' => $v, 'from' => 'said'], array_keys($set = ['about.what' => 'Кофейня', 'about.name' => 'Зерно <b>' . getmypid(), 'contact.address' => 'Тестовая улица, 5', 'contact.phone' => '8 900 000-00-77', 'contact.hours' => '8:00–20:00']), $set)]);
    $db->createCommand()->insert('{{%cms_lead}}', ['name' => 'SkeekS Сайт: Анна', 'description' => 'Бриф', 'status' => CmsLead::STATUS_NEW, 'source_type' => CmsLead::SOURCE_API, 'source_ref' => 'skeeks-site:' . str_repeat('b', 32) . ':http-' . getmypid(),
        'source_data' => json_encode(['kind' => 'site', 'text' => '', 'brief' => $brief], JSON_UNESCAPED_UNICODE), 'cms_user_id' => $anna, 'cms_site_id' => Yii::$app->skeeks->site->id, 'created_at' => time(), 'updated_at' => time()])->execute();
    $leads[] = $lead = (int)$db->lastInsertID;
    $http('/site?id=1');
    $page = $http('/~sxx/cms/admin-cms-lead/view?pk=' . $lead);
    preg_match('~<meta name="csrf-token" content="([^"]+)"~', $page['body'], $m);
    $token = html_entity_decode($m[1] ?? '', ENT_QUOTES);
    $ok($page['status'] === 200 && str_contains($page['body'], 'Бриф сайта') && str_contains($page['body'], 'data-sx-ai-order="' . $lead . '"') && str_contains($page['body'], 'Тестовая улица, 5') && !str_contains($page['body'], 'Зерно <b>'), 'в карточке сделки бриф и «Собрать сайт», чужой текст — текстом', $page['status']);
    $asked = $http('/ai-panel/projects?op=order&lead=' . $lead);
    $ok($asked['status'] === 200 && preg_match('/^[a-z0-9][a-z0-9-]+$/D', $asked['json']['code']) && $asked['json']['domain'] !== '' && str_contains($asked['json']['owner'], 'Анна'), 'предложены адрес и клиент', $asked);
    $ok($http('/ai-panel/projects?op=order', ['lead' => $lead, 'code' => 'x'])['status'] === 400 && !$new(), 'без токена страницы — отказ');
    $multi = curl_multi_init();
    $curls = [];
    for ($i = 0; $i < 5; $i++) {
        curl_multi_add_handle($multi, $curls[] = $handle('/ai-panel/projects?op=order', ['lead' => $lead, 'code' => $asked['json']['code'] . ($i % 2 ? '-b' : '')], $token));
    }
    do {
        curl_multi_exec($multi, $active);
        $active && curl_multi_select($multi, 0.2);
    } while ($active);
    $answers = array_map(static fn($c): array => [(int)curl_getinfo($c, CURLINFO_RESPONSE_CODE), json_decode((string)curl_multi_getcontent($c), true)], $curls);
    $projects = array_values(array_unique(array_filter(array_map(static fn(array $a) => $a[1]['project'] ?? null, $answers))));
    $chats = array_values(array_unique(array_filter(array_map(static fn(array $a) => $a[1]['chat'] ?? null, $answers))));
    $ok(count($new()) === 1 && count($projects) === 1 && count($chats) === 1 && array_unique(array_column($answers, 0)) === [200], 'пять нажатий сразу: один сайт, один проект, один чат', $answers);
    $site = $new()[0];
    $deal = (new Query())->from('{{%cms_deal}}')->where(['id' => $site['cms_deal_id']])->one();
    $ok($site['kind'] === 'quick' && (int)$deal['cms_user_id'] === $anna && $deal['end_at'] === null && (float)$deal['amount'] === 19990.0, 'сайт сразу записан на клиента; у его услуги цена года и нет срока', $deal);
    $chat = $http('/ai-panel/api?op=history&chat=' . $chats[0]);
    $ok($chat['json']['brief']['ready'] === true && $chat['json']['project']['id'] === $projects[0] && $chat['json']['project']['target']['record'] === (int)$site['id'] && $chat['json']['run'] === null, 'чат с готовым брифом, поручения нет', $chat['json']['project'] ?? $chat['body']);
    $page = $http('/~sxx/cms/admin-cms-lead/view?pk=' . $lead)['body'];
    $ok(str_contains($page, 'data-sx-ai-talk="' . $chats[0] . '"') && str_contains($page, 'data-sx-ai-project="' . $projects[0] . '"') && preg_match('~admin-vps-site/view\?pk=' . $site['id'] . '\b~', $page) && !str_contains($page, 'data-sx-ai-order='), 'из сделки — сайт, проект и чат, кнопки создания больше нет');
    $rows = $http('/ai-panel/projects?op=card&record=quick_site:' . $site['id'])['json']['html'] ?? '';
    $ok(str_contains($rows, 'data-sx-ai-project="' . $projects[0] . '"') && preg_match('~admin-cms-lead/view\?pk=' . $lead . '\b~', $rows), 'из карточки сайта — проект и сделка', $rows);
    $links = array_column($chat['json']['project']['links'], 'url', 'kind');
    $ok(isset($links['cms_lead'], $links['cms_deal']), 'из проекта — сделка и услуга сайта', $links);
    SiteOrders::turn(false, 1);
    $ok($http('/ai-panel/projects?op=order&lead=' . $lead)['status'] === 409, 'выключено — действует со следующего запроса');
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n");
    $exit = 1;
} finally {
    SiteOrders::turn((bool)(int)$former['is_on'], 1);
    foreach ($new() as $site) {
        $db->createCommand()->delete('{{%hosting_quick_site}}', ['hosting_vps_site_id' => $site['id']])->execute();
        $db->createCommand()->delete($sites, ['id' => $site['id']])->execute();
        $db->createCommand()->delete('{{%cms_deal}}', ['id' => $site['cms_deal_id']])->execute();
    }
    $db->createCommand()->delete(SiteOrders::TABLE, ['cms_lead_id' => $leads])->execute();
    foreach ([ChatApi::CHAT => 'ai_project_id', SiteBrief::TABLE => 'ai_project_id', Projects::TABLE => 'id'] as $table => $column) {
        $projects && $db->createCommand()->delete($table, [$column => $projects])->execute();
    }
    $db->createCommand()->delete('{{%cms_lead}}', ['id' => $leads])->execute();
    $db->createCommand()->delete('{{%cms_user}}', ['id' => $users])->execute();
    unlink($jar);
}
echo $exit ? "FAILED after $checks checks\n" : "$checks checks, all passed\n";
exit($exit);
