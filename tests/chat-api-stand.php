<?php
/**
 * SkeekS AI chat API in process on the local stand: a repeated message with the same client key
 * gives the same run (also the first message of a new chat, whose ID the client does not know
 * yet), one queued job per run, and a chat busy with a run refuses a second message.
 *
 * The queue is replaced by a counter: no job reaches the worker, the executor or an engine.
 * Everything is written in one transaction that is rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/chat-api-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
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
Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne(1));
if (!AiAccess::configured() || !in_array('codex', ChatApi::engines(1), true)) {
    throw new RuntimeException('User 1 needs SkeekS AI with the codex engine on this stand (params cmsAi, rbac/init).');
}

// The queue: counts pushes, never delivers.
$queue = new class {
    public array $pushed = [];
    public function push(string $type, array $payload, array $options = []): object
    {
        $this->pushed[] = [$type, $payload];
        return (object)['id' => 990000000 + count($this->pushed)];
    }
    public function cancel($job, $userId = null): void
    {
    }
};
Yii::$app->set('jobs', $queue);

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
// A profile switched on in params without rbac/init: the administrator is told what to run, nobody can choose it.
$params = &Yii::$app->params['cmsAi'];
$savedEngines = $params['engines'];
$params['engines'] = array_merge(AiAccess::engineKeys(), ['zz-no-permission']);
$notice = (string)ChatApi::setupNotice();
$offered = ChatApi::engines(1);
$params['engines'] = $savedEngines;
if (!str_contains($notice, '(zz-no-permission)') || !str_contains($notice, 'rbac/init') || in_array('zz-no-permission', $offered, true)
    || ChatApi::setupNotice() !== null || !in_array('setupNotice', array_keys(ChatApi::chat(null, 990000001)), true)) {
    throw new RuntimeException('FAILED: a profile without its permission is not named to the administrator with rbac/init (or is offered, or a note shows without it).');
}
echo "ok — a profile without its permission: the administrator reads «rbac/init», nobody is offered it\n";
$checks = 0;
// The executor's test engine is never offered: only the explicit switch cmsAi.testEngine (a stand set up for checks) lists it.
$plain = AiAccess::engineKeys(['cmsAi' => ['engines' => ['codex', 'test', 'test-x', 'tester']]]);
$switched = AiAccess::engineKeys(['cmsAi' => ['engines' => ['codex', 'test', 'test-x'], 'testEngine' => true]]);
$params['engines'] = array_merge($savedEngines, ['test']);
$offeredWithTest = ChatApi::engines(1);
$params['engines'] = $savedEngines;
if ($plain !== ['codex', 'tester'] || $switched !== ['codex', 'test', 'test-x'] || in_array('test', $offeredWithTest, true)) {
    throw new RuntimeException('FAILED: the test engine is offered without the switch cmsAi.testEngine (or hidden with it).');
}
echo "ok — the test engine is not offered without the explicit switch cmsAi.testEngine\n";
$checks++;
$fail = static function (string $what) {
    throw new RuntimeException($what);
};
$exit = 0;
try {
    $key = 'idempotency-' . bin2hex(random_bytes(8));
    $first = ChatApi::send(['message' => 'Проверка повтора', 'clientKey' => $key, 'engine' => 'codex'], []);
    $again = ChatApi::send(['message' => 'Проверка повтора', 'clientKey' => $key, 'engine' => 'codex'], []);
    $checks += 2;
    if ($again['id'] !== $first['id'] || $again['chatId'] !== $first['chatId']) {
        $fail('A repeated first message created a second run or chat.');
    }
    $chatId = $first['chatId'];
    $chats = (int)(new Query())->from(ChatApi::CHAT)->where(['owner_id' => 1, 'title' => 'Проверка повтора'])->count();
    $runs = (int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $chatId])->count();
    $messages = (int)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chatId])->count();
    $checks += 4;
    if ($chats !== 1 || $runs !== 1 || $messages !== 1 || count($queue->pushed) !== 1) {
        $fail("First message: chats $chats, runs $runs, messages $messages, jobs " . count($queue->pushed) . ' (expected 1 each).');
    }
    if ($queue->pushed[0] !== [ChatApi::JOB_TYPE, ['run' => $first['id']]]) {
        $fail('The run was not queued as ' . ChatApi::JOB_TYPE . '.');
    }
    $checks++;

    // The same key with the chat ID (the client knew it): still the same run.
    $withChat = ChatApi::send(['chatId' => $chatId, 'message' => 'Проверка повтора', 'clientKey' => $key], []);
    $checks++;
    if ($withChat['id'] !== $first['id'] || count($queue->pushed) !== 1) {
        $fail('A repeated message with the chat ID created a second run.');
    }

    // Another message while the run is queued: refused, nothing written.
    try {
        ChatApi::send(['chatId' => $chatId, 'message' => 'Второе', 'clientKey' => 'second-' . bin2hex(random_bytes(8))], []);
        $fail('A second message was accepted while the chat is busy.');
    } catch (yii\web\ConflictHttpException $expected) {
        $checks++;
    }

    // After the run: a new key gives a new run, its repeat the same one.
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => $first['id']])->execute();
    $key2 = 'idempotency-' . bin2hex(random_bytes(8));
    $next = ChatApi::send(['chatId' => $chatId, 'message' => 'Следующее', 'clientKey' => $key2], []);
    $nextAgain = ChatApi::send(['chatId' => $chatId, 'message' => 'Следующее', 'clientKey' => $key2], []);
    $checks += 2;
    if ($next['id'] === $first['id'] || $nextAgain['id'] !== $next['id'] || count($queue->pushed) !== 2
        || (int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $chatId])->count() !== 2) {
        $fail('The next message: expected one new run and one new job.');
    }

    // The same client key in another new chat of the same employee: the earlier run, no new chat.
    $elsewhere = ChatApi::send(['message' => 'Другой чат', 'clientKey' => $key, 'engine' => 'codex'], []);
    $checks++;
    if ($elsewhere['id'] !== $first['id'] || count($queue->pushed) !== 2) {
        $fail('A reused client key started another chat.');
    }

    // An engine the installation does not offer: refused before anything is written.
    try {
        ChatApi::send(['message' => 'x', 'clientKey' => 'engine-' . bin2hex(random_bytes(8)), 'engine' => 'no-such-engine'], []);
        $fail('An unknown engine was accepted.');
    } catch (yii\web\ForbiddenHttpException $expected) {
        $checks++;
    }
    echo "OK: $checks checks — repeated message, repeated first message, one job per run, busy chat, unknown engine, the test engine hidden.\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
}
exit($exit);
