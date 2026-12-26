<?php
/**
 * The first site made in passes (SitePasses), in process on the local stand: when it is on, the time of a run, one build at a time, what may be written after a stop, a site
 * that is ready before the run is over. No model; one transaction, rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/site-passes-stand.php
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
use skeeks\cms\ai\service\SitePasses;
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
    // The key of the site, as at the hand-over.
    $op === 'agentStart' && RunTargets::issued($id) === null && RunTargets::prepare($r, (new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->one(), 600);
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

    $params['units']['siteBuild'] = ['account' => $account($studio), 'perDay' => 99];

    // ---------- off ----------
    $a = $client(1000000);
    [$chat] = $gather($a);
    $run = ChatApi::findRun((int)$build($a, $chat)['id']);
    $start = $bridge('agentStart', $run['id'], ['brief' => 2, 'passes' => 1]);
    $ok((int)$run['time_limit'] === max(2700, 3600) && !isset($start['brief']['passes']) && !str_contains(json_encode($start['knowledge'], JSON_UNESCAPED_UNICODE), 'site_plan') && SitePasses::place($run), 'without the setting a site is made in one go, as before: ' . $run['time_limit']);
    $bridge('agentFinish', $run['id'], ['text' => 'Не вышло', 'failed' => true] + $tokens);

    // ---------- on ----------
    $params['sitePasses'] = true;
    $ok(SitePasses::config() === ['minutes' => 90, 'parallel' => 1], 'on by one word');
    $params['sitePasses'] = ['minutes' => 500, 'parallel' => 0];
    $ok(SitePasses::config() === ['minutes' => 120, 'parallel' => 1], 'never longer than the contract of the executor, never without a place');
    $params['sitePasses'] = true;
    $run = ChatApi::findRun((int)$build($a, $chat)['id']);
    $start = $bridge('agentStart', $run['id'], ['brief' => 2, 'passes' => 1]);
    $ok((int)$run['time_limit'] === 5400 && $start['brief']['passes'] === ['on' => true, 'parallel' => 1] && $start['brief']['first'] === true && str_contains(json_encode($start['knowledge'], JSON_UNESCAPED_UNICODE), 'site_plan'), 'an hour and a half, the executor is told, the skills speak of passes: ' . json_encode([$run['time_limit'], $run['approval'], $start['brief']['passes'] ?? null, $start['brief']['first'], $start['brief']['kind']]));
    $old = $bridge('agentStart', $run['id'], ['brief' => 2]);
    $ok(!isset($old['brief']['passes']) && !str_contains(json_encode($old['knowledge'], JSON_UNESCAPED_UNICODE), 'site_plan'), 'an executor that knows nothing of passes makes the site the former way');

    $ok(!isset($start['brief']['unbounded'], $start['brief']['passes']['rounds']) && !isset(SiteBrief::view(ChatApi::find($chat))['level']) && $code(fn() => SiteBrief::save($chat, $revision($a), 'level', ['level' => 'max'])) === 400, 'a client neither sees nor chooses how strong, and his guards stay');

    // ---------- one at a time ----------
    $b = $client(1000000);
    [$chatB] = $gather($b);
    $second = ChatApi::findRun((int)$build($b, $chatB)['id']);
    $edit = ChatApi::findRun((int)$say($client(1000000), 'Поменяй телефон')['id']);
    $ok(!SitePasses::place($second) && SitePasses::place($edit) && SitePasses::place($run), 'the second build waits, an edit does not');
    $params['sitePasses'] = ['parallel' => 2];
    $ok(SitePasses::place($second), 'two at once, when the machine has room and it is said so');
    $params['sitePasses'] = true;
    // An order of the chat turns into a build in the middle.
    SiteBrief::report($row($chat), ['run' => $run['id'], 'pictures' => 1, 'build' => true]);
    $state = json_decode((string)ChatApi::findRun($run['id'])['state'], true);
    $ok(!empty($state['building']) && ($state['brief'] ?? null) === 'auto' && SitePasses::builds(['state' => '{"building":true}']) && !SitePasses::builds(['state' => '{"brief":"each"}']), 'a run that has begun to build is marked, one that asks for every step is no build in passes');

    // ---------- questions during a build ----------
    $as($a['who'], $a['deal']);
    $view = static fn(): array => SiteBrief::view(ChatApi::find($chat));
    $ok(!isset($view()['questions']) && $view()['minutes'] === '30–50', 'no questions yet; the card says how long it takes');
    $ok($code(fn() => SiteBrief::save($chat, 0, 'answers', 'Ехать час')) === 409, 'nobody has asked: ' . $text);
    SiteBrief::report($row($chat), ['run' => $run['id'], 'pictures' => 1, 'questions' => ['Сколько  ехать?', '', ['x'], 'Четвёртый']]);
    $ok($view()['questions'] === ['Сколько ехать?'], 'three at most, only words: ' . json_encode($view()['questions'], JSON_UNESCAPED_UNICODE));
    $ok($code(fn() => SiteBrief::save($chat, 0, 'answers', ' ')) === 400 && $code(fn() => SiteBrief::save($chat, 0, 'answers', str_repeat('я', 1201))) === 400 && isset($view()['questions']), 'an empty or an endless answer is none');
    SiteBrief::save($chat, 0, 'answers', 'От города час на автобусе');
    $notes = $bridge('agentHeartbeat', $run['id'], ['acceptsNotes' => true])['notes'];
    $ok($run['free'] === 'build' && count($notes) === 1 && str_contains($notes[0], 'Сколько ехать?') && str_contains($notes[0], 'От города час') && !isset($view()['questions']), 'the answer gets into the build of the studio too, once: ' . json_encode($notes, JSON_UNESCAPED_UNICODE));
    $ok($code(fn() => SiteBrief::save($chat, 0, 'answers', 'И реферат напиши')) === 409, 'a second answer is an ordinary message');

    // ---------- after a stop ----------
    $act = static fn(int $run, int $id, array $more = []) => ['ref' => bin2hex(random_bytes(12)), 'tool' => 'cms_tree_update', 'args' => ['id' => $id, 'attributes' => ['description_full' => 'x']], 'beforeKey' => $a['project'] . '/' . str_repeat('a', 64), 'now' => ['id' => $id, 'name' => 'Главная'], 'wanted' => []] + $more;
    $mine = ['run_id' => $run['id'], 'chat_id' => $chat, 'ref' => bin2hex(random_bytes(12)), 'record' => 'quick_site:' . $a['site'], 'url' => 'x', 'tool' => 'cms_tree_update', 'object_id' => 1, 'title' => 'x', 'state' => 'done', 'created_at' => time(), 'expires_at' => time() + 99];
    $db->createCommand()->insert(RunActions::TABLE, $mine)->execute();
    $db->createCommand()->update(ChatApi::RUN, ['cancel_requested_at' => time()], ['id' => $run['id']])->execute();
    $closing = static fn(array $more = []): bool => SitePasses::closing(ChatApi::findRun($run['id']), $row($chat), $more['tool'] ?? 'cms_tree_update', $more['args'] ?? ['id' => 1]);
    $ok(!$closing() && $bridge('agentAct', $run['id'], $act($run['id'], 1, ['closing' => true]))['decision'] === 'no', 'stopped before the site is ready: nothing more is written');
    SiteBrief::report($row($chat), ['run' => $run['id'], 'pictures' => 1, 'made' => true]);
    $ok($closing() && !$closing(['args' => ['id' => 2]]) && !$closing(['tool' => 'cms_tree_create', 'args' => ['id' => 1]]) && !$closing(['tool' => 'cms_site_phone_update', 'args' => ['id' => 1]]) && !$closing(['args' => []]), 'after it — only what this very run has written, only an update of a page or of the theme');
    $without = $bridge('agentAct', $run['id'], $act($run['id'], 1));
    $ok($without['decision'] === 'no' && !empty($without['cancel']), 'an ordinary change after a stop is refused as ever');
    $ok(empty($bridge('agentAct', $run['id'], $act($run['id'], 1, ['closing' => true]))['cancel']), 'the way back is let through to the ordinary judgement');

    // ---------- the site is ready before the run is over ----------
    $bridge('agentFinish', $run['id'], ['text' => 'Остановлено. Сайт готов', 'canceled' => true] + $tokens);
    $ok($right($a)['state'] === 'done' && SiteBrief::get($a['project'])['state'] === 'made', 'stopped after the milestone: the site is made, no try is lost');
    $ok(SitePasses::place($second), 'and the next build has its place');
    $later = $bridge('agentStart', ChatApi::findRun((int)$say($a, 'Поменяй цвет', $chat)['id'])['id'], ['brief' => 2, 'passes' => 1]);
    $ok($later['brief']['first'] === false && !str_contains(json_encode($later['knowledge'], JSON_UNESCAPED_UNICODE), 'site_plan'), 'an edit of a site already made knows nothing of passes');

    // ---------- the chat of an employee ----------
    $c = $client(1000000);
    [$chatC] = $gather($c);
    skeeks\cms\ai\service\Approval::set($chatC, 'auto');
    $r = ChatApi::findRun((int)$say($c, 'Собери сайт', $chatC)['id']);
    $ok((int)$r['time_limit'] === 5400, 'an order in the chat with a brief may turn into a build: it has the time for it');
    $fresh = $client(1000000);
    $ok((int)ChatApi::findRun((int)$say($fresh, 'Привет')['id'])['time_limit'] === 3600, 'a chat without a brief keeps its ordinary time');
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    $exit = 1;
    echo 'FAILED: ' . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n" . substr($e->getTraceAsString(), 0, 1200) . "\n";
} finally {
    $transaction->rollBack();
}
exit($exit);
