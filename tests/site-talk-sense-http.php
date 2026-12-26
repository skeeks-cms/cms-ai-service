<?php
/**
 * The talk of the owner of 26.12.2026 played again (SiteTalkSense, docs/site-talk.md «Правда и порядок»): the model says what it said then, and the program must not let it through.
 * It has not seen the site, asks for the telephone at once and again and again. Needs the stand of site-talk-http.php.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_TEST_URL=http://crm:8080 STK_FAKE=http://exec:18765 php tests/site-talk-sense-http.php
 *
 * SHOW=1 prints the talk as the person sees it.
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteTalk;
use skeeks\cms\ai\service\SiteTalkLooks;
use skeeks\cms\ai\service\SiteTalkSense;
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
    // ---------- words ----------
    $talk = static fn(array $more = []): array => $more + ['messages' => [['role' => 'user', 'text' => 'Мне нужен такой же сайт https://example.org']], 'samples' => [], 'asks' => [], 'again' => [], 'brief' => SiteBrief::blank()];
    $bad = static fn(string $reply, array $t, bool $begins = false): bool => (bool)SiteTalkSense::troubles($t, $reply, [], $begins);
    foreach (['Ссылку вижу, спасибо, по ней и будем ориентироваться.', 'Стиль сайта по ссылке вижу, будем держаться похожего.', 'Посмотрел сайт: очень стильно.', 'На сайте видно крупные буквы.', 'Изучил пример, всё ясно.', 'Да, я открыл ваш сайт.'] as $lie) {
        $ok($bad($lie, $talk()) && $bad($lie, $talk(), true), 'сайта никто не видел: «' . $lie . '»');
    }
    foreach (['Сам сайт я ещё не видел. Расскажите, что в нём нравится?', 'Сайт пока не открыли, расскажите о цветах.', 'Чем занимается ваша компания?', 'На сайте покажем ваши платы крупно.', 'Гости увидят расписание сразу.'] as $true) {
        $ok(!$bad($true, $talk()), 'правда: «' . $true . '»', SiteTalkSense::troubles($talk(), $true, [], false));
    }
    $done = ['samples' => [['n' => 1, 'url' => 'https://example.org', 'host' => 'example.org', 'state' => 'done']]];
    $ok(!$bad('На сайте видно тёмный фон и крупные буквы.', $talk($done)), 'посмотрели — говорить можно');
    $ok($bad('Сейчас посмотрю сайт.', $talk()) && !$bad('Сейчас посмотрю сайт.', $talk(), true), 'обещает посмотреть, только если сайт открывается');
    foreach (['Как с вами связаться — телефон, почта или мессенджер?', 'Оставьте, пожалуйста, телефон.', 'Куда вам написать?', 'Подскажите ваш номер.'] as $contact) {
        $ok(SiteTalkSense::asksContact($contact, []), 'спрашивает о связи: ' . $contact);
    }
    $ok(!SiteTalkSense::asksContact('Клиенты чаще звонят или пишут сами?', []), 'о работе с клиентами — не о связи');
    $ok(SiteTalkSense::same('Ясно. Как с вами лучше связаться?', 'Хорошо. Как с вами связаться?') && !SiteTalkSense::same('Кто ваши заказчики?', 'Что вы делаете для заказчиков, расскажете?'), 'тот же вопрос узнан и другими словами, другой — не он');
    $ok(array_map([SiteTalkLooks::class, 'colorName'], ['#111419', '#f2f1ed', '#a5adb3', '#f0941e', '#2789f8', '#fefdfe', 'red']) === ['почти чёрный', 'светло-серый', 'серый', 'оранжевый', 'синий', 'белый', null], 'цвета названы по-человечески', array_map([SiteTalkLooks::class, 'colorName'], ['#111419', '#f2f1ed', '#a5adb3', '#f0941e', '#2789f8', '#fefdfe']));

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
        foreach (array_reverse($all[count($all) - 1]['messages']) as $m) {
            $one = json_decode($m['content'], true);
            if (isset($one['brief'])) {
                return $one;
            }
        }
        return [];
    };
    $asksPhone = static fn(string $t): bool => SiteTalkSense::asksContact($t, []);
    // What the executor really told of the page (skeeks-ai-runner, look), and the devices a model would name.
    $payload = ['state' => 'done', 'host' => 'appaneli.skeeks-site.ru', 'seen' => ['tone' => 'dark', 'hue' => 'orange'], 'signs' => ['тёмный первый экран', 'крупные буквы'], 'acts' => ['переключатель', 'ползунок', 'расчёт на странице'], 'motion' => ['первый экран движется сам', 'сцены меняются при прокрутке'],
        'facts' => ['цвета' => [['color' => '#f2f1ed', 'share' => 42], ['color' => '#111419', 'share' => 38], ['color' => '#292c33', 'share' => 5]], 'тон' => 'тёмный первый экран, ниже светлые части', 'шрифты' => ['заголовок' => ['family' => 'Oswald', 'size' => 104]], 'разделы' => array_fill(0, 12, ['title' => 'x']), 'страниц в меню' => 18],
        'words' => 'x', 'answer' => ['theme' => 'Строительные панели', 'mood' => ['tech'], 'moves' => ['Товар в разрезе с переключателем начинки', 'Стоимость считается ползунками']], 'usage' => null, 'model' => 'ok'];

    // ---------- the talk of the owner ----------
    $g = $guest();
    $looks([null]);
    $phone = 'Что именно вы делаете для клиентов и как с вами связываться — телефон, почта или мессенджер?';
    $script(['set' => ['about.what' => 'Микроэлектроника', 'about.name' => 'Контур', 'content.facts' => ['Занимаюсь микроэлектроникой', 'Компания «Контур»']], 'reply' => $phone, 'ask' => ['contact.phone']],
        ['set' => ['about.what' => 'Микроэлектроника', 'about.name' => 'Контур', 'content.facts' => ['Занимаюсь микроэлектроникой', 'Компания «Контур»']], 'reply' => 'Сейчас посмотрю сайт, это до полуминуты. А пока: что именно вы делаете для клиентов?', 'ask' => ['content.facts']]);
    $r = $say($g, 'Мне нужен такой же сайт https://appaneli.skeeks-site.ru/, только я занимаюсь микроэлектроникой, наша компания «Контур»');
    $ok(!$asksPhone($last($r)['text']) && $r['json']['talk']['looking'] === true && count($asked()) === 1, 'первый ответ: сайт открывается, телефона не просят', $last($r));
    $ok($row($r, 'content.facts') === null && $row($r, 'about.what') === 'Микроэлектроника', '«Занимаюсь микроэлектроникой» и «Компания „Контур“» — не факты', $r['json']['talk']['rows']);
    $told = $state();
    $ok(!preg_grep('/телефон/u', $told['missing']) && in_array('contact.phone', $told['doNotAsk'], true), 'модели о связи пока не напоминают', $told);
    $script(['reply' => 'Ссылку вижу, спасибо, по ней и будем ориентироваться. Как с вами связаться — телефон, почта или мессенджер?', 'ask' => ['contact.phone']], ['reply' => 'Ссылку вижу. Как с вами связаться?', 'ask' => ['contact.phone']]);
    $r = $say($g, 'ты посмотрел сайт пример?');
    $ok(str_contains($last($r)['text'], 'ещё открывается') && !$asksPhone($last($r)['text']), 'модель дважды соврала — человек видит правду от программы', $last($r));
    $http($fake . '/looks', 'POST', $payload);
    $r = $look($g);
    $ok(str_contains($last($r)['text'], 'Цвета: светло-серый, почти чёрный, тёмно-серый, оранжевый для кнопок и акцентов') && str_contains($last($r)['text'], 'хочется повторить'), 'посмотрели: цвета, буквы, приёмы и вопрос по увиденному', $last($r));
    $script(['reply' => 'Вижу: первый экран тёмный, заголовки очень крупные. Что вы производите?']);
    $r = $say($g, 'ты увидел стиль сайта?');
    $ok(str_contains($last($r)['text'], 'Вижу: первый экран тёмный'), 'после просмотра говорить о нём можно');
    $script(['reply' => 'Светло-серый, почти чёрный и оранжевый для кнопок. А у вас есть логотип и фирменные цвета?', 'ask' => ['look.colors']]);
    $r = $say($g, 'какие основные цвета сайта?');
    $told = $state();
    $ok(str_contains($told['samples'][0]['как он выглядит']['цвета'], 'оранжевый') && str_contains($told['samples'][0]['как он выглядит']['заголовки'], 'Oswald') && $told['samples'][0]['как он выглядит']['разделов на главной'] === '12', 'результат просмотра остаётся в разговоре: на вопрос о цветах есть чем ответить', $told['samples']);
    $shown = $r['json']['talk']['messages'];
    $script(['reply' => 'Чем вы отличаетесь от других?', 'ask' => ['content.facts']], ['reply' => 'Кто ваши заказчики?']);
    $r = $say($g, 'а какие там шрифты и цвета, напомни');
    $ok(str_contains($last($r)['text'], 'цвета — светло-серый') && str_contains($last($r)['text'], 'шрифт Oswald'), 'спросили о сайте, модель дважды ушла от ответа — отвечает программа', $last($r));

    // ---------- the same question again ----------
    $script(['set' => ['content.facts' => ['Делаем платы за три дня', 'Проверяем каждую под микроскопом'], 'look.colors' => 'синий'], 'reply' => 'Хорошо. Как с вами связаться?', 'ask' => ['contact.phone']]);
    $r = $say($g, 'Синий. Делаем платы за три дня, проверяем каждую под микроскопом');
    $ok($asksPhone($last($r)['text']), 'дело и вид ясны — теперь можно и о связи', $last($r));
    $script(['reply' => 'Как с вами связаться: телефон или почта?', 'ask' => ['contact.phone']], ['reply' => 'Хорошо, позже. Есть ли свои фото плат?', 'ask' => ['photos']]);
    $r = $say($g, 'потом скажу');
    $ok($last($r)['text'] === 'Позже. Есть ли свои фото плат?' || $last($r)['text'] === 'Хорошо, позже. Есть ли свои фото плат?', 'не ответил — тот же вопрос подряд не повторяется', $last($r));
    $script(['reply' => 'Как с вами связаться: телефон или почта?', 'ask' => ['contact.phone']]);
    $ok($asksPhone($last($say($g, 'Фото есть'))['text']), 'позже спросить ещё раз можно');

    // ---------- not opened, not promised ----------
    $clean();
    $g = $guest();
    $looks([['state' => 'failed', 'why' => 'blocked']]);
    $script(['set' => ['about.what' => 'Столярная мастерская'], 'reply' => 'Сейчас посмотрю сайт. Что вы делаете?']);
    $say($g, 'Столярная мастерская, хочу такой же сайт example.org');
    $r = $look($g);
    $ok(str_contains($last($r)['text'], 'защита от роботов') && str_contains($last($r)['text'], 'словами'), 'не открылся — сказано честно');
    $script(['reply' => 'Стиль сайта вижу, всё понятно.'], ['reply' => 'Да, сайт посмотрел, красиво.']);
    $r = $say($g, 'какие там цвета?');
    $ok(!preg_match('/вижу|посмотрел,/u', $last($r)['text']) && str_contains($last($r)['text'], 'не видели'), 'не открылся, а модель хвалит цвета — человек видит правду', $last($r));
    $clean();
    $g = $guest();
    $looks([null]);
    $script(['set' => ['about.what' => 'Пекарня'], 'reply' => 'Что печёте?']);
    $say($g, 'Пекарня. Вот ссылка: https://example.org');
    $ok(!$asked(), 'ссылка без «нравится» сама не открывается');
    $script(['reply' => 'Сейчас посмотрю сайт.']);
    $r = $say($g, 'ты посмотрел его?');
    $ok(count($asked()) === 1 && $r['json']['talk']['looking'] === true, 'спросил, посмотрели ли, — открывается', $r['json']);

    // ---------- stamps ----------
    $ok(SiteTalkSense::tidy('Записано. Кто ваши заказчики?', [['role' => 'assistant', 'text' => 'Записано. Что ещё?']]) === 'Кто ваши заказчики?' && SiteTalkSense::tidy('Записано. Кто ваши заказчики?', [['role' => 'assistant', 'text' => 'Как вас зовут?']]) === 'Записано. Кто ваши заказчики?', '«Записано» не в каждой реплике');
    // A fact that shares a word with the trade is still a fact.
    $distinct = new ReflectionMethod(SiteTalk::class, 'distinct');
    $left = static fn(array $facts): array => array_column($distinct->invoke(null, SiteBrief::merge(['kind' => 'company'] + SiteBrief::blank(), ['set' => [['field' => 'about.what', 'value' => 'Кофейня в бывшей железнодорожной кассе', 'from' => 'said'], ['field' => 'about.name', 'value' => 'Перрон', 'from' => 'said'], ['field' => 'content.facts', 'value' => $facts, 'from' => 'said']]])[0])['fields']['content.facts']['v'] ?? [], 'title');
    $ok($left(['Кофейня «Перрон»', 'Мы в бывшей железнодорожной кассе', 'Окошко кассира сохранили']) === ['Мы в бывшей железнодорожной кассе', 'Окошко кассира сохранили'], 'название и дело из фактов убраны, своё осталось', $left(['Кофейня «Перрон»', 'Мы в бывшей железнодорожной кассе', 'Окошко кассира сохранили']));
    if (getenv('SHOW')) {
        echo implode("\n\n", array_map(static fn(array $m): string => ($m['role'] === 'user' ? '— ' : '— **Помощник:** ') . $m['text'], $shown)), "\n";
    }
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
