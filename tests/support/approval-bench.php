<?php
/**
 * The bench of the checks of changes of a site (approval-stand.php, revert-stand.php): the application of the stand, an executor and
 * a platform that are test doubles, helpers. Included in the scope of the program; everything is written in its one transaction.
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\Approval;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\ProjectTargets;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunActions;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\RunCredentials;
use skeeks\cms\ai\service\RunTargets;
use skeeks\cms\ai\service\StorageSync;
use skeeks\cms\ai\service\TargetKind;
use skeeks\cms\job\models\CmsJobRun;
use yii\db\Query;

if (getenv('SKEEKS_AI_TEST') !== 'local') {
    throw new RuntimeException('Set SKEEKS_AI_TEST=local.');
}
define('ROOT_DIR', '/app');
require ROOT_DIR . '/vendor/skeeks/cms/bootstrap.php';
if (!defined('SKEEKS_LOCAL_STAND') || SKEEKS_LOCAL_STAND !== true) {
    throw new RuntimeException('Local stand required.');
}
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [
    Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-' . ENV, 'params', 'params-web-' . ENV),
], 'params-web-' . ENV);
$settings = $config->get($config->has('web-' . ENV) ? 'web-' . ENV : 'web');
$settings['components']['request']['scriptFile'] = '/app/frontend/web/index.php';
$settings['components']['request']['scriptUrl'] = '/index.php';
$settings['components']['request']['hostInfo'] = 'http://localhost:8080';
$settings['components']['user']['enableSession'] = false;
new yii\web\Application($settings);
Yii::$app->errorHandler->unregister();
$as = static function (int $user): void {
    Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne($user));
};
$as(1);
if (!AiAccess::configured() || !in_array('codex', ChatApi::engines(1), true)) {
    throw new RuntimeException('User 1 needs SkeekS AI with the codex engine on this stand (params cmsAi, rbac/init).');
}
require_once __DIR__ . '/site-kind.php';
Yii::$app->params['cmsAiTargets'] = ['kinds' => ['quick_site' => ['class' => TestSiteTarget::class], 'gone_kind' => false]];

// ---------- a fake executor that keeps what it is given ----------
$dir = sys_get_temp_dir() . '/skeeks-ai-approval-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
file_put_contents("$dir/router.php", <<<'PHP'
<?php
$dir = getenv('FAKE_DIR');
$mode = (string)@file_get_contents("$dir/mode");
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['state' => 'unknown']); return true; }
file_put_contents("$dir/log.jsonl", json_encode(['bearer' => substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', 7), 'body' => json_decode((string)file_get_contents('php://input'), true)]) . "\n", FILE_APPEND);
if ($mode === 'old') { http_response_code(400); echo json_encode(['error' => 'Неподдерживаемая версия договора: 3']); return true; }
http_response_code(202);
echo '{"accepted":true}';
return true;
PHP);
$port = 18797;
$server = proc_open(['php', '-S', "127.0.0.1:$port", "$dir/router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_DIR' => $dir, 'PATH' => getenv('PATH')]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$params = &Yii::$app->params['cmsAi'];
$params['executorUrl'] = "http://127.0.0.1:$port";
$params['runTiming'] = ['observeSeconds' => 3600];
$params['limits'] = [];
$params['units'] = ['enabled' => false];
$params['siteApproval'] = true;
// Operations on folders (the trash of a project) are not the subject here.
ExecutorClient::$transport = static function (string $method, string $path): array {
    $data = str_ends_with($path, '/trash') && $method === 'POST' ? ['state' => 'trashed', 'trash' => ['id' => '1-' . time() . '000', 'trashedAt' => time() * 1000, 'purgeAt' => (time() + 86400) * 1000, 'chats' => [], 'bytes' => 0]]
        : (str_starts_with($path, '/trash') ? ['items' => []] : ['state' => 'moved']);
    return [200, ['content-type' => 'application/json'], json_encode($data)];
};
$log = static fn(): array => is_file("$dir/log.jsonl") ? array_map(static fn($l) => json_decode($l, true), file("$dir/log.jsonl", FILE_IGNORE_NEW_LINES)) : [];
$mode = static fn(string $m) => file_put_contents("$dir/mode", $m);

$db = Yii::$app->db;
$auth = Yii::$app->authManager;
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
$run = static fn(int $id): array => ChatApi::findRun($id);
$keys = static fn(int $run): array => (new Query())->from(RunTargets::TABLE)->where(['run_id' => $run])->orderBy('id')->all();
$perform = static function (int $job) use ($db): string {
    $db->createCommand()->update('{{%cms_job_run}}', ['available_at' => time() - 1], ['id' => $job])->execute();
    return (string)Yii::$app->jobRunner->execute($job);
};
$execute = static fn(int $id): string => $perform((int)$run($id)['job_run_id']);
/** Jobs that withdraw the keys of a run, the latest first. */
$revokeJobs = static fn(int $id): array => array_values(array_filter(CmsJobRun::find()->where(['job_type' => RunTargets::JOB_TYPE])->orderBy(['id' => SORT_DESC])->limit(50)->all(), static fn($j) => (int)($j->getPayload()['run'] ?? 0) === $id));
$bridge = static function (string $op, int $id, array $fields = []) use ($run): array {
    $r = $run($id);
    ChatApi::lock((int)$r['chat_id']);
    return RunBridge::handle($op, (new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->one(), $fields + ['run' => $id, 'lease' => $r['lease']]);
};
$send = static fn(array $data): int => (int)ChatApi::send($data + ['message' => 'Поправь сайт', 'clientKey' => 'approval-' . bin2hex(random_bytes(8)), 'engine' => 'codex'], [])['id'];
$last = static fn(int $id): string => (string)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $run($id)['chat_id'], 'role' => 'assistant'])->orderBy(['id' => SORT_DESC])->select('text')->scalar();
$finish = static function (int $id, array $answer = []) use ($bridge): array {
    $bridge('agentStart', $id);
    return $bridge('agentFinish', $id, $answer + ['text' => 'Ответ.']);
};
$exit = 0;
/** The bridge as the executor calls it: over the controller, with the link key of the latest hand-over. */
$store = static function (string $op, int $id, array $fields = []) use ($run, $log): array {
    $r = $run($id);
    $request = Yii::$app->request;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $link = array_values(array_filter($log(), static fn($l) => $l['body']['run'] === $id));
    $request->headers->set('X-Skeeks-AI-Bridge', AiAccess::bridgeKey());
    $request->headers->set('Authorization', 'Bearer ' . end($link)['bearer']);
    $request->setRawBody(json_encode($fields + ['op' => $op, 'id' => (int)$r['chat_id'], 'run' => $id, 'lease' => $r['lease']]));
    $answer = (new skeeks\cms\ai\ChatStoreController('ai-chat-store', Yii::$app))->actionIndex();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    return json_decode(json_encode($answer), true);
};
$row = static fn(int $chat): array => (new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->one();
$events = static fn(int $id): string => implode(' | ', (new Query())->from(ChatApi::EVENT)->where(['run_id' => $id])->select('text')->orderBy('id')->column());
$sha = static fn(string $seed): string => hash('sha256', $seed);
$n = 0;
$act = static function (int $id, array $more = []) use ($bridge, &$n, $run, $row): array {
    $project = (int)$row((int)$run($id)['chat_id'])['ai_project_id'];
    return $bridge('agentAct', $id, $more + ['ref' => $ref = 'act-' . str_pad((string)++$n, 16, '0', STR_PAD_LEFT), 'tool' => 'cms_tree_update', 'args' => ['id' => 2, 'attributes' => ['description_full' => 'x']],
        'now' => ['id' => 2, 'name' => 'О нас'], 'beforeKey' => $project . '/' . hash('sha256', $ref), 'wanted' => ['description_full' => str_repeat('a', 32)]]) + ['ref' => $ref];
};
$acted = static fn(int $id, string $ref, string $state = 'done', array $more = []): array => $bridge('agentActed', $id, $more + ['ref' => $ref, 'state' => $state, 'object' => 2, 'path' => '/about', 'result' => ['description_full' => str_repeat('a', 32)]]);
$action = static fn(string $ref): array => (new Query())->from(RunActions::TABLE)->where(['ref' => $ref])->one() ?: [];
