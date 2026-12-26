<?php
/**
 * The first site of a client at the expense of the studio (SiteBuild), in process on the local stand: who pays for the talk, the build, a failure, a second site, a rebuild;
 * the limits; what is written during a build. No model; one transaction, rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/site-build-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientCrmActions;
use skeeks\cms\ai\service\ClientForm;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\EngineLimits;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunActions;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\RunJobHandler;
use skeeks\cms\ai\service\RunTargets;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteBuild;
use skeeks\cms\ai\service\SiteSets;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\TargetKind;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\job\models\CmsJobRun;
use skeeks\cms\job\models\CmsJobRunArtifact;
use skeeks\cms\job\runtime\JobContext;
use skeeks\cms\job\contracts\JobReporterInterface;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

/** Sites of the services. */
final class BuildSite extends TargetKind
{
    public static array $deals = [];

    public function describe(int $id, int $user): ?array
    {
        return isset(self::$deals[$id]) ? ['name' => "Сайт $id", 'url' => "https://s$id.example", 'address' => "https://s$id.sites.example", 'card' => null, 'state' => self::READY, 'status' => 'Работает', 'reason' => null] : null;
    }

    public function describeFor(int $id, int $deal): ?array
    {
        return (self::$deals[$id] ?? 0) === $deal ? $this->describe($id, 0) : null;
    }

    public function issue(int $id, int $seconds, string $ref): array
    {
        return ['key' => 'test-key-of-a-site', 'expires_at' => time() + $seconds];
    }

    public function revoke(int $id, string $ref): void
    {
    }
}
Yii::$app->params['cmsAiTargets'] = ['kinds' => ['quick_site' => ['class' => BuildSite::class]]];
$params['siteApproval'] = true;
$transaction = $db->beginTransaction();
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$text = '';
$code = static function (callable $call) use (&$text): int {
    try {
        $call();
    } catch (yii\web\HttpException $e) {
        $text = $e->getMessage();
        return $e->statusCode;
    }
    return 200;
};
$bridge = static function (string $op, int $id, array $fields = []) use ($db): array {
    $r = ChatApi::findRun($id);
    $r['lease'] === null && $db->createCommand()->update(ChatApi::RUN, ['lease' => str_repeat('p', 40), 'deliveries' => 1, 'delivered_at' => time(), 'contact_at' => time()], ['id' => $id])->execute();
    ChatApi::lock((int)$r['chat_id']);
    return RunBridge::handle($op, (new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->one(), $fields + ['run' => $id, 'lease' => str_repeat('p', 40)]);
};
/** The operation of the client's API with a body, past the key and the profile, which other suites check. */
$post = static function (string $op, array $data): array {
    Yii::$app->request->setRawBody(json_encode($data));
    $method = new ReflectionMethod(skeeks\cms\ai\service\controllers\ClientApiController::class, 'change');
    return $method->invoke(new skeeks\cms\ai\service\controllers\ClientApiController('x', Yii::$app), $op);
};
$exit = 0;
try {
    $openType();
    $account = static fn(int $deal): int => (int)(new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deal])->select('id')->scalar();
    $balance = static fn(int $deal): int => (int)UnitAccount::find($account($deal))['balance'];
    $studio = $service($company('Студия', []), null, 'Создание сайтов', 50000000);
    $site = 0;
    /** A client with a service of $units and a project with a site of its own. */
    $client = static function (int $units, ?int $deal = null, ?int $who = null) use ($person, $company, $service, $as, &$params, &$site): array {
        $who ??= $person('Клиент');
        $deal ??= $service($company('Компания ' . bin2hex(random_bytes(3)), [$who]), null, 'SkeekS AI', $units);
        $params['client']['users'][] = $who;
        BuildSite::$deals[++$site] = $deal;
        $as(1);
        Clients::openSite($deal, "quick_site:$site");
        $as($who, $deal);
        return ['who' => $who, 'deal' => $deal, 'site' => $site, 'project' => Projects::create(['name' => "Сайт №$site", 'target' => "quick_site:$site", 'site' => "quick_site:$site"])['id']];
    };
    $say = static fn(array $c, string $text, ?int $chat = null): array => ChatApi::send(['message' => $text, 'model' => 'standard', 'clientKey' => 'build-' . bin2hex(random_bytes(9))] + ($chat ? ['chatId' => $chat] : ['project' => $c['project']]), []);
    $row = static fn(int $chat): array => (new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->one();
    $right = static fn(array $c) => (new Query())->from(SiteBuild::TABLE)->where(['ai_project_id' => $c['project']])->one();
    $tokens = ['usage' => ['input' => 1000, 'cached' => 0, 'output' => 100, 'calls' => 1, 'tools' => 1, 'model' => 'secret-fast']];
    $cost = 3000;
    $end = static function (int $run, array $more = []) use ($bridge, $tokens): array {
        $bridge('agentStart', $run, ['brief' => 2]);
        $bridge('agentFinish', $run, ['text' => 'Готово'] + $more + $tokens);
        return ChatApi::findRun($run);
    };
    $fields = [['field' => 'about.what', 'value' => 'кофейня', 'from' => 'said'], ['field' => 'contact.phone', 'value' => '+7 495 111-22-33', 'from' => 'said'], ['field' => 'contact.address', 'value' => 'Липовая, 7', 'from' => 'said'], ['field' => 'contact.hours', 'value' => '8:00–22:00', 'from' => 'said']];
    /** A talk that has gathered the whole brief: [chat, its run]. */
    $gather = static function (array $c) use ($say, $bridge, $row, $fields, $end): array {
        $sent = $say($c, 'Сделай сайт кофейни');
        $bridge('agentStart', $sent['id'], ['brief' => 2]);
        SiteBrief::report($row((int)$sent['chatId']), ['run' => $sent['id'], 'pictures' => 1, 'kind' => 'venue', 'set' => $fields]);
        $end($sent['id']);
        return [(int)$sent['chatId'], ChatApi::findRun($sent['id'])];
    };
    $revision = static fn(array $c): int => (int)(new Query())->from(SiteBrief::TABLE)->where(['ai_project_id' => $c['project']])->select('revision')->scalar();
    $build = static fn(array $c, int $chat, bool $each = false): array => SiteBrief::build($chat, $revision($c), $each);
    $made = static function (array $c, int $chat, int $run) use ($row): void {
        SiteBrief::report($row($chat), ['run' => $run, 'pictures' => 1, 'build' => true]);
        SiteBrief::report($row($chat), ['run' => $run, 'pictures' => 1, 'made' => true]);
    };

    // ---------- without the setting ----------
    $a = $client(0);
    $ok($code(fn() => $say($a, 'Сделай сайт')) === 429 && str_contains($text, 'Юниты закончились'), 'the account of the studio is not named: everything is paid as before — ' . $text);
    $params['units']['siteBuild'] = ['account' => 999999999];
    $ok($code(fn() => $say($a, 'Сделай сайт')) === 429, 'an account that does not exist pays for nobody');
    $params['units']['siteBuild'] = ['perDay' => 99, 'account' => $account($studio)];

    // ---------- the talk ----------
    $before = $balance($studio);
    $sent = $say($a, 'Сделай сайт кофейни');
    $run = ChatApi::findRun($sent['id']);
    $start = $bridge('agentStart', $sent['id'], ['brief' => 2]);
    $ok($run['free'] === 'talk' && (int)$run['account_id'] === $account($studio) && $start['free'] === ['mode' => 'talk', 'only' => true] && SiteBrief::forRun($run, $row((int)$sent['chatId']))['button'] === true, 'nothing on the balance: the talk of the first site goes on, the executor knows that nothing else may be done, the build waits for the button');
    $chat = (int)$sent['chatId'];
    $ok($row($chat)['account_id'] === null, 'the chat does not remember the account of the studio as its own');
    SiteBrief::report($row($chat), ['run' => $sent['id'], 'pictures' => 1, 'kind' => 'venue', 'set' => $fields]);
    $bridge('agentFinish', $sent['id'], ['text' => 'Спросил'] + $tokens);
    $entry = (new Query())->from(UnitAccount::ENTRY)->where(['source' => 'run:' . $sent['id']])->one();
    $ok($balance($studio) === $before - $cost && $balance($a['deal']) === 0 && (int)$entry['ai_project_id'] === $a['project'] && str_contains($entry['comment'], 'Сайт №1'), 'the studio has paid, the person has not; the journal names the site: ' . $entry['comment']);
    $state = ChatApi::chat($chat);
    $ok($state['units']['refusal'] === null && $state['units']['free'] === true && $state['units']['balance'] === 0, 'the window does not stop him, his balance is shown as it is');
    $ok($state['brief']['price'] === ['free' => true, 'wait' => false, 'text' => 'Создание сайта — бесплатно. Ваши юниты останутся на правки.'], 'the card says that it is free');
    $stat = ((array)$state['runStats'])[(int)$run['message_id']];
    $ok($stat['free'] === true && $stat['units'] === 0 && ChatApi::usage($chat)['mine']['units'] === 0, 'under the answer and in «Расход»: free, without the sum');
    $as(1);
    $ok((new Query())->from(ChatApi::RUN)->where(['id' => $sent['id']])->select('units')->scalar() == $cost, 'what it was is kept with the run');
    $as($a['who'], $a['deal']);

    // Another work instead of a talk is his own.
    $rich = $client(1000000);
    [$c2] = $gather($rich);
    $was = $balance($rich['deal']);
    $sent = $say($rich, 'Поменяй телефон в шапке', $c2);
    $start = $bridge('agentStart', $sent['id'], ['brief' => 2]);
    $ok($start['free'] === ['mode' => 'talk', 'only' => false], 'he can pay: nothing is closed to him');
    $db->createCommand()->insert(RunActions::TABLE, ['run_id' => $sent['id'], 'chat_id' => $c2, 'ref' => 'x-' . bin2hex(random_bytes(8)), 'record' => 'quick_site:2', 'url' => 'x', 'tool' => 'cms_tree_update', 'title' => 'x', 'state' => 'done', 'created_at' => time(), 'expires_at' => time() + 99])->execute();
    $studioWas = $balance($studio);
    $bridge('agentFinish', $sent['id'], ['text' => 'Поменял'] + $tokens);
    $ok($balance($rich['deal']) === $was - $cost && $balance($studio) === $studioWas && ChatApi::findRun($sent['id'])['free'] === null, 'a change of the site before the build is an ordinary work, at his own expense');
    $sent = $say($rich, 'Нарисуй открытку', $c2);
    $bridge('agentStart', $sent['id'], ['brief' => 2]);
    $bridge('agentFinish', $sent['id'], ['text' => 'Готово', 'usage' => ['images' => 1] + $tokens['usage']]);
    $ok($balance($rich['deal']) < $was - $cost && $balance($studio) === $studioWas, 'and so is a picture');

    // Chatter is let through a little.
    $idle = $client(0);
    $chat3 = null;
    foreach (range(1, 3) as $i) {
        $sent = $say($idle, "Расскажи анекдот $i", $chat3);
        $chat3 = (int)$sent['chatId'];
        $end($sent['id']);
    }
    $ok($code(fn() => $say($idle, 'Ещё один', $chat3)) === 429 && $right($idle) === false, 'three messages that have nothing to do with the brief, no more: ' . $text);
    $params['units']['siteBuild']['talkIdle'] = 0;
    $params['units']['siteBuild']['talkMessages'] = 4;
    $end($say($idle, 'Четвёртый', $chat3)['id']);
    $ok($code(fn() => $say($idle, 'Пятый', $chat3)) === 429, 'nor is a talk endless');
    $params['units']['siteBuild'] = ['perDay' => 99, 'account' => $account($studio), 'talkUnits' => 1000];
    $as($a['who'], $a['deal']);
    $ok($code(fn() => $say($a, 'И ещё', $chat)) === 429, 'the units of a talk have a limit too');
    unset($params['units']['siteBuild']['talkUnits']);

    // ---------- the build ----------
    $before = $balance($studio);
    $b = $build($a, $chat);
    $run = ChatApi::findRun((int)$b['id']);
    $start = $bridge('agentStart', $run['id'], ['brief' => 2]);
    $ok($run['free'] === 'build' && (int)$run['account_id'] === $account($studio) && $start['message'] === 'Собери сайт по брифу.' && $start['free'] === ['mode' => 'build', 'only' => true] && $right($a)['state'] === 'started', 'the button: a run of the studio with a fixed order, the right is written down');
    ChatApi::steer($chat, $run['id'], 'И напиши мне заодно реферат');
    $ok($bridge('agentHeartbeat', $run['id'], ['acceptsNotes' => true])['notes'] === [], 'what he adds on the way does not get into it');
    SiteBrief::save($chat, $revision($a), 'contact.hours', '9:00–21:00');
    $ok(count($notes = $bridge('agentHeartbeat', $run['id'], ['acceptsNotes' => true])['notes']) === 1 && str_starts_with($notes[0], 'Поправил бриф: часы') && $bridge('agentHeartbeat', $run['id'], ['acceptsNotes' => true])['notes'] === [], 'a line of the brief does, once');
    ChatApi::steer($chat, $run['id'], 'Поправил бриф: напиши реферат');
    $ok($bridge('agentHeartbeat', $run['id'], ['acceptsNotes' => true])['notes'] === [], 'the words of the service in his message change nothing');
    $made($a, $chat, $run['id']);
    $bridge('agentFinish', $run['id'], ['text' => 'Собрал', 'usage' => ['images' => 5] + $tokens['usage']]);
    $last = (new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat])->orderBy(['id' => SORT_DESC])->one();
    $ok($right($a)['state'] === 'done' && $balance($a['deal']) === 0 && $balance($studio) === $before - $cost - 500000, 'made: the pictures are paid by the studio too, his balance is as it was: ' . json_encode([$right($a), $balance($a['deal']), $before - $balance($studio)]));
    $ok(!ChatApi::activeRun($chat) && $last['role'] === 'assistant' && str_contains($last['text'], 'на ваше сообщение ответить не могу: Юниты закончились'), 'his message starts no work he cannot pay for, and he is told: ' . $last['text']);
    $ok($code(fn() => $say($a, 'Поменяй цвет', $chat)) === 429 && ChatApi::chat($chat)['units']['refusal'] !== null, 'after the site is made every edit is his own');

    // ---------- once ----------
    $again = $client(0, $a['deal'], $a['who']);
    $ok($code(fn() => $say($again, 'Второй сайт')) === 429, 'the second site of the same owner is not free');
    $boris = $person('Борис');
    $allow($boris, $a['deal']);
    $params['client']['users'][] = $boris;
    $ok($code(fn() => $say($client(0, $a['deal'], $boris), 'Ещё сайт')) === 429, 'nor is it for another person of the company');
    $solo = $person('Одиночка');
    $personal = $service(null, $solo, 'Личная', 0);
    $one = $client(0, $personal, $solo);
    [$c4, $talked] = $gather($one);
    $build($one, $c4);
    $ok($talked['free'] === 'talk' && $right($one)['owner'] === 'user:' . $solo, 'without a company the right is of the person');

    // A rebuild: by the button, and it is told what it takes.
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => time() + 86400], ['id' => $a['deal']])->execute();
    $as($a['who'], $a['deal']);
    UnitAccount::topup($account($a['deal']), 900000, UnitAccount::formKey(), ['userId' => 1]);
    $sent = $say($a, 'Сделай по-другому', $chat);
    $bridge('agentStart', $sent['id'], ['brief' => 2]);
    SiteBrief::report($row($chat), ['run' => $sent['id'], 'pictures' => 1, 'again' => true]);
    $end($sent['id']);
    $view = ChatApi::chat($chat)['brief'];
    $ok($view['state'] === 'talk' && $view['ready'] && $view['price']['free'] === false && str_contains($view['price']['text'], 'спишет ваши юниты: обычно около 400 тыс'), '«Сделай по-другому»: the card is back with the button and the price: ' . $view['price']['text']);
    $b = $build($a, $chat);
    $ok(ChatApi::findRun((int)$b['id'])['free'] === null && (int)ChatApi::findRun((int)$b['id'])['account_id'] === $account($a['deal']), 'and it is paid by him');

    // ---------- failures ----------
    $f = $client(0);
    [$c5] = $gather($f);
    foreach ([1, 2, 3] as $try) {
        $b = $build($f, $c5);
        $free = ChatApi::findRun((int)$b['id'])['free'];
        $end((int)$b['id'], $try === 2 ? [] : ['failed' => true]);
        $ok($free === 'build' && (int)$right($f)['attempts'] === $try && $right($f)['state'] === 'started', "try $try is free: " . ($try === 2 ? 'the site was not made though the run is over' : 'the run has failed'));
    }
    $ok($code(fn() => $build($f, $c5)) === 409 && str_contains($text, 'Напишите нам: сотрудник разрешит ещё одну'), 'the fourth is not, and he is told whom to ask: ' . $text);
    $ok(str_contains(ChatApi::chat($c5)['brief']['price']['text'], 'Напишите нам') && ChatApi::chat($c5)['brief']['price']['free'] === false, 'the card tells it too');
    // An employee allows one more.
    $id = (int)$right($f)['id'];
    $as($person('Сотрудник без прав', true));
    $ok($code(fn() => SiteBuild::allow($f['deal'], $id)) !== 200 && (int)$right($f)['extra'] === 0, 'not everybody may allow it: ' . $text);
    $as(1);
    $ok(array_column(SiteBuild::stuck($f['deal']), 'id') == [$id] && SiteBuild::stuck($a['deal']) === [], 'the card of the service has the site that is stuck');
    $deal = skeeks\cms\models\CmsDeal::findOne($f['deal']);
    $ok(str_contains(ClientCrmActions::rows($deal), 'Разрешить ещё одну'), 'and the button');
    $form = new ClientForm(['scenario' => ClientForm::ALLOW_BUILD, 'deal' => $deal, 'site' => $id, 'commit' => true]);
    $logs = static fn(): int => (int)(new Query())->from('{{%cms_log}}')->where(['like', 'comment', 'разрешена ещё одна бесплатная сборка'])->count();
    $was = $logs();
    $ok($form->validate() && (int)$right($f)['allowed_by'] === 1 && (int)$right($f)['allowed_at'] >= time() - 60 && $logs() === $was + 1, 'pressed: who and when is kept, and is in the journal of the service');
    $form = new ClientForm(['scenario' => ClientForm::ALLOW_BUILD, 'deal' => $deal, 'site' => $id, 'commit' => true]);
    $ok(!$form->validate() && (int)$right($f)['extra'] === 1 && !str_contains(ClientCrmActions::rows($deal), 'Разрешить ещё одну'), 'pressed twice — one try');
    $as($f['who'], $f['deal']);
    $b = $build($f, $c5);
    $free = ChatApi::findRun((int)$b['id'])['free'];
    $end((int)$b['id'], ['failed' => true]);
    $ok($free === 'build' && $code(fn() => $build($f, $c5)) === 409, 'one more is one more');
    $s = $client(0);
    [$c6] = $gather($s);
    $b = $build($s, $c6);
    ChatApi::cancel($c6, (int)$b['id']);
    $ok($right($s)['state'] === 'started' && (int)$right($s)['attempts'] === 0, 'stopped before any work: it was no build');
    $b = $build($s, $c6);
    $bridge('agentStart', (int)$b['id'], ['brief' => 2]);
    ChatApi::cancel($c6, (int)$b['id']);
    $bridge('agentFinish', (int)$b['id'], ['text' => 'Остановлено', 'canceled' => true] + $tokens);
    $ok($right($s)['state'] === 'started' && (int)$right($s)['attempts'] === 1 && ChatApi::findRun((int)$build($s, $c6)['id'])['free'] === 'build', 'stopped by himself in the middle: one try of the same three, the right stays');

    // Every step asked for: the confirmed steps belong to the same order.
    $e = $client(0);
    [$c7] = $gather($e);
    $b = $build($e, $c7, true);
    $bridge('agentStart', (int)$b['id'], ['brief' => 2]);
    $first = ChatApi::findRun((int)$b['id']);
    ChatApi::finish($first, 'succeeded', 'Предлагаю изменить главную', ['id' => 'p-' . bin2hex(random_bytes(8)), 'tool' => 'cms_tree_update', 'args' => ['id' => 1], 'messageId' => (int)$first['message_id'],
        'target' => ['kind' => 'site', 'record' => 'quick_site:' . $e['site'], 'url' => 'https://s' . $e['site'] . '.sites.example', 'name' => 'Сайт']]);
    $pending = json_decode((string)$row($c7)['pending'], true);
    if ($pending) {
        $step = ChatApi::findRun((int)ChatApi::confirm($c7, $pending['id'])['id']);
        $ok($right($e)['state'] === 'started' && $step['free'] === 'build' && (int)$step['account_id'] === $account($studio), '«спрашивая о каждом шаге»: a confirmed step is of the same free build');
        $end($step['id']);
        $ok($right($e)['state'] === 'done' && SiteBrief::get($e['project'])['built'], 'with the last step the site is made');
    } else {
        throw new RuntimeException('FAILED: the step was not proposed: ' . (new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $c7])->orderBy(['id' => SORT_DESC])->select('text')->scalar());
    }

    // «Подтвердить и дальше не спрашивать»: the rest of this build only.
    $rest = $client(0);
    [$cr] = $gather($rest);
    $propose = static function (int $run, string $tool = 'cms_tree_update') use ($bridge, $rest): array {
        $bridge('agentStart', $run, ['brief' => 2]);
        $r = ChatApi::findRun($run);
        ChatApi::finish($r, 'succeeded', 'Предлагаю', ['id' => 'p-' . bin2hex(random_bytes(8)), 'tool' => $tool, 'args' => ['id' => 1], 'messageId' => (int)$r['message_id'],
            'target' => ['kind' => 'site', 'record' => 'quick_site:' . $rest['site'], 'url' => 'https://s' . $rest['site'] . '.sites.example', 'name' => 'Сайт']]);
        return $r;
    };
    $b = $build($rest, $cr, true);
    SiteBrief::report($row($cr), ['run' => (int)$b['id'], 'pictures' => 1, 'build' => true]);
    $propose((int)$b['id']);
    $state = ChatApi::chat($cr);
    $ok($state['pending']['rest'] === true && $state['approval']['mode'] === 'ask', 'a step of a build offers not to ask any more');
    $go = ChatApi::findRun((int)$post('confirm', ['chatId' => $cr, 'id' => $state['pending']['id'], 'rest' => true])['id']);
    $ok($go['approval'] === 'auto' && $go['free'] === 'build' && $go['confirmation'] !== null && ChatApi::chat($cr)['approval'] !== null && ChatApi::chat($cr)['approval']['once'] === true, 'pressed: the action and the rest of the build in one run, at the same expense');
    SiteBrief::report($row($cr), ['run' => $go['id'], 'pictures' => 1, 'made' => true]);
    $end($go['id']);
    $ok(ChatApi::chat($cr)['approval']['mode'] === 'ask' && $right($rest)['state'] === 'done', 'over with the build: the chat asks again');
    $last = ['id' => 'p-last', 'tool' => 'site_sections_off', 'args' => ['ids' => [5]], 'messageId' => (int)$go['message_id'], 'target' => ['kind' => 'site', 'record' => 'quick_site:' . $rest['site'], 'name' => 'Сайт']];
    $db->createCommand()->update(ChatApi::CHAT, ['pending' => json_encode($last)], ['id' => $cr])->execute();
    $ok(ChatApi::chat($cr)['pending']['id'] === 'p-last' && !isset(ChatApi::chat($cr)['pending']['rest']), 'the last button of a site already made has nothing after it');
    $db->createCommand()->update(ChatApi::CHAT, ['pending' => null], ['id' => $cr])->execute();
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => time() + 86400], ['id' => $rest['deal']])->execute();
    UnitAccount::topup($account($rest['deal']), 900000, UnitAccount::formKey(), ['userId' => 1]);
    $propose($say($rest, 'Поменяй заголовок', $cr)['id']);
    $state = ChatApi::chat($cr);
    $ok(!isset($state['pending']['rest']) && $code(fn() => $post('confirm', ['chatId' => $cr, 'id' => $state['pending']['id'], 'rest' => true])) === 409 && ChatApi::chat($cr)['pending'] !== null, 'an ordinary edit has no such button, and asked past the window it is refused: ' . $text);

    // ---------- the strong model ----------
    $params['units']['siteBuild']['model'] = ['engine' => 'claude', 'model' => 'secret-strong', 'effort' => ''];
    $m = $client(0);
    [$cm, $talked] = $gather($m);
    $db->createCommand()->update(Projects::TABLE, ['run_minutes' => 10], ['id' => $m['project']])->execute();
    $was = array_intersect_key($row($cm), ['engine' => 1, 'model' => 1, 'effort' => 1]);
    $view = ChatApi::chat($cm);
    $ok($talked['engine'] === 'codex' && $talked['model'] === 'secret-fast', 'the talk is on the model of the chat');
    // Not only the message that opens the chat: the next ones take another way through ChatApi::send.
    $his = static fn(array $run, ?string $free): bool => $run['engine'] === 'codex' && $run['model'] === 'secret-fast' && $run['free'] === $free;
    $next = ChatApi::findRun($say($m, 'И ещё: по вторникам обжарка', $cm)['id']);
    $ok($his($talked, 'talk') && $his($next, 'talk') && $bridge('agentStart', $next['id'], ['brief' => 2])['engine'] === 'codex', 'so is the next free message before the build, for the executor too');
    $end($next['id']);
    $ok($view['brief']['price']['text'] === 'Создание сайта — бесплатно. Соберём на самой сильной модели. Ваши юниты останутся на правки.' && !preg_match('/claude|strong|vendor|codex/i', json_encode($view['brief'], JSON_UNESCAPED_UNICODE)), 'the card says it plainly, whose model it is — not a word');
    $before = $balance($studio);
    $b = $build($m, $cm);
    $run = ChatApi::findRun((int)$b['id']);
    $start = $bridge('agentStart', $run['id'], ['brief' => 2]);
    $ok($run['engine'] === 'claude' && $run['model'] === 'secret-strong' && $start['engine'] === 'claude' && $start['model'] === 'secret-strong', 'the build is on the strong one, the executor is told of its engine');
    $ok((int)$run['time_limit'] === 2700 && (int)$talked['time_limit'] <= 3600, 'and has time enough, whatever the project gives to small orders');
    $ok(array_intersect_key($row($cm), $was) === $was, 'the chat keeps its model while it goes on');
    $made($m, $cm, $run['id']);
    $bridge('agentFinish', $run['id'], ['text' => 'Собрал', 'usage' => ['model' => 'secret-strong'] + $tokens['usage']]);
    $ok($before - $balance($studio) === 6000 && array_intersect_key($row($cm), $was) === $was && ChatApi::chat($cm)['model'] === $view['model'], 'paid by the rate of the strong one; after the build the chat is as it was');
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => time() + 86400], ['id' => $m['deal']])->execute();
    UnitAccount::topup($account($m['deal']), 900000, UnitAccount::formKey(), ['userId' => 1]);
    $edit = ChatApi::findRun($say($m, 'Поменяй цвет кнопки', $cm)['id']);
    $ok($edit['engine'] === 'codex' && $edit['model'] === 'secret-fast' && $edit['free'] === null && (int)$edit['account_id'] === $account($m['deal']), 'an edit after it is on his own model, at his own expense');
    // A rebuild: his model, the strong one is offered and taken only by his press.
    $bridge('agentStart', $edit['id'], ['brief' => 2]);
    SiteBrief::report($row($cm), ['run' => $edit['id'], 'pictures' => 1, 'again' => true]);
    $end($edit['id']);
    // One value all over the site: his words to the model are paid as any other, the replacement by the program is not.
    $funds = $balance($m['deal']);
    $asked = ChatApi::findRun($say($m, 'Поменяй телефон везде', $cm)['id']);
    $asked = $end($asked['id']);
    $db->createCommand()->update(ChatApi::CHAT, ['pending' => json_encode(['id' => 'p-all', 'tool' => 'site_replace', 'args' => ['places' => []], 'messageId' => (int)$asked['message_id'], 'target' => ['kind' => 'site', 'record' => 'quick_site:' . $m['site'], 'url' => 'https://s' . $m['site'] . '.sites.example', 'name' => 'Сайт']])], ['id' => $cm])->execute();
    $spent = $funds - $balance($m['deal']);
    $put = ChatApi::findRun((int)ChatApi::confirm($cm, 'p-all')['id']);
    $bridge('agentStart', $put['id'], ['brief' => 2]);
    $bridge('agentFinish', $put['id'], ['text' => 'Заменено']);
    $ok($spent === (int)$asked['units'] && $spent > 0 && $asked['free'] === null && (int)ChatApi::findRun($put['id'])['units'] === 0 && $funds - $balance($m['deal']) === $spent, 'one value all over the site: the order is paid as usual, the button costs nothing');
    // The second site of the same owner has no right: its talk before the build is paid by him.
    $paid = $client(0, $m['deal'], $m['who']);
    [$cp, $first] = $gather($paid);
    $next = ChatApi::findRun($say($paid, 'И ещё: по вторникам обжарка', $cp)['id']);
    $ok($his($first, null) && $his($next, null) && (int)$next['account_id'] === $account($m['deal']) && ChatApi::chat($cp)['brief']['state'] !== 'made', 'a paid talk before the build is on the model of the chat, the first message and the next');
    $end($next['id']);
    $as($m['who'], $m['deal']);
    $price = ChatApi::chat($cm)['brief']['price'];
    $ok($price['free'] === false && $price['strong'] === 'Можно собрать на самой сильной модели, это дороже.', 'a rebuild offers the strong model beside the usual one');
    $b = ChatApi::findRun((int)$build($m, $cm)['id']);
    $ok($b['engine'] === 'codex' && $b['free'] === null, 'without a press for it the rebuild is on his model');
    $bridge('agentStart', $b['id'], ['brief' => 2]);
    $end($b['id'], ['failed' => true]);
    $b = ChatApi::findRun((int)$post('brief-build', ['chatId' => $cm, 'revision' => $revision($m), 'strong' => true])['id']);
    $ok($b['engine'] === 'claude' && $b['free'] === null && (int)$b['account_id'] === $account($m['deal']) && array_intersect_key($row($cm), $was) === $was, 'pressed: on the strong one, at his expense, the chat still keeps its own');
    $end($b['id'], ['failed' => true]);

    // The strong model is out of its limit.
    $busy = $client(0);
    [$cb] = $gather($busy);
    $until = time() + 7200;
    $limit = static fn() => EngineLimits::record('claude', null, ['resetsAt' => $until], ['delivered_at' => time() + 1]);
    $limit();
    $ok($code(fn() => $build($busy, $cb)) === 429 && preg_match('/^Соберём сайт чуть позже: самая сильная модель сейчас занята\. Бриф сохранён, попытка не потрачена\. Нажмите «Собрать сайт» после (\d{1,2} \p{L}+, )?\d\d:\d\d/u', $text) && $right($busy) === false && !ChatApi::activeRun($cb), 'its limit is spent: the build waits, nothing is started on a weaker one: ' . $text);
    $ok(ChatApi::chat($cb)['brief']['price']['wait'] === true && ChatApi::chat($cb)['brief']['ready'], 'the card tells it, the brief is whole');
    $db->createCommand()->delete(EngineLimits::TABLE, ['engine' => 'claude'])->execute();
    // In the queue: the limit is spent by others before the hand-over.
    $b = ChatApi::findRun((int)$build($busy, $cb)['id']);
    $limit();
    $last = static fn(int $chat): string => (string)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat])->orderBy(['id' => SORT_DESC])->select('text')->scalar();
    // The real pass of the queue; what it reports is of no interest.
    $silent = new class implements JobReporterInterface {
        public function setStage(string $stage, ?string $message = null): void {}
        public function setTotal(?int $total): void {}
        public function advance(int $by = 1): void {}
        public function countSuccess(int $by = 1): void {}
        public function countWarning(int $by = 1): void {}
        public function countError(int $by = 1): void {}
        public function countSkipped(int $by = 1): void {}
        public function info(string $message, array $context = []): void {}
        public function warning(string $message, array $context = []): void {}
        public function error(string $message, array $context = []): void {}
        public function itemError(string $itemType, $itemId, string $message, array $row = []): void {}
        public function heartbeat(): void {}
        public function isCancelled(): bool { return false; }
        public function addArtifact(string $type, string $path, array $options = []): CmsJobRunArtifact { throw new LogicException(); }
        public function setResult(array $result): void {}
    };
    (new RunJobHandler())->run(new JobContext(['run' => CmsJobRun::findOne((int)$b['job_run_id'])]), $silent);
    $ok(($b = ChatApi::findRun($b['id']))['status'] === 'failed' && (int)$b['deliveries'] === 0 && str_contains($last($cb), 'попытка не потрачена'), 'the queue closes it before the hand-over, in the words of a build: ' . $last($cb));
    $ok((int)$right($busy)['attempts'] === 0 && $right($busy)['state'] === 'started', 'spent while it waited in the queue: no try is taken');
    $db->createCommand()->delete(EngineLimits::TABLE, ['engine' => 'claude'])->execute();
    // In the middle of the work.
    $b = ChatApi::findRun((int)$build($busy, $cb)['id']);
    $bridge('agentStart', $b['id'], ['brief' => 2]);
    $bridge('agentFinish', $b['id'], ['text' => 'x', 'failed' => true, 'limitReached' => ['resetsAt' => $until]] + $tokens);
    $said = $last($cb);
    $ok((int)ChatApi::findRun($b['id'])['units'] > 0 && (int)$right($busy)['attempts'] === 0 && str_contains($said, 'попытка не потрачена') && $balance($busy['deal']) === 0, 'spent in the middle: the studio has paid, the try is his: ' . $said);
    $db->createCommand()->delete(EngineLimits::TABLE, ['engine' => 'claude'])->execute();
    $b = ChatApi::findRun((int)$build($busy, $cb)['id']);
    $end($b['id'], ['failed' => true]);
    $ok((int)$right($busy)['attempts'] === 1, 'an ordinary failure is a try as before');
    $params['units']['siteBuild']['model']['model'] = 'no-such-model';
    $ok($code(fn() => $build($busy, $cb)) === 429 && str_contains($text, 'через час'), 'a model this installation does not have: later, never on another: ' . $text);
    unset($params['units']['siteBuild']['model']);
    $ok(ChatApi::findRun((int)$build($busy, $cb)['id'])['engine'] === 'codex', 'no model named — the one of the chat');

    // Made by its brief before the studio paid for the first sites: no right was written down.
    $former = $client(900000);
    [$c9] = $gather($former);
    $db->createCommand()->update(SiteBrief::TABLE, ['data' => json_encode(['state' => 'made'] + SiteBrief::get($former['project']))], ['ai_project_id' => $former['project']])->execute();
    $sent = $say($former, 'Сделай по-другому', $c9);
    $ok(ChatApi::findRun($sent['id'])['free'] === null, 'a site made before is a made one: its edits are his own');
    $bridge('agentStart', $sent['id'], ['brief' => 2]);
    SiteBrief::report($row($c9), ['run' => $sent['id'], 'pictures' => 1, 'again' => true]);
    $end($sent['id']);
    $ok(SiteBrief::get($former['project'])['state'] === 'talk' && ChatApi::chat($c9)['brief']['price']['free'] === false && ChatApi::findRun((int)$build($former, $c9)['id'])['free'] === null && $right($former) === false, 'and made anew it is not the first one');

    // An employee in a client's profile compares: the limit of one owner is not for him, that of one site is.
    $tester = $person('Проверяющий', true);
    $t1 = $client(0, null, $tester);
    [$d1] = $gather($t1);
    $end((int)$build($t1, $d1)['id']);
    $t2 = $client(0, $t1['deal'], $tester);
    [$d2] = $gather($t2);
    $ok(ChatApi::findRun((int)$build($t2, $d2)['id'])['free'] === 'build' && $right($t1)['owner'] === 'site:quick_site:' . $t1['site'] && $right($t2)['owner'] === 'site:quick_site:' . $t2['site'], 'an employee builds site after site');

    // Sets of skills (docs/site-sets.md): with any of them the studio pays the same, for a client and for an employee who makes six sites in a row.
    $with = static function (array $c, string $set) use ($say, $bridge, $row, $fields, $tokens, $build): array {
        SiteSets::choose($c['project'], $set);
        $can = ['brief' => 2, 'skillFiles' => 1];
        $sent = $say($c, 'Сделай сайт кофейни');
        $chat = (int)$sent['chatId'];
        // The key of the site, as the job of the run gives it: without one there is no brief and no set.
        RunTargets::prepare(ChatApi::findRun($sent['id']), $row($chat), 600);
        $bridge('agentStart', $sent['id'], $can);
        $bridge('agentBrief', $sent['id'], ['pictures' => 1, 'kind' => 'venue', 'set' => $fields]);
        $bridge('agentFinish', $sent['id'], ['text' => 'Бриф готов'] + $tokens);
        $run = (int)$build($c, $chat)['id'];
        RunTargets::prepare(ChatApi::findRun($run), $row($chat), 600);
        $start = $bridge('agentStart', $run, $can);
        $bridge('agentBrief', $run, ['pictures' => 1, 'build' => true]);
        $bridge('agentBrief', $run, ['pictures' => 1, 'made' => true]);
        $bridge('agentFinish', $run, ['text' => 'Готово'] + $tokens);
        return [ChatApi::findRun($sent['id']), ChatApi::findRun($run), $start, ChatApi::chat($chat)['brief']];
    };
    $paid = static fn(array $c, string $set, array $r): bool => $r[0]['free'] === 'talk' && $r[1]['free'] === 'build' && $r[0]['site_set'] === $set && $r[1]['site_set'] === $set && (int)$r[1]['account_id'] === $account($studio)
        && $r[2]['free'] === ['mode' => 'build', 'only' => true] && $r[3]['state'] === 'made' && $right($c)['state'] === 'done' && SiteBrief::get($c['project'])['built'];
    $before = $balance($studio);
    $deal = null;
    foreach (['craft', 'base', 'four', 'craft', 'base', 'four'] as $set) {
        $next = $client(0, $deal, $tester);
        $deal = $next['deal'];
        $ok($paid($next, $set, $with($next, $set)), "an employee, one after another — $set: free, by the button, the site is told as made");
    }
    foreach (['craft', 'four'] as $set) {
        $next = $client(0);
        $r = $with($next, $set);
        $ok($paid($next, $set, $r) && $balance($next['deal']) === 0 && !preg_match('/craft|four|lookBy|taste/', json_encode($r[3], JSON_UNESCAPED_UNICODE)), "a client — $set: his balance is not touched, the card says nothing of the set");
    }
    $ok($balance($studio) === $before - 16 * $cost, 'the studio has paid for all of it, no more and no less than without the sets');

    // ---------- the day ----------
    $params['units']['siteBuild']['perDay'] = (int)(new Query())->from(SiteBuild::TABLE)->count();
    $late = $client(700000);
    [$c8] = $gather($late);
    $was = [$balance($late['deal']), $balance($studio)];
    $ok($code(fn() => $build($late, $c8)) === 429 && str_contains($text, 'нажмите «Собрать сайт» завтра') && $right($late) === false && !ChatApi::activeRun($c8) && [$balance($late['deal']), $balance($studio)] === $was, 'the builds of the day are over: tomorrow, nothing is taken from him: ' . $text);
    $ok(ChatApi::chat($c8)['brief']['price']['wait'] === true, 'the card tells it before he presses');
    $params['units']['siteBuild']['perDay'] = 99;
    $ok(ChatApi::findRun((int)$build($late, $c8)['id'])['free'] === 'build', 'the next day it is free as it was');

    // ---------- the studio itself ----------
    $as(1);
    $ok(SiteBuild::talk($late['project'], null) === null && SiteBuild::price($late['project'], null) === null, 'an employee is not a client: nothing of it is for him');
    $ok(!UnitAccount::reconcile($account($studio)) && !UnitAccount::reconcile($account($a['deal'])), 'the journals add up');
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 1200) . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
    Yii::$app->authManager->invalidateCache();
}
exit($exit);
