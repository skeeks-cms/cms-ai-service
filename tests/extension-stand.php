<?php
/**
 * SkeekS AI and packages that extend it (Extension, RunWork; README, «Расширения»), in process on the local stand, in a transaction that is rolled back. First without any: every
 * question has the answer of an ordinary run, there is no operation, block, application or word of anybody else. Then with a test one: what it adds is there and its rights are
 * asked where they should be.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/extension-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\Approval;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientSite;
use skeeks\cms\ai\service\controllers\ClientApiController;
use skeeks\cms\ai\service\Extension;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\RunCredentials;
use skeeks\cms\ai\service\RunWork;
use skeeks\cms\ai\service\Skills;
use skeeks\cms\ai\service\TargetKind;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

/** One more part of SkeekS AI, of a package this one has never heard of. */
final class AddedPart extends Extension
{
    public static array $asked = [];

    public function operations(): array
    {
        return ['added-guest' => ['POST', self::SITE, static function (?string $authorization, callable $body): array {
            self::$asked[] = [$authorization];
            if ($authorization !== 'Basic good') {
                throw new yii\web\UnauthorizedHttpException('Нет.');
            }
            return ['got' => $body()];
        }], 'added-mine' => ['GET', self::PERSON, static fn(array $data): array => ['person' => (int)Yii::$app->user->id]]];
    }

    public function panel(): array
    {
        return ['POST api/added' => static fn(array $data): array => $data];
    }

    public function apps(): array
    {
        return ['added-site' => ['name' => 'Added', 'operations' => ['added-mine']]];
    }

    public function closesCrm(int $project): bool
    {
        return $project === 77;
    }

    public function handed(string $record): bool
    {
        return $record === 'quick_site:2';
    }

    public function work(): ?RunWork
    {
        return new class extends RunWork {
            public function view(array $chat): ?array
            {
                return ['rows' => []];
            }
        };
    }
}

/** A site being made. */
final class AddedSite extends TargetKind
{
    public function describe(int $id, int $user): ?array
    {
        return ['name' => "Сайт $id", 'url' => "https://s$id.example", 'address' => "https://s$id.sites.example", 'card' => null, 'state' => self::READY, 'status' => 'Работает', 'reason' => null, 'development' => true];
    }

    public function issue(int $id, int $seconds, string $ref): array
    {
        return ['key' => 'k', 'expires_at' => time() + $seconds];
    }

    public function revoke(int $id, string $ref): void
    {
    }
}

$checks = 0;
$ok = static function (bool $condition, string $what, $more = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ($more === null ? '' : ' ' . json_encode($more, JSON_UNESCAPED_UNICODE)));
    }
    echo 'ok ' . ++$checks . " — $what\n";
};
/** The interface of clients with a body and a header, past the network. */
$call = static function (string $op, string $method, ?string $authorization, string $body = '{}'): array {
    $_SERVER['REQUEST_METHOD'] = $method;
    Yii::$app->set('request', ['class' => yii\web\Request::class, 'cookieValidationKey' => 'x', 'enableCsrfValidation' => false, 'rawBody' => $body, 'hostInfo' => 'http://localhost:8080', 'scriptUrl' => '/index.php', 'scriptFile' => '/app/frontend/web/index.php']);
    $authorization === null || Yii::$app->request->headers->set('Authorization', $authorization);
    Yii::$app->set('response', ['class' => yii\web\Response::class]);
    $answer = (new ClientApiController('ai-client', Yii::$app))->actionIndex($op);
    return [Yii::$app->response->statusCode, $answer];
};
$transaction = $db->beginTransaction();
$exit = 0;
try {
    Yii::$app->params['cmsAiTargets'] = ['kinds' => ['quick_site' => ['class' => AddedSite::class]]];
    $params['siteApproval'] = true;

    // ---------- nobody extends it ----------
    Yii::$app->params['cmsAiExtensions'] = [];
    $as(1);
    $work = RunWork::get();
    $run = ['id' => 1, 'chat_id' => 1, 'free' => null, 'state' => '{}', 'space_deal_id' => null];
    $ok(Extension::all() === [] && get_class($work) === RunWork::class, 'no extension: the ordinary answers');
    $ok([$work->view([]), $work->steps(1, 1), $work->covers(1, null, true), $work->begin(1, null), $work->talk(1, null), $work->engine(), $work->engineOf(1), $work->inherited(1, []), $work->account(), $work->comment($run), $work->waits($run), $work->limits($run, []), $work->spent($run, ['input' => 9])]
        === [null, false, false, null, null, null, null, null, null, null, null, null, null] && $work->seconds([], true, true) === 0 && $work->settle($run, true, null) === $run && $work->signals($run, []) === [] && $work->stuck(1) === [] && $work->sweep() === [] && $work->settings(1) === []
        && $work->start($run, [], ['brief' => 2, 'passes' => 1, 'scripts' => 1], null) === ['brief' => null, 'mode' => [], 'scripts' => false], 'an ordinary order: nobody else pays, the engine and the time are its own, nothing is added');
    $ok(array_keys(ClientSite::apps()) === [ClientSite::CLIENT_ID] && $call('added-guest', 'POST', 'Basic good')[0] === 401 && $call('site-request', 'POST', 'Basic good')[0] === 401, 'the interface knows one site and no operation of anybody else');
    // The studio's own project here has no service to pay with.
    $params['units']['enabled'] = false;
    $project = Projects::create(['name' => 'Без расширений', 'target' => 'quick_site:1'])['id'];
    $sent = ChatApi::send(['message' => 'Поменяй заголовок', 'engine' => 'codex', 'model' => 'secret-fast', 'project' => $project, 'clientKey' => 'ext-' . bin2hex(random_bytes(9))], []);
    $row = ChatApi::findRun($sent['id']);
    $chat = (new Query())->from(ChatApi::CHAT)->where(['id' => $sent['chatId']])->one();
    $ok($row['free'] === null && (int)$row['time_limit'] === 3600 && $row['credential'] !== null && ChatApi::chat((int)$sent['chatId'])['brief'] === null, 'an order in a project with a site is written as any other');
    $db->createCommand()->update(ChatApi::RUN, ['lease' => str_repeat('p', 40), 'deliveries' => 1, 'delivered_at' => time(), 'contact_at' => time()], ['id' => $sent['id']])->execute();
    $bridge = static fn(string $op, array $more = []): array => RunBridge::handle($op, $chat, $more + ['run' => $sent['id'], 'lease' => str_repeat('p', 40)]);
    $start = $bridge('agentStart', ['brief' => 2, 'passes' => 1, 'scripts' => 1, 'skillFiles' => 1]);
    $names = array_column($start['knowledge']['skills'], 'name');
    $text = json_encode($start, JSON_UNESCAPED_UNICODE);
    $ok($start['brief'] === null && $start['free'] === null && $start['scripts'] === false && in_array('site-content', $names, true) && !str_contains($text, 'site_brief') && !str_contains($text, 'site_build'), 'the executor gets an ordinary order and the common skills', $names);
    $about = array_column(Skills::forRun(true, 'quick_site', 5), 'body', 'name');
    $ok(array_keys($about) === ['quick_site'] && !preg_match('/^\[[а-я ]+\] |site_brief|site_build|page_script/mu', $about['quick_site']), 'about the site itself it knows without a word of the ways somebody else makes it');
    try {
        $bridge('agentBrief', ['build' => true]);
        $refused = false;
    } catch (yii\web\BadRequestHttpException $e) {
        $refused = true;
    }
    $ok($refused && $bridge('agentHeartbeat', ['acceptsNotes' => true]) === ['cancel' => false, 'notes' => []], 'there is no brief to report, the other words are answered as ever');
    $bridge('agentFinish', ['text' => 'Готово', 'usage' => ['input' => 1000, 'cached' => 0, 'output' => 100, 'calls' => 1, 'tools' => 1, 'model' => 'secret-fast']]);
    $ok(ChatApi::findRun($sent['id'])['status'] === 'succeeded', 'and it is over as any other');

    // ---------- one does ----------
    $auto = static fn(): string => Approval::preset($project);
    $was = $auto();
    Yii::$app->params['cmsAiExtensions'] = ['kinds' => ['added' => ['class' => AddedPart::class], 'off' => false]];
    $ok(array_keys(Extension::all()) === ['added'] && $was === 'auto' && $auto() === 'auto' && ChatApi::chat((int)$sent['chatId'])['brief'] === ['rows' => []], 'its work is seen in the chat; one switched off by the project is not asked');
    $db->createCommand()->update('{{%cms_ai_project_target}}', ['record_id' => 2], ['ai_project_id' => $project])->execute();
    $ok($auto() === 'ask', 'a site it has given to the client is no more «в разработке»');
    $ok(RunCredentials::allowed(['space_deal_id' => null, 'approval' => null, 'ai_project_id' => 76]) && !RunCredentials::allowed(['space_deal_id' => null, 'approval' => null, 'ai_project_id' => 77]), 'the CRM is closed where it says so, and only there');
    $params['units']['enabled'] = true;
    AddedPart::$asked = [];
    [$bad] = $call('added-guest', 'POST', 'Basic bad', 'не JSON');
    [$status, $answer] = $call('added-guest', 'POST', 'Basic good', '{"a":1}');
    $ok($bad === 401 && $status === 200 && $answer === ['got' => ['a' => 1]] && $call('added-guest', 'GET', 'Basic good')[0] === 405, 'an operation of its site: the secret is asked before the body, POST only', [$bad, $status, $answer]);
    $ok($call('added-mine', 'GET', null)[0] === 401 && $call('added-mine', 'GET', 'Bearer x')[0] === 401 && $call('no-such', 'POST', null)[0] === 401, 'an operation of a person needs his key');
    $ok(ClientSite::apps()['added-site']['operations'] === ['added-mine'] && isset(Extension::merged('panel')['POST api/added']), 'its site and its operations of the window are listed');
} catch (Throwable $e) {
    echo get_class($e), ': ', $e->getMessage(), ' at ', basename($e->getFile()), ':', $e->getLine(), "\nFAILED\n";
    $exit = 1;
} finally {
    $transaction->rollBack();
}
echo $exit ? '' : "OK: $checks checks\n";
exit($exit);
