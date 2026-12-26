<?php
/**
 * The talk that thinks with a guest (SiteTalkIdeas, docs/site-talk.md «Беседа») over HTTP: ideas and the word of the person, what else to speak of, «хватит», a long talk, the deal.
 * Needs the stand of site-talk-http.php.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_TEST_URL=http://crm:8080 STK_FAKE=http://exec:18765 php tests/site-talk-ideas-http.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteTalk;
use skeeks\cms\ai\service\SiteOrders;
use skeeks\cms\ai\service\SiteTalkIdeas;
use skeeks\cms\models\CmsLead;
use skeeks\cms\oauth2\models\CmsOauthClient;

require __DIR__ . '/support/clients.php';
$base = getenv('SKEEKS_AI_TEST_URL') ?: 'http://nginx';
$fake = getenv('STK_FAKE') ?: 'http://exec:18765';
$checks = 0;
$ok = static function (bool $condition, string $what, $more = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ' ' . mb_substr(json_encode($more, JSON_UNESCAPED_UNICODE) ?: '', 0, 1500));
    }
    echo 'ok ' . ++$checks . " — $what\n";
};
$http = static function (string $url, string $method, $body, array $headers = []): array {
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => array_merge(['Expect:', 'Content-Type: application/json'], $headers)] + ($body !== null ? [CURLOPT_POSTFIELDS => json_encode($body)] : []));
    $text = (string)curl_exec($curl);
    return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => $text, 'json' => json_decode($text, true)];
};
$db = Yii::$app->db;
$formerClient = CmsOauthClient::find()->andWhere(['client_id' => ClientSite::SITE_CLIENT_ID])->asArray()->one();
$formerSwitch = SiteTalk::switched();
$exit = 0;
$leads = [];
try {
    $secret = (string)ClientSite::save($formerClient ? null : ['http://localhost:8086/ai/return'], true, ClientSite::SITE_CLIENT_ID);
    $auth = 'Authorization: Basic ' . base64_encode(ClientSite::SITE_CLIENT_ID . ':' . $secret);
    $clean = static function () use ($db): void {
        $db->createCommand()->delete(SiteTalk::TABLE)->execute();
        $db->createCommand()->delete(SiteTalk::DAY)->execute();
    };
    $hex = static fn(): string => bin2hex(random_bytes(16));
    $consent = ['accepted' => true, 'document' => 'https://skeeks-site.ru/~talk-consent', 'version' => '25.12.2026'];
    $call = static fn(array $data): array => $http($base . '/ai-client/site-talk', 'POST', $data, [$auth, 'Host: localhost:8080']);
    $guest = static fn(): array => ['key' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), 'visitor' => $hex(), 'browser' => $hex(), 'consent' => $consent];
    $say = static fn(array $g, string $text): array => $call(['op' => 'say', 'id' => $hex(), 'text' => $text] + $g);
    $look = static fn(array $g): array => $call(['op' => 'look', 'key' => $g['key']]);
    $script = static fn(array ...$a): array => $http($fake . '/script', 'PUT', array_map(static fn(array $one): array => [200, $one + ['kind' => 'company', 'set' => (object)[], 'reply' => 'Ясно.', 'ask' => []]], $a));
    $looks = static fn(array $a): array => $http($fake . '/looks', 'PUT', $a);
    $asked = static fn(): array => $http($fake . '/looks', 'GET', null)['json']['asked'];
    $seen = static fn(): array => $http($fake . '/seen', 'GET', null)['json']['seen'];
    $last = static fn(array $r): array => end($r['json']['talk']['messages']);
    $row = static fn(array $r, string $field): ?string => array_column($r['json']['talk']['rows'] ?? [], 'value', 'field')[$field] ?? null;
    $day = static fn(): array => SiteTalk::days(1)[0] ?? [];
    SiteTalk::turn(true, 1);
    $clean();
    $state = static function () use ($seen): array {
        $all = $seen();
        $messages = $all[count($all) - 1]['messages'];
        // A reminder of the program may be the last one.
        foreach (array_reverse($messages) as $m) {
            $one = json_decode($m['content'], true);
            if (isset($one['brief'])) {
                return $one;
            }
        }
        return [];
    };
    $value = static function (array $r, string $field) use ($row): array {
        $v = $row($r, $field);
        return $v === null ? [] : explode("\n", $v);
    };

    // ---------- «хватит» ----------
    foreach (['Хватит', 'решайте сами', 'Всё, достаточно!', 'Решайте сами, спасибо', 'отправляем', 'больше нечего добавить'] as $stop) {
        $ok(SiteTalkIdeas::stopped($stop), 'закончил: ' . $stop);
    }
    foreach (['Хватит одного телефона', 'Решайте сами, какой цвет, а я расскажу о работе', 'Всё делаем сами', 'Достаточно позвонить', 'да'] as $on) {
        $ok(!SiteTalkIdeas::stopped($on), 'не закончил: ' . $on);
    }

    // ---------- an idea is his only when he has agreed ----------
    $g = $guest();
    $idea = 'Показать первым окно утром рассохшимся, а вечером готовым';
    $script(['set' => ['about.what' => 'Реставрируем деревянные окна', 'content.facts' => ['Чиним за день, раму не увозим']], 'reply' => 'Раму не увозят и чинят за день. Я бы показал первым окно утром рассохшимся, а вечером готовым. Как вам?', 'ideas' => [$idea, 'Сделать калькулятор стоимости'], 'topic' => 'own']);
    $r = $say($g, 'Реставрируем деревянные окна, чиним за день и раму не увозим');
    $ok(!$value($r, 'pages.ideas') && !str_contains($r['body'], 'калькулятор'), 'идея предложена, в списке её ещё нет');
    $script(['set' => ['content.facts' => ['Работаем вдвоём с братом']], 'reply' => 'Хорошо. А кто к вам обращается?', 'topic' => 'who']);
    $r = $say($g, 'Работаем мы вдвоём с братом');
    $told = $state();
    $ok(count($told['ideas']) === 1 && $told['ideas'][0]['idea'] === $idea && str_contains($told['ideas'][0]['ответ человека'], 'ответа ещё не было') && !isset($told['topics']['own']), 'модели сказано, что предложено и о чём уже спрошено; идеи, которой не было в реплике, нет', $told);
    $script(['agreed' => [1], 'reply' => 'Взяли эту сцену.'], ['reply' => 'Ясно.']);
    $r = $say($g, 'Звонят хозяева квартир');
    $ok(!$value($r, 'pages.ideas') && $last($r)['text'] === 'Ясно.', 'модель решила, что он согласен, а он говорил о другом: не записано, ответ исправлен', $r['json']);
    $script(['agreed' => [1], 'reply' => 'Хорошо, с этого и начнём.']);
    $r = $say($g, 'Да, про окно утром и вечером нравится');
    $ok($value($r, 'pages.ideas') === [$idea], 'согласился — идея в списке', $r['json']['talk']['rows']);
    $script(['refused' => [1], 'reply' => 'Хорошо, убираем.']);
    $r = $say($g, 'Хотя нет, это не надо, передумал');
    $ok(!$value($r, 'pages.ideas') && $value($r, 'pages.refused') === [$idea], 'передумал — идея среди того, чего он не хочет', $r['json']['talk']['rows']);
    $script(['reply' => 'Предлагаю показать цену 15 000 ₽ за окно крупно. Как вам?', 'ideas' => ['Показать цену 15 000 ₽ за окно крупно']], ['reply' => 'Хорошо.']);
    $ok(!str_contains($say($g, 'Что ещё?')['body'], '15 000'), 'идея с числом, которого он не называл, не предложена');
    $script(['set' => ['pages.ideas' => ['Калькулятор и личный кабинет'], 'pages.refused' => ['никаких всплывающих окон']], 'reply' => 'Ясно.'], ['set' => ['pages.refused' => ['никаких всплывающих окон']], 'reply' => 'Ясно, без них.']);
    $r = $say($g, 'И никаких всплывающих окон на сайте');
    $ok(!$value($r, 'pages.ideas') && in_array('никаких всплывающих окон', $value($r, 'pages.refused'), true), 'своё пожелание записано его словами, чужое — нет', $r['json']['talk']['rows']);
    $script(['set' => ['content.faq' => [['title' => 'Можно ли сохранить старые стёкла?', 'text' => 'Стёкла сохраняем, меняем только треснувшие'], ['title' => 'Есть ли гарантия?', 'text' => 'Да, гарантия на все работы']]], 'reply' => 'Записано.']);
    $r = $say($g, 'Чаще всего спрашивают про стёкла. Стёкла сохраняем, меняем только треснувшие');
    $ok(str_contains((string)$row($r, 'content.faq'), 'старые стёкла') && str_contains((string)$row($r, 'content.faq'), 'меняем только треснувшие') && !str_contains((string)$row($r, 'content.faq'), 'гарантия'), 'частый вопрос с его ответом есть, ответа, которого он не давал, нет', $r['json']['talk']['rows']);

    // ---------- the necessary is there, the talk goes on ----------
    $script(['set' => ['contact.phone' => '[телефон 1]'], 'reply' => 'Записано. Уже можно отправить, но чем больше расскажете, тем лучше. Какой случай запомнился?', 'topic' => 'story']);
    $r = $say($g, 'Телефон 8 900 000-00-03');
    $ok($r['json']['talk']['ready'] === true && $r['json']['talk']['finish'] === false, 'нужное собрано, беседу не закрыли');
    $script(['set' => ['content.facts' => ['Чинили окно в доме 1903 года']], 'reply' => 'Ясно.']);
    $say($g, 'Чинили окно в доме 1903 года');
    $told = $state();
    $ok(str_contains($told['next'], 'уже сказано') && isset($told['topics']['process']) && !isset($told['topics']['story']) && !isset($told['topics']['asked']), 'об отправке не повторяют; темы — только те, о которых не говорили', $told);
    $script(['reply' => 'А как проходит работа?', 'decide' => false], ['reply' => 'Получится сайт об окнах, которые чинят за день. Отправьте, и мы соберём.']);
    $r = $say($g, 'Хватит');
    $told = $state();
    $ok($r['json']['talk']['finish'] === true && !str_contains($last($r)['text'], '?') && !isset($told['topics']), '«Хватит»: новых вопросов нет, пора отправлять', [$last($r), $told]);

    // ---------- the deal ----------
    $before = (int)CmsLead::find()->max('id');
    $call(['op' => 'send', 'key' => $g['key'], 'name' => 'Олег', 'email' => 'oleg' . random_int(1000, 99999) . '@example.org', 'consent' => $consent]);
    $lead = CmsLead::find()->andWhere(['>', 'id', $before])->one();
    $lead && $leads[] = (int)$lead->id;
    $data = is_array($lead->source_data) ? $lead->source_data : json_decode((string)$lead->source_data, true);
    $ok(str_contains($lead->description, 'Не нужно на сайте') && str_contains($lead->description, 'Работаем мы вдвоём с братом') && !str_contains($lead->description, 'Как вам?') && !preg_match('/^Хватит$/mu', $lead->description) && str_contains($data['text'], 'в доме 1903 года') && !str_contains($data['text'], '[телефон'), 'в сделке — чего он не хочет и его рассказ, без реплик помощника и коротких ответов', $lead->description);
    $brief = SiteOrders::brief($lead);
    $ok(isset($brief['fields']['pages.refused'], $brief['fields']['content.faq']) && SiteBrief::forModel($brief)['fields']['pages.refused']['from'] === 'said' && !array_filter(SiteBrief::scenes($brief), static fn(array $s): bool => $s['fact'] === $idea), 'сборке сотрудника всё это видно, идея не выдаётся за факт');

    // ---------- a long talk ----------
    $clean();
    $g = $guest();
    $script(['set' => ['about.what' => 'Реставрируем окна', 'content.facts' => ['Дед делал эти рамы']], 'reply' => 'Ясно.']);
    $say($g, 'НАЧАЛО. Реставрируем окна. Дед делал эти рамы');
    foreach (range(1, 21) as $i) {
        $story = str_repeat('Длинная история о работе с деревом. ', 40);
        $script(['set' => ['content.facts' => [['title' => "Рассказ $i о работе", 'text' => $story . $i]]], 'reply' => 'Ясно. Что ещё важно?']);
        $r = $say($g, "Рассказ $i. " . str_repeat('Длинная история о работе с деревом. ', 50));
    }
    $all = $seen();
    $messages = $all[count($all) - 1]['messages'];
    $size = array_sum(array_map(static fn(array $m): int => mb_strlen($m['content']), array_slice($messages, 1)));
    $first = json_decode($messages[1]['content'], true);
    $ok($r['json']['talk']['left'] === 38 && !isset($r['json']['talk']['form']) && str_contains(implode(' ', (array)($first['earlier'] ?? [])), 'НАЧАЛО') && $size < 90000 && in_array('Дед делал эти рамы', array_column($state()['brief']['content.facts'] ?? [], 'title') ?: ($state()['brief']['content.facts'] ?? []), true), 'длинный разговор: начало — кратко и в брифе, а не потеряно', [$size, $first, $state()['brief']]);
    $prefix = json_encode(array_slice($messages, 0, 3));
    $script(['reply' => 'Ясно.']);
    $say($g, 'И ещё пара слов о дереве');
    $all = $seen();
    $ok(json_encode(array_slice($all[count($all) - 1]['messages'], 0, 3)) === $prefix, 'краткое начало меняется ступенями: память поставщика не сбивается каждый раз');
    $r = $say($g, str_repeat('Ещё о дереве. ', 140));
    $r = $say($g, str_repeat('Ещё о дереве. ', 140));
    $ok(($r['json']['talk']['form']['reason'] ?? null) === 'length', 'сорок тысяч знаков — конец разговора, слова остались у человека');
    $before = (int)CmsLead::find()->max('id');
    $r = $call(['op' => 'send', 'key' => $g['key'], 'name' => 'Олег', 'email' => 'oleg' . random_int(1000, 99999) . '@example.org', 'consent' => $consent]);
    $lead = CmsLead::find()->andWhere(['>', 'id', $before])->one();
    $lead && $leads[] = (int)$lead->id;
    $ok($r['json'] === ['accepted' => true] && $lead && strlen((string)$lead->description) < 65000 && str_contains($lead->description, 'не вошло'), 'сделка из самого длинного разговора создана и влезла', [$r, $lead ? strlen((string)$lead->description) : null]);

    // The lists themselves too long for a deal.
    $long = SiteBrief::merge(['kind' => 'company'] + SiteBrief::blank(), ['set' => [['field' => 'about.what', 'value' => 'Окна', 'from' => 'said'], ['field' => 'content.facts', 'value' => array_map(static fn(int $i): array => ['title' => 'Факт ' . $i . ' ' . str_repeat('о', 150), 'text' => str_repeat('дерево ', 200)], range(1, 60)), 'from' => 'said']]])[0];
    $fitted = (new ReflectionMethod(\skeeks\cms\ai\service\SiteRequests::class, 'fitted'))->invoke(null, ['rows' => array_values(array_filter(SiteBrief::card($long), static fn(array $r): bool => $r['value'] !== null)), 'missing' => [], 'text' => str_repeat('слово ', 3000), 'data' => $long, 'consent' => null]);
    $ok(strlen(json_encode($fitted['data'], JSON_UNESCAPED_UNICODE)) + strlen(json_encode($fitted['text'], JSON_UNESCAPED_UNICODE)) < 62000 && count($fitted['data']['fields']['content.facts']['v']) === 60, 'длинные списки ужаты, ни один факт не выпал');
    echo "OK: $checks checks\n";
} catch (\Throwable $e) {
    echo $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n";
    $exit = 1;
} finally {
    foreach ($leads as $id) {
        CmsLead::findOne($id)?->delete();
    }
    isset($clean) && $clean();
    $db->createCommand()->update(SiteTalk::SWITCH, array_intersect_key($formerSwitch, array_flip(['is_on', 'updated_by', 'updated_at', 'failures', 'pause_until', 'pause_reason'])), ['id' => 1])->execute();
    if ($formerClient) {
        $db->createCommand()->update(CmsOauthClient::tableName(), ['secret_hash' => $formerClient['secret_hash']], ['client_id' => ClientSite::SITE_CLIENT_ID])->execute();
    }
}
exit($exit);
