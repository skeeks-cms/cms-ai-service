<?php
/**
 * How strong a site is made (SiteLevel), in process on the local stand: what an employee may choose, what the executor and the run get, the guess, the pause between passes; a client has none of it.
 * One transaction, rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/site-level-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\Approval;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientModels;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\Reverts;
use skeeks\cms\ai\service\RunActions;
use skeeks\cms\ai\service\RunUnits;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteLevel;
use skeeks\cms\ai\service\SitePasses;
use skeeks\cms\ai\service\EngineLimits;
use skeeks\cms\ai\service\ModelCatalog;
use skeeks\cms\ai\service\SiteKinds;
use skeeks\cms\ai\service\SiteLook;
use skeeks\cms\ai\service\Workspace;
use yii\db\Query;

require __DIR__ . '/support/approval-bench.php';
try {
    $people = array_map('intval', (new Query())->from('{{%cms_user}}')->where(['is_active' => 1])->andWhere(['>', 'id', 1])->select('id')->orderBy('id')->limit(2)->column());
    [$olga, $petr] = $people;
    foreach ($people as $id) {
        foreach ([AiAccess::PERMISSION, AiAccess::enginePermission('codex')] as $name) {
            $auth->getAssignment($name, $id) || $auth->assign($auth->getPermission($name), $id);
        }
    }
    $auth->invalidateCache();
    foreach (range(1, 15) as $i) {
        TestSiteTarget::$sites[$i] = ['code' => "s$i", 'name' => "Сайт $i", 'url' => "https://s$i.example", 'address' => "https://s$i.sites.example", 'users' => [1, $olga]];
    }
    TestSiteTarget::$judge = static fn(array $a, array $c): array => ['decision' => ($a['args']['publish'] ?? null) === false ? 'ask' : 'do', 'title' => 'Раздел', 'object' => 'tree'];
    $next = 0;
    /** A chat of a new project with a site of its own, and its run going. */
    $begin = static function (string $message, array $more = []) use (&$next, $send, $run, $execute, $bridge): array {
        $project = Projects::create(['name' => 'Проект ' . ++$next, 'target' => "quick_site:$next", 'members' => $more['members'] ?? []])['id'];
        $id = $send(['project' => $project, 'message' => $message] + array_diff_key($more, ['members' => 1]));
        $execute($id);
        return [$project, (int)$run($id)['chat_id'], $id, $bridge('agentStart', $id, ['brief' => 1])];
    };
    $said = static fn(array $fields): array => array_map(static fn($f, $v) => ['field' => $f, 'value' => $v, 'from' => 'said'], array_keys($fields), $fields);
    $tell = static fn(int $id, array $change): array => $bridge('agentBrief', $id, $change);
    $needs = static fn(array $b): array => array_map(static fn($m) => $m['fields'][0], $b['brief']['missing']);
    $rows = static fn(int $chat): array => array_column(ChatApi::chat($chat)['brief']['rows'], null, 'title');
    $again = static function (int $chat, string $message, array $more = []) use ($send, $execute, $bridge): int {
        $id = $send(['chatId' => $chat, 'message' => $message] + $more);
        $execute($id);
        $bridge('agentStart', $id, ['brief' => 1]);
        return $id;
    };

    Yii::$app->params['cmsAi']['models'] = ['m-strong' => ['title' => 'Astra', 'engine' => 'codex', 'input' => 8, 'cached' => 0.4, 'output' => 40, 'efforts' => ['low', 'high']], 'm-free' => ['title' => 'Без цены', 'engine' => 'codex']];
    $conf = &Yii::$app->params['cmsAi']['sitePasses'];
    $conf = true;
    [$p, $chat, $id] = $begin('Кофейня', ['approval' => 'auto']);
    $tell($id, ['pictures' => 1, 'kind' => 'venue', 'set' => $said(['about.what' => 'кофейня', 'contact.phone' => '84951112233', 'contact.address' => 'Липовая, 7', 'contact.hours' => 'с 8 до 22', 'pages.said' => ['Хочу, чтобы было по-новому']])]);
    $bridge('agentFinish', $id, ['text' => 'Собрал бриф']);
    $card = static function () use (&$chat): array { return SiteBrief::view(ChatApi::find($chat)); };
    $choose = static function (array $level) use (&$chat, $card): array { return SiteBrief::save($chat, $card()['revision'], 'level', $level)['brief']['level']; };
    $brief = static fn(): array => SiteBrief::get($p);

    // ---------- the card ----------
    $l = $card()['level'];
    $ok($l['level'] === 'strong' && array_column($l['levels'], 'title') === ['Быстро', 'Сильный', 'Максимум'] && $l['engine'] === null && $l['defaults'] === ['rounds' => 2, 'minutes' => 90], 'strong by default, on the model of the chat');
    $ok(array_column($l['models'], 'model') === ['m-strong', 'm-free'] && $l['models'][0]['efforts'] === ['low', 'high'], 'models of his own to choose from: ' . json_encode($l['models'], JSON_UNESCAPED_UNICODE));
    $l = $choose(['level' => 'max', 'engine' => 'codex', 'model' => 'm-strong', 'effort' => 'high', 'rounds' => 3, 'pictures' => 20, 'minutes' => '100', 'watch' => true, 'odd' => 'x']);
    $ok([$l['level'], $l['model'], $l['effort'], $l['rounds'], $l['pictures'], $l['minutes'], $l['watch']] === ['max', 'm-strong', 'high', 3, 20, 100, true] && !isset($l['odd']) && $brief()['level']['rounds'] === 3, 'the choice is kept with the brief, an unknown word is dropped');
    foreach ([['level' => 'huge'], ['level' => 'max', 'engine' => 'claude'], ['level' => 'max', 'engine' => 'codex', 'model' => 'net'], ['level' => 'max', 'engine' => 'codex', 'model' => 'm-strong', 'effort' => 'max'], ['level' => 'max', 'rounds' => 9], ['level' => 'max', 'rounds' => 1.5], ['level' => 'max', 'minutes' => 10], 'max'] as $bad) {
        $ok($code(fn() => SiteBrief::save($chat, $card()['revision'], 'level', $bad)) === 400 && $brief()['level']['rounds'] === 3, 'not taken: ' . json_encode($bad) . ' — ' . $text);
    }
    $ok($code(fn() => SiteBrief::save($chat, 1, 'level', ['level' => 'quick'])) === 409, 'a card that is out of date changes nothing');

    // ---------- the guess ----------
    $guess = static fn(array $more, string $model = 'm-strong'): string => SiteLevel::guess($more + ['level' => 'strong', 'rounds' => null, 'pictures' => null, 'minutes' => null], 'codex', $model);
    preg_match('/Примерно (\d+)–(\d+) минут[аы]?, ([\d,]+)–([\d,]+) млн/u', $strong = $guess([]), $s);
    preg_match('/Примерно (\d+)–(\d+) минут[аы]?, ([\d,]+)–([\d,]+) млн/u', $quick = $guess(['level' => 'quick']), $q);
    preg_match('/Примерно (\d+)–(\d+) минут[аы]?, ([\d,]+)–([\d,]+) млн/u', $max = $guess(['level' => 'max']), $m);
    $f = static fn(string $v): float => (float)str_replace(',', '.', $v);
    $ok($f($q[4]) < $f($s[3]) && $f($s[4]) < $f($m[4]) && $f($s[3]) > 5.5 && $f($s[3]) < 6.6 && $f($s[4]) > 13 && $f($s[4]) < 17 && $f($q[4]) < 4.5 && $s[1] === '18' && $s[2] === '54', "what the trials and the first whole build (18 minutes, 6.24 million, one round) took, by the price of the model: $quick $strong $max");
    $ok($guess(['rounds' => 0]) !== $strong && str_contains($guess(['minutes' => 40]), '–40 минут') && str_contains($guess([], 'm-free'), 'не задана цена'), 'his own number of rounds and minutes; a model without a price is told so');
    $ok(str_contains($strong, 'пока неизвестно'), 'no figures of the limit — said so');
    $db->createCommand()->delete(EngineLimits::TABLE, ['engine' => 'codex'])->execute();
    $limit = static function (float $used) use ($db): void { $db->createCommand()->delete(EngineLimits::TABLE, ['engine' => 'codex'])->execute(); $db->createCommand()->insert(EngineLimits::TABLE, ['engine' => 'codex', 'model' => '', 'period' => 300, 'used_percent' => $used, 'resets_at' => time() + 9000, 'received_at' => time()])->execute(); };
    $limit(55);
    $db->createCommand()->update(ChatApi::RUN, ['finished_at' => time() - 60000], ['engine' => 'codex'])->execute();
    $db->createCommand()->update(ChatApi::RUN, ['finished_at' => time() - 600, 'units' => 9350000], ['id' => $id])->execute();
    [$whole, $used] = SiteLevel::window('codex');
    $ok(abs($whole - 17000000) < 1 && $used === 55.0 && preg_match('/(\d+)–(\d+) % пятичасового лимита \(свободно 45 %\)\. Лимита может не хватить/u', $guess([]), $w) && $w[1] > 30 && $w[2] < 100, 'the share by our own runs in this very period: ' . $guess([]));
    $limit(4);
    $ok(SiteLevel::window('codex') === null, 'a period hardly begun says nothing');
    Yii::$app->params['cmsAi']['engineLimits']['fiveHourUnits'] = ['codex' => 17000000];
    $ok(SiteLevel::window('codex') === [17000000.0, 4.0], 'then the figure of the settings, if there is one');
    unset(Yii::$app->params['cmsAi']['engineLimits']['fiveHourUnits']);

    // ---------- the run ----------
    $press = static function () use (&$chat, $card, $execute, $bridge): array { $r = SiteBrief::build($chat, $card()['revision'], false); $execute((int)$r['id']); return [(int)$r['id'], $bridge('agentStart', (int)$r['id'], ['brief' => 2, 'passes' => 1])]; };
    [$id, $start] = $press();
    $r = ChatApi::findRun($id);
    $ok([$r['engine'], $r['model'], $r['effort']] === ['codex', 'm-strong', 'high'] && (int)$r['time_limit'] === 6000 && $row($chat)['model'] === null, 'the build runs on the chosen model for as long as he said; the choice of the chat is his as before');
    $ok(array_diff_key($start['brief']['passes'], ['on' => 1, 'parallel' => 1]) === ['rounds' => 3, 'light' => true, 'watch' => true, 'pictures' => 20] && $start['brief']['unbounded'] === true, 'the executor gets the level: ' . json_encode($start['brief']['passes']));
    $ok($start['brief']['fields']['pages.said']['value'] === ['Хочу, чтобы было по-новому'] && $start['brief']['fields']['pages.said']['from'] === 'said', 'what he has said besides goes to the build');
    $art = ['drawn' => true, 'technique' => "линогравюра  в два\nоттиска", 'texture' => 'зерно бумаги', 'light' => 'утренний свет', 'palette' => 'уголь и рожь', 'like' => 'старые вывески', 'avoid' => 'гладкие заливки', 'why' => 'хлеб пекут руками', 'odd' => 'x'];
    $kept = $bridge('agentBrief', $id, ['art' => $art, 'pictures' => 1])['brief']['art'] ?? null;
    $ok($kept !== null && $kept['technique'] === 'линогравюра в два оттиска' && !isset($kept['odd']) && ($bridge('agentBrief', $id, [])['brief']['art'] ?? null) === $kept && $bridge('agentBrief', $id, ['art' => ['technique' => 'x'], 'pictures' => 1])['brief']['art'] === $kept, 'the hand of the pictures is kept with the brief, half of it changes nothing: ' . json_encode($kept, JSON_UNESCAPED_UNICODE));
    $events = array_column(ChatApi::chat($chat)['events'], 'text');
    $ok(in_array('Сборка: Максимум (кругов до 3, картинок до 20, с показом заходов) · Astra', $events, true), 'and the progress says it: ' . implode(' | ', $events));
    $ok(!isset($card()['level']['guess']) || $card()['working'], 'the card knows that it is going');
    $tell($id, ['pictures' => 1, 'build' => true]);
    $tell($id, ['paused' => 'sections']);
    $bridge('agentFinish', $id, ['text' => 'Первый экран готов', 'usage' => ['input' => 1000, 'cached' => 0, 'output' => 10, 'calls' => 1, 'tools' => 1, 'model' => 'm-strong']]);
    $state = ChatApi::chat($chat);
    $ok($card()['paused'] === true && str_starts_with(((array)$state['runStats'])[(int)$r['message_id']]['level'], 'Максимум'), 'shown and waiting; «Расход» says how strong it was');
    [$id2, $start] = $press();
    $ok($id2 !== $id && isset($start['brief']['passes']) && !isset($card()['paused']), '«Дальше» is the same button');
    $tell($id2, ['paused' => null]);
    $ok(!isset($card()['polishing']) && $code(fn() => SiteBrief::save($chat, 0, 'enough', true)) === 409, 'nothing to stop before the site is ready');
    $tell($id2, ['made' => true]);
    // «Хватит» and what every round has taken.
    $ok($card()['polishing'] === true && empty($bridge('agentHeartbeat', $id2, ['acceptsNotes' => true])['enough']), 'ready and being polished: he may say that it is enough');
    $bridge('agentEvent', $id2, ['text' => 'Круг 1 готов', 'type' => 'step', 'usage' => ['input' => 1000000, 'cached' => 500000, 'output' => 50000, 'images' => 1, 'model' => 'm-strong']]);
    $bridge('agentEvent', $id2, ['text' => 'Круг без расхода', 'type' => 'step']);
    $events = array_column(ChatApi::chat($chat)['events'], 'text');
    $ok(in_array('Круг 1 готов. Потрачено: 6,3 млн юнитов', $events, true) && in_array('Круг без расхода', $events, true), 'the progress says what is spent so far: ' . implode(' | ', array_slice($events, -2)));
    SiteBrief::save($chat, 0, 'enough', true);
    $ok(!isset($card()['polishing']) && $bridge('agentHeartbeat', $id2, ['acceptsNotes' => true])['enough'] === true && $bridge('agentEvent', $id2, ['text' => 'x'])['enough'] === true, 'once, and the executor hears it with any word of its own');
    $tell($id2, ['paused' => 'review']);
    $bridge('agentFinish', $id2, ['text' => 'Сайт готов']);
    $ok($card()['state'] === 'made' && $card()['paused'] === true && isset($card()['level']), 'a site already made may wait for its polish');
    [$id3, $start] = $press();
    $ok(empty($bridge('agentHeartbeat', $id3, ['acceptsNotes' => true])['enough']), 'the next run begins anew');
    $ok(isset($start['brief']['passes']) && (int)ChatApi::findRun($id3)['time_limit'] === 6000 && $start['brief']['first'] === false, 'and goes on with all its time');
    $tell($id3, ['paused' => null]);
    $bridge('agentFinish', $id3, ['text' => 'Готово']);
    $ok(!isset($card()['paused'], $card()['level']), 'then there is nothing to choose any more');

    // Dear calls count at their own price in the progress too.
    Yii::$app->params['cmsAi']['models']['m-strong']['long'] = ['from' => 272000, 'input' => 16, 'cached' => 0.8, 'output' => 60];
    $use = ['input' => 1000000, 'cached' => 0, 'output' => 0, 'model' => 'm-strong'];
    $spent = static fn(array $more = []): ?string => SiteLevel::spent(ChatApi::findRun($id3), $more + $use);
    $ok($spent() === '8 млн юнитов' && $spent(['long' => ['from' => 272000, 'calls' => 2, 'input' => 500000, 'cached' => 0, 'output' => 0]]) === '12 млн юнитов', 'a call above the bound costs twice: ' . $spent() . ', ' . $spent(['long' => ['from' => 272000, 'calls' => 2, 'input' => 500000, 'cached' => 0, 'output' => 0]]));
    unset(Yii::$app->params['cmsAi']['models']['m-strong']['long']);

    // ---------- «собери» in the chat ----------
    Yii::$app->params['cmsAi']['models']['m-weak'] = ['title' => 'Terra', 'engine' => 'codex', 'input' => 2, 'cached' => 0.1, 'output' => 10, 'efforts' => ['low', 'high']];
    $of = static fn(string $model, string $effort, array $level): array => SiteLevel::chat(['engine' => 'codex', 'model' => $model, 'effort' => $effort], ['level' => $level + ['level' => 'strong']]);
    $astra = ['engine' => 'codex', 'model' => 'm-strong', 'effort' => 'high'];
    $ok($of('m-weak', 'high', $astra) === ['title' => 'Сильный · Terra', 'offer' => 'Сильный · Astra'], 'the card has a stronger model than the chat: ' . json_encode($of('m-weak', 'high', $astra), JSON_UNESCAPED_UNICODE));
    $ok($of('m-strong', 'high', $astra)['offer'] === null && $of('m-strong', 'high', ['model' => 'm-weak'] + $astra)['offer'] === null && $of('m-weak', 'high', [])['offer'] === null, 'the same, a weaker one, or none chosen: nothing to offer');
    $ok($of('m-strong', 'low', $astra)['offer'] !== null, 'the same model thinking harder is stronger');
    $ok($of('m-weak', 'high', ['model' => 'm-free'] + $astra)['offer'] !== null, 'without a price they cannot be compared: his own choice is offered');

    // ---------- «Стиль картинок» ----------
    $made = Yii::$app->params['cmsAi']['sitePasses'] ?? null;
    [$p, $chat, $id] = $begin('Пекарня у моста', ['approval' => 'auto']);
    $tell($id, ['pictures' => 1, 'kind' => 'venue', 'set' => $said(['about.what' => 'пекарня', 'contact.phone' => '84951112233', 'contact.address' => 'Липовая, 7', 'contact.hours' => 'с 8 до 22'])]);
    $bridge('agentFinish', $id, ['text' => 'x']);
    $l = $card()['level'];
    $ok($l['style'] === 'own' && array_column($l['styles'], 'code') === ['own', 'ask'], 'by default the assistant chooses himself');
    $was = $l['guess'];
    $l = $choose(['level' => 'strong', 'engine' => 'codex', 'model' => 'm-strong', 'effort' => 'high', 'style' => 'ask']);
    $ok($l['style'] === 'ask' && $l['guess'] !== $was && preg_match('/Примерно 20–58 минут/u', $l['guess']), 'three pictures take their time and units: ' . $was . ' → ' . $l['guess']);
    $ok(!isset($choose(['level' => 'quick', 'style' => 'ask'])['styles']), '«Быстро»: there is no such line');
    $choose(['level' => 'strong', 'engine' => 'codex', 'model' => 'm-strong', 'effort' => 'high', 'style' => 'ask']);
    foreach (['look.manner' => ['gouache', null], 'photos' => ['own', null]] as $field => [$value, $none]) {
        $kept = SiteBrief::get($p);
        SiteBrief::save($chat, $card()['revision'], $field, $value);
        $ok(!isset($card()['level']['styles']) && !SiteLevel::asks(SiteBrief::get($p)), "$field: he has told it already, nothing to ask");
        $db->createCommand()->update('{{%cms_ai_site_brief}}', ['data' => json_encode($kept, JSON_UNESCAPED_UNICODE)], ['ai_project_id' => $p])->execute();
    }
    [$id, $start] = $press();
    $ok($start['brief']['passes']['style'] === 'ask' && ($start['brief']['styleChoice'] ?? null) === null && str_contains((string)json_encode(ChatApi::chat($chat), JSON_UNESCAPED_UNICODE), 'с выбором стиля'), 'the executor is told of it, and the progress says it');
    $items = array_map(static fn(int $n): array => ['n' => $n, 'name' => "Стиль $n", 'feel' => 'тёплый и тихий', 'file' => "sborka/stil/1-$n.jpg"], [1, 2, 3]);
    $tell($id, ['pictures' => 1, 'build' => true]);
    $tell($id, ['paused' => 'style', 'pictures' => 1, 'styles' => ['round' => 1, 'items' => array_merge($items, [['n' => 1, 'name' => 'x', 'file' => '../../etc/passwd']])]]);
    $ok(!isset($card()['styles']) && $code(fn() => SiteBrief::save($chat, $card()['revision'], 'style', ['pick' => 1])) === 409, 'the run is not over yet: nothing to press');
    $bridge('agentFinish', $id, ['text' => 'Выберите стиль']);
    $c = $card();
    $ok($c['paused'] === true && array_column($c['styles'], 'file') === ['sborka/stil/1-1.jpg', 'sborka/stil/1-2.jpg', 'sborka/stil/1-3.jpg'], 'three pictures wait on the card');
    $other = $send(['project' => $p, 'message' => 'Другой чат']);
    $execute($other);
    $bridge('agentFinish', $other, ['text' => 'x']);
    $beside = (int)$run($other)['chat_id'];
    $seen = ChatApi::chat($beside)['brief'];
    $ok(!isset($seen['styles'], $seen['paused']) && $seen['styleIn'] === $chat && $code(fn() => SiteBrief::save($beside, $seen['revision'], 'style', ['pick' => 1])) === 409, 'another chat of the project has neither the pictures nor the build: it leads to the one that has');
    $note = (new Query())->from('{{%cms_web_notify}}')->where(['kind' => SiteBrief::KIND_STYLE])->all();
    $ok(count($note) === 1 && (int)$note[0]['cms_user_id'] === (int)Yii::$app->user->id && str_contains($note[0]['name'], 'выберите стиль картинок'), 'he is told, once: ' . ($note[0]['name'] ?? ''));
    $ok($code(fn() => SiteBrief::save($chat, $c['revision'], 'style', ['pick' => 4])) === 400 && $code(fn() => SiteBrief::save($chat, $c['revision'], 'style', ['words' => ' '])) === 400 && $code(fn() => SiteBrief::save($chat, $c['revision'] - 1, 'style', ['pick' => 1])) === 409 && $card()['revision'] === $c['revision'], 'what is not there, no words, an old card: nothing changes');
    SiteBrief::save($chat, $c['revision'], 'style', ['pick' => 2]);
    $ok($code(fn() => SiteBrief::save($chat, $c['revision'], 'style', ['pick' => 3])) === 409 && $code(fn() => SiteBrief::save($chat, $card()['revision'], 'style', ['pick' => 3])) === 409, 'pressed twice, answered from another window: the first answer stands');
    $id = (int)ChatApi::activeRun($chat)['id'];
    $execute($id);
    $start = $bridge('agentStart', $id, ['brief' => 1]);
    $ok($start['brief']['styleChoice'] === ['round' => 1, 'pick' => 2] && $start['brief']['build'] !== null && (int)ChatApi::findRun($id)['time_limit'] === 5400, 'one press: the choice and the build that goes on, with all its time');
    $tell($id, ['paused' => null]);
    $art = ['drawn' => true, 'technique' => 'линогравюра в два оттиска', 'texture' => 'зерно бумаги', 'light' => 'утренний свет', 'palette' => 'уголь и рожь', 'like' => 'старые вывески', 'avoid' => 'гладкие заливки', 'why' => 'хлеб пекут руками', 'name' => 'Стиль 2', 'colors' => ['background' => '#faf6ea', 'text' => '#1b2a24', 'accent' => '#a63a1e']];
    $kept = $bridge('agentBrief', $id, ['art' => $art, 'pictures' => 1])['brief'];
    $ok($kept['art']['name'] === 'Стиль 2' && $kept['art']['colors'] === $art['colors'] && $kept['styleChoice'] === null && !isset($card()['styles']), 'taken: forgotten by the card, kept with the brief');
    foreach ([['more' => true], ['auto' => true], ['words' => 'как в старой книге']] as $n => $answer) {
        $tell($id, ['paused' => 'style', 'pictures' => 1, 'styles' => ['round' => $n + 2, 'items' => $items]]);
        $bridge('agentFinish', $id, ['text' => 'Выберите']);
        SiteBrief::save($chat, $card()['revision'], 'style', $answer);
        $id = (int)ChatApi::activeRun($chat)['id'];
        $execute($id);
        $ok($bridge('agentStart', $id, ['brief' => 1])['brief']['styleChoice'] === ['round' => $n + 2] + $answer, 'and ' . json_encode($answer, JSON_UNESCAPED_UNICODE));
    }
    $bridge('agentFinish', $id, ['text' => 'x']);

    // ---------- in one go ----------
    [$p, $chat, $id] = $begin('Пекарня', ['approval' => 'auto']);
    $tell($id, ['pictures' => 1, 'kind' => 'venue', 'set' => $said(['about.what' => 'пекарня', 'contact.phone' => '84951112233', 'contact.address' => 'Липовая, 7', 'contact.hours' => 'с 8 до 22'])]);
    $bridge('agentFinish', $id, ['text' => 'x']);
    $choose(['level' => 'quick']);
    [$id, $start] = $press();
    $ok(!isset($start['brief']['passes']) && $start['brief']['unbounded'] === true && ChatApi::findRun($id)['engine'] === 'codex' && !str_contains(json_encode($start['knowledge'], JSON_UNESCAPED_UNICODE), 'site_plan'), '«Быстро»: no passes and no limits either');
    $ok(SitePasses::place(ChatApi::findRun($id)), 'it has its place');
    $bridge('agentFinish', $id, ['text' => 'x', 'failed' => true]);
    $conf = false;
    $ok(array_column($card()['level']['levels'], 'code') === ['quick'] && $card()['level']['level'] === 'quick', 'without the setting of the installation only one go is there to choose, whatever was kept');
    echo "OK: $checks checks\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n" . substr($error->getTraceAsString(), 0, 1200) . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob("$dir/*") ?: []);
    @rmdir($dir);
}
exit($exit);
