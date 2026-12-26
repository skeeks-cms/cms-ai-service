<?php
/**
 * What the person has said is not lost and is not taken for something else (SiteTalkSaid, docs/site-talk.md «Сказанное не теряется»), over HTTP. Each case is of a real talk of 26.12.2026; the
 * model here answers as it did then. Needs the stand of site-talk-http.php with an executor that checks figures of a reply (skeeks-ai-runner, talk.mjs, strangeSentences).
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_TEST_URL=http://crm:8080 STK_FAKE=http://exec:18765 php tests/site-talk-said-http.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteTalk;
use skeeks\cms\ai\service\SiteTalkLooks;
use skeeks\cms\ai\service\SiteTalkSaid;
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

    // ---------- an answer no field takes ----------
    $clean();
    $g = $guest();
    $script(['kind' => 'company', 'set' => ['about.what' => 'Ремонт старых часов', 'content.facts' => ['Чиню механические часы 20 лет']], 'reply' => 'Чтобы звонков было больше, стоит показать, что его ждёт после звонка: как вы смотрите часы и когда он получит их обратно. Как всё проходит у вас сейчас?']);
    $r = $say($g, 'Мастерская по ремонту старых часов в Коломне, чиню механические часы 20 лет');
    $refused = ['set' => ['content.faq' => [['title' => 'Есть ли гарантия?', 'text' => 'Гарантийный срок составляет двенадцать месяцев со дня выдачи']]], 'reply' => 'Записано. Что ещё спрашивают?'];
    $script($refused, $refused);
    $r = $say($g, 'Идея хорошая, добавь. Ещё спрашивают, есть ли гарантия: да, год');
    $text = $last($r)['text'];
    $ok(str_contains((string)$row($r, 'pages.said'), 'есть ли гарантия: да, год') && $row($r, 'content.faq') === null, 'поле не приняло — слова человека записаны как есть', $r['json']['talk']['rows']);
    $ok(!str_contains($text, 'Уточните') && !str_contains($text, 'вопросы.') && str_starts_with($text, 'Это записали вашими словами. ') && mb_strlen($text) > 50, 'запасная фраза — человеческая, без названия поля', $text);
    $ok(str_contains((string)$row($r, 'pages.ideas'), 'что его ждёт после звонка'), 'идея была только в реплике, он сказал «добавь» — она в списке', $r['json']['talk']['rows']);
    $script(['set' => ['content.faq' => [['title' => 'Есть ли гарантия?', 'text' => 'да, год']]], 'reply' => 'Хорошо. А кто к вам приходит?']);
    $r = $say($g, 'Да, год гарантии');
    $ok(str_contains((string)$row($r, 'content.faq'), 'да, год'), 'короткий ответ «да, год» — его слова, вопрос записан', $r['json']['talk']['rows']);
    $script(['set' => [], 'reply' => 'Ясно. А что для них важно?']);
    $before = $row($r, 'pages.ideas');
    $r = $say($g, 'Да, всё верно, приходят с семейными часами');
    $ok($row($r, 'pages.ideas') === $before, '«всё верно» в ответ на вопрос — не согласие с идеей', $r['json']['talk']['rows']);
    $before = (int)CmsLead::find()->max('id');
    $call(['op' => 'send', 'key' => $g['key'], 'name' => 'Олег', 'email' => 'oleg' . random_int(1000, 99999) . '@example.org', 'consent' => $consent]);
    $lead = CmsLead::find()->andWhere(['>', 'id', $before])->one();
    $lead && $leads[] = (int)$lead->id;
    $ok($lead && str_contains($lead->description, 'Сказано дополнительно: ') && str_contains($lead->description, 'есть ли гарантия: да, год'), 'сотрудник видит это в сделке', $lead->description ?? null);
    $brief = SiteBrief::merge(SiteBrief::blank(), ['kind' => 'company', 'set' => [['field' => 'content.facts', 'value' => ['Работаем с 2014 года в Зеленограде'], 'from' => 'said']]])[0];
    $ok(SiteTalkSaid::unsaid($brief, 'Да. Работаем с 2014 года в Зеленограде. А сколько это стоит? Берём только опытные партии') === ['Берём только опытные партии'], 'записанное, «да» и вопрос второй раз не пишутся', SiteTalkSaid::unsaid($brief, 'Да. Работаем с 2014 года в Зеленограде. А сколько это стоит? Берём только опытные партии'));

    // ---------- nothing empty is kept ----------
    foreach (['Да, это верно, всё записывай.', 'Предлагай, что у нас можно показать', 'новый, современный', 'Хорошо, посоветуй сам', 'Да, давай так. Спасибо'] as $empty)
        $ok(SiteTalkSaid::unsaid(SiteBrief::blank(), $empty) === [], 'согласие, просьба к помощнику и общее слово не записываются: ' . $empty, SiteTalkSaid::unsaid(SiteBrief::blank(), $empty));
    $dark = SiteBrief::merge(SiteBrief::blank(), ['kind' => 'company', 'set' => [['field' => 'look.tone', 'value' => 'dark', 'from' => 'said'], ['field' => 'pages.said', 'value' => ['Чтобы читалось легко'], 'from' => 'said']]])[0];
    $ok(SiteTalkSaid::unsaid($dark, 'Да, хочу тёмный, но чтобы читалось легко') === [], 'записанное словами или кодом второй раз не пишется', SiteTalkSaid::unsaid($dark, 'Да, хочу тёмный, но чтобы читалось легко'));

    // ---------- an idea in a few words, once ----------
    $whole = 'Выезд к напольным часам — редкая вещь, их и правда не отнесут; я бы поставил это заметно, рядом с карманными.';
    $again = 'Хорошо, цены из прайса оставляю как есть, а выезд к напольным часам поставлю заметно, рядом с карманными.';
    $ok(SiteTalkSaid::gist($whole) === 'Выезд к напольным часам: заметно, рядом с карманными' && SiteTalkSaid::gist($again) === 'Выезд к напольным часам заметно, рядом с карманными', 'идея — суть, а не реплика целиком', [SiteTalkSaid::gist($whole), SiteTalkSaid::gist($again)]);
    $ok(SiteTalkSaid::gist('Показать первым готовое окно') === 'Показать первым готовое окно' && str_starts_with(SiteTalkSaid::gist('Чтобы звонков было больше, стоит показать, что его ждёт после звонка.'), 'Показать, что его ждёт'), 'короткая идея не тронута, «чтобы…, стоит» убрано', SiteTalkSaid::gist('Чтобы звонков было больше, стоит показать, что его ждёт после звонка.'));
    $clean();
    $g = $guest();
    $script(['set' => ['about.what' => 'Ремонт часов'], 'reply' => $whole . ' Как вам?', 'ideas' => [$whole]]);
    $say($g, 'Ремонт часов с выездом к напольным');
    $script(['agreed' => [1], 'reply' => $again . ' На какой номер звонить?']);
    $say($g, 'Да, нравится');
    $script(['set' => ['pages.ideas' => ['Выезд к напольным часам поставить заметно']], 'reply' => 'Хорошо. А кто к вам приходит?']);
    $r = $say($g, 'Идея хорошая, добавь');
    $all = $seen();
    $ok($row($r, 'pages.ideas') === 'Выезд к напольным часам: заметно, рядом с карманными' && str_contains(json_encode(end($all), JSON_UNESCAPED_UNICODE), 'человек согласился'), 'об одном и том же — одна строка', $r['json']['talk']['rows']);
    $script(['set' => ['pages.ideas' => ['Калькулятор: человек вводит размер стены и видит, сколько нужно панелей']], 'reply' => 'Хорошо.']);
    $script(['reply' => 'Предлагаю калькулятор: человек вводит размер стены и видит, сколько нужно панелей. Как вам?', 'ideas' => ['Калькулятор: человек вводит размер стены и видит, сколько нужно панелей']]);
    $say($g, 'Ещё продаём панели');
    $script(['agreed' => [2], 'set' => ['pages.ideas' => ['Хочу, чтобы человек сам мог прикинуть панель под свою стену']], 'reply' => 'Хорошо.']);
    $r = $say($g, 'Да, давай так. Хочу, чтобы человек сам видел, сколько нужно панелей на стену');
    $ok(substr_count((string)$row($r, 'pages.ideas'), 'панел') === 1, 'своя просьба и идея о том же не идут парой', $r['json']['talk']['rows']);

    // ---------- what a visitor does ----------
    foreach (['Главное, чтобы звонили и приносили часы' => 'Звонить и приносить часы', 'Главное, чтобы инженер прислал нам техзадание' => 'Прислать техзадание', 'хочу, чтобы записывались на приём' => 'Записываться на приём', 'чтобы пришли к нам' => 'Прийти к нам', 'Прислать техзадание' => 'Прислать техзадание', 'Главное — звонок' => 'Звонок'] as $from => $to)
        $ok(SiteTalkSaid::deed($from) === $to, 'главное действие: ' . $from, SiteTalkSaid::deed($from));

    // ---------- a name is a name ----------
    $said = static fn(string ...$m): array => ['messages' => array_map(static fn(string $t, int $i): array => ['role' => $i % 2 ? 'assistant' : 'user', 'text' => $t], $m, array_keys($m))];
    foreach ([['Мастерская по ремонту старых часов', 'Мастерская по ремонту старых часов в Коломне, чиню механические часы'], ['Разработка микроэлектроники в Зеленограде', 'Контрактная разработка плат. Работаем с 2014 года в Зеленограде, занимаемся микроэлектроникой'], ['Кофейня', 'Открываем кофейню у парка']] as [$name, $words])
        $ok(!SiteTalkSaid::name($name, $said($words)), 'описание — не название: ' . $name);
    foreach ([['Зерно', 'Открываем кофейню «Зерно»'], ['Зерно', 'Открываем кофейню Зерно'], ['контур', 'мы называемся контур'], ['Contour', 'Компания Contour, платы'], ['Анна Петрова', 'Анна Петрова, архитектор'], ['Зерно', 'Зерно — кофейня в центре']] as [$name, $words])
        $ok(SiteTalkSaid::name($name, $said($words)), 'название: ' . $words);
    $ok(SiteTalkSaid::name('столярка', $said('Делаем мебель', 'Как вас называть?', 'столярка')) && SiteTalkSaid::name('Гамма', $said('Вот наш прайс')), 'ответ на вопрос о названии и название из документа');
    $clean();
    $g = $guest();
    $script(['set' => ['about.what' => 'Ремонт старых часов', 'about.name' => 'Мастерская по ремонту старых часов'], 'reply' => 'Хорошо. Кто к вам приходит?']);
    $r = $say($g, 'Мастерская по ремонту старых часов в Коломне');
    $ok($row($r, 'about.name') === null && $row($r, 'about.what') !== null && $last($r)['text'] === 'Хорошо. Кто к вам приходит?', 'названия не говорил — поле пустое, разговор не прерван', $r['json']['talk']['rows']);

    // ---------- a wish is not a ban, the same is not written twice ----------
    $clean();
    $g = $guest();
    $script(['set' => ['look.avoid' => 'чтобы читалось легко — без перегруза, тёмный фон не должен мешать чтению', 'pages.ideas' => ['новый, современный', 'чтобы читалось легко', 'калькулятор: сам посчитать панель под стену']], 'reply' => 'Хорошо. Чем вы занимаетесь?']);
    $r = $say($g, 'Хотим новый, современный. Тёмный фон и движение нравятся, но чтобы читалось легко. И калькулятор, чтобы человек мог сам посчитать панель под стену');
    $ok($row($r, 'look.avoid') === null && str_contains((string)$row($r, 'pages.said'), 'итал'), 'пожелание — не в «Чего не хочется»', $r['json']['talk']['rows']);
    $ok($row($r, 'pages.ideas') === 'калькулятор: сам посчитать панель под стену' && substr_count(mb_strtolower((string)$row($r, 'pages.said')), 'читалось легко') === 1, 'в идеях — только то, что будет на сайте; повтора нет', $r['json']['talk']['rows']);
    $script(['set' => ['look.avoid' => 'розовый цвет', 'pages.refused' => ['цены — пока не указывать', 'цены пока не указывать']], 'reply' => 'Хорошо. А кто к вам приходит?']);
    $r = $say($g, 'Только не розовый цвет. Цены пока не указывать, они меняются');
    $ok($row($r, 'look.avoid') === 'розовый цвет' && count(explode("\n", (string)$row($r, 'pages.refused'))) === 1, 'запрет остался запретом, просьба записана один раз', $r['json']['talk']['rows']);

    // ---------- figures and «записано» ----------
    $clean();
    $g = $guest();
    $script(['reply' => 'Хорошо. Сорок восемь слоёв — нет, до шестнадцати. Чем вы отличаетесь от других?'], ['reply' => 'До шестнадцати слоёв — это стоит показать. Чем вы отличаетесь от других?']);
    $r = $say($g, 'Делаем разводку плат до 16 слоёв');
    $all = $seen();
    $ok($last($r)['text'] === 'До шестнадцати слоёв — это стоит показать. Чем вы отличаетесь от других?' && str_contains(json_encode(end($all), JSON_UNESCAPED_UNICODE), 'которых никто не называл: 48'), 'выдуманное число словами — ответ запрошен ещё раз', $last($r));
    $bad = ['reply' => 'Платы до 16 слоёв умеет не каждый. Обычно это занимает 45 дней. Кто к вам приходит?'];
    $script($bad, $bad);
    $r = $say($g, 'И запускаем серию');
    $ok($last($r)['text'] === 'Платы до 16 слоёв умеет не каждый. Кто к вам приходит?', 'и второй раз выдумано — предложение убрано, остальное сказано', $last($r));
    $bad = ['set' => ['pages.refused' => ['цены пока не указывать']], 'reply' => 'Название, адрес и перечень услуг с сайта записано, цены показывать не будем. Каким должен быть новый сайт?'];
    $script($bad, $bad);
    $r = $say($g, 'Да, всё записывай. Цены пока не указывать');
    $ok($last($r)['text'] === 'Каким должен быть новый сайт?' && $row($r, 'pages.refused') === 'цены пока не указывать', 'сказано «записано», а в списке этого нет — человек этого не прочтёт', $last($r));
    $script(['set' => ['contact.address' => 'Тестовая улица, 5'], 'reply' => 'Адрес записан. А когда вы открыты?']);
    $r = $say($g, 'Мы на Тестовая улица, 5');
    $ok(str_starts_with($last($r)['text'], 'Адрес записан.'), 'записано на самом деле — так и сказано', $last($r));

    // ---------- how long a look takes ----------
    foreach (['Сейчас посмотрю сайт, это до получаса. Чем вы занимаетесь?' => 'Сейчас посмотрю сайт. Обычно это меньше минуты. Чем вы занимаетесь?', 'Сейчас посмотрю сайт a.ru, это до получаса, и скажу, что мешает.' => 'Сейчас посмотрю сайт a.ru, и скажу, что мешает. Обычно это меньше минуты.',
        'Открываю сайт, это займёт около двух часов!' => 'Открываю сайт. Обычно это меньше минуты.', 'Приём до получаса, это удобно. Кто приходит?' => 'Приём до получаса, это удобно. Кто приходит?'] as $from => $to)
        $ok(SiteTalkLooks::timed($from, true) === $to, 'срок просмотра говорит программа: ' . $from, SiteTalkLooks::timed($from, true));
    $clean();
    $g = $guest();
    $looks([null]);
    $script(['look' => ['https://example.org'], 'reply' => 'Сейчас посмотрю сайт, это до получаса. Чем вы занимаетесь?']);
    $r = $say($g, 'Нравится сайт https://example.org');
    $ok($last($r)['text'] === 'Сейчас посмотрю сайт. Обычно это меньше минуты. Чем вы занимаетесь?' && count($asked()) === 1, 'и в разговоре тоже', $last($r));

    // ---------- what a look has found ----------
    $clean();
    $g = $guest();
    $view = ['state' => 'done', 'host' => 'example.org', 'seen' => ['tone' => 'light'], 'signs' => ['светлый фон'], 'acts' => [], 'motion' => [], 'facts' => [], 'words' => 'Производство аналитического оборудования', 'usage' => null, 'model' => 'x'];
    $looks([['answer' => ['theme' => 'изводство аналитического оборудования', 'moves' => ['На первом экране крупный товар', 'Разрез прибора с переключателем']]] + $view]);
    $script(['look' => ['https://example.org'], 'reply' => 'Сейчас посмотрю сайт.']);
    $say($g, 'Нравится https://example.org');
    $r = $look($g);
    $ok(!str_contains($last($r)['text'], 'изводство') && str_contains($last($r)['text'], 'на первом экране крупный товар'), 'обрывок слова не показан, а приём на «р» не пропал', $last($r)['text']);

    // ---------- «хватит» ----------
    $clean();
    $g = $guest();
    $script(['set' => ['about.what' => 'Ремонт часов', 'content.facts' => ['Чиню часы 20 лет']], 'reply' => 'Хорошо. На какой номер вам звонить?', 'ask' => ['contact.phone']]);
    $say($g, 'Ремонт часов, чиню часы 20 лет. Хочу спокойный сайт');
    $script(['reply' => 'Хорошо, остановимся. Напишите телефон или почту, и можно нажимать «Создать сайт».', 'ask' => ['contact.phone']]);
    $r = $say($g, 'хватит');
    $ok(str_starts_with($last($r)['text'], 'Хорошо, остановимся.'), 'после «хватит» о связи можно спросить ещё раз', $last($r));
    $bad = ['reply' => 'Сейчас посмотрю сайт и вернусь. Видно, что он хороший, стиль сайта вижу.'];
    $script($bad, $bad);
    $r = $say($g, 'хватит');
    $ok($last($r)['text'] === 'Хорошо, на этом остановимся. Остался только контакт: телефон или почта, чтобы мы могли прислать ссылку на сайт. А потом нажмите «Создать сайт».', 'и своя фраза программы — человеческая', $last($r));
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
