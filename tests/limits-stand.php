<?php
/**
 * Usage limits of SkeekS AI (UsageLimits, step З4) in process on the local stand: runs and tokens per day and month,
 * of the employee and of the project, runs at once; the refusal text with the reset; a refused order writes nothing;
 * a repeated accepted message and a confirmation are never refused; the window and «Расход» show the limits.
 *
 * Limits are set relative to what the stand database already holds (a copy of production), so earlier runs do not
 * break the check. The queue is replaced by a counter; everything is written in one transaction that is rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/limits-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\UsageLimits;
use yii\db\Query;
use yii\web\TooManyRequestsHttpException;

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
$site = (int)Yii::$app->skeeks->site->id;
$params = &Yii::$app->params['cmsAi'];
$saved = $params['limits'] ?? null;
$setLimits = static function (array $limits) use (&$params) {
    $params['limits'] = $limits;
};
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks) {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
};
$key = static fn() => 'limits-' . bin2hex(random_bytes(10));
$refused = static function (callable $call): ?string {
    try {
        $call();
    } catch (TooManyRequestsHttpException $e) {
        return $e->getMessage();
    }
    return null;
};
$finishAll = static function () use ($db) {
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()],
        ['status' => ChatApi::ACTIVE, 'created_by' => 1])->execute();
};
$count = static fn(string $table) => (int)(new Query())->from($table)->count();

$transaction = $db->beginTransaction();
$exit = 0;
try {
    // No limits: nothing is counted, nothing refused.
    $setLimits([]);
    $ok(UsageLimits::config() === [] && UsageLimits::state($site, 1) === [] && UsageLimits::refusal($site, 1) === null, 'without cmsAi.limits nothing is limited');
    $ok(UsageLimits::config(['cmsAi' => ['limits' => ['user' => ['runsPerDay' => 0, 'tokensPerDay' => '', 'parallel' => -1, 'runsPerMonth' => '5']]]])
        === ['user' => ['runsPerMonth' => 5]], 'zero, empty and negative values switch a limit off');
    $finishAll();

    // Runs of the employee per day: the limit is what is already used today plus two.
    $periods = UsageLimits::periods();
    $today = static fn() => (int)(new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')
        ->where(['c.site_id' => $site, 'r.created_by' => 1])->andWhere(['>=', 'r.created_at', $periods['day']['since']])->count();
    $setLimits(['user' => ['runsPerDay' => $today() + 2]]);
    $firstKey = $key();
    $first = ChatApi::send(['message' => 'Лимит: первое', 'clientKey' => $firstKey, 'engine' => 'codex'], []);
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => $first['id']])->execute();
    $second = ChatApi::send(['chatId' => $first['chatId'], 'message' => 'Лимит: второе', 'clientKey' => $key()], []);
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => $second['id']])->execute();
    $ok(count($queue->pushed) === 2, 'two orders within the limit are queued');

    $before = [$count(ChatApi::CHAT), $count(ChatApi::MESSAGE), $count(ChatApi::RUN), count($queue->pushed)];
    $text = $refused(fn() => ChatApi::send(['message' => 'Лимит: третье', 'clientKey' => $key(), 'engine' => 'codex'], []));
    $ok($text !== null, 'the third order of the day is refused (new chat)');
    $ok(str_contains($text, 'Ваш лимит SkeekS AI на сегодня исчерпан') && str_contains($text, 'поручений ' . ($today()) . ' из ' . $today())
        && str_contains($text, 'Сброс завтра в 00:00') && str_contains($text, 'доработают'), 'the refusal says which limit, how much and when it resets: ' . $text);
    $ok($refused(fn() => ChatApi::send(['chatId' => $first['chatId'], 'message' => 'Лимит: третье', 'clientKey' => $key()], [])) !== null,
        'the third order is refused in an existing chat too');
    $ok($before === [$count(ChatApi::CHAT), $count(ChatApi::MESSAGE), $count(ChatApi::RUN), count($queue->pushed)],
        'a refused order writes no chat, message, run or job');

    // A repeated accepted message (the client lost the answer) gets its run, never the refusal.
    $again = ChatApi::send(['message' => 'Лимит: первое', 'clientKey' => $firstKey, 'engine' => 'codex'], []);
    $ok($again['id'] === $first['id'], 'a repeat of an accepted message returns its run while the limit is spent');

    // A confirmation of an action shown in the chat continues an accepted order: not refused.
    $pendingId = bin2hex(random_bytes(8));
    $db->createCommand()->update(ChatApi::CHAT, ['pending' => json_encode(['id' => $pendingId, 'tool' => 'cms_task_create', 'args' => []])],
        ['id' => $first['chatId']])->execute();
    $confirmed = ChatApi::confirm($first['chatId'], $pendingId);
    $ok(in_array($confirmed['status'], ChatApi::ACTIVE, true), 'a confirmation is accepted while the limit is spent');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => $confirmed['id']])->execute();

    // The window says it before the employee writes; «Расход» shows the limit spent.
    $state = ChatApi::chat($first['chatId']);
    $ok(str_contains((string)$state['limitNotice'], 'исчерпан'), 'the chat state carries the notice of a spent limit');
    $ok(str_contains((string)ChatApi::chat(null)['limitNotice'], 'исчерпан'), 'a new chat carries the notice too');
    $usage = ChatApi::usage($first['chatId']);
    $item = $usage['limits'][0] ?? [];
    $ok(($item['key'] ?? '') === 'runsPerDay' && $item['spent'] === true && $item['used'] === $today() && $item['title'] === 'Мои поручения за сегодня'
        && $item['resetText'] === 'завтра в 00:00', '«Расход» lists the limit with its use and reset');
    $byUser = array_column($usage['limitsByUser'] ?? [], 'items', 'user');
    $ok($byUser !== [] && in_array(true, array_column(array_merge(...array_values($byUser)), 'spent'), true),
        'an administrator sees employees against the employee limits');

    // A run of yesterday counts for the month, not for the day.
    $db->createCommand()->update(ChatApi::RUN, ['created_at' => $periods['day']['since'] - 60], ['id' => [$first['id'], $second['id'], $confirmed['id']]])->execute();
    $ok(UsageLimits::refusal($site, 1) === null || $periods['day']['since'] === $periods['month']['since'], 'yesterday\'s runs do not count for today');

    // Tokens: input without the cache plus output.
    $db->createCommand()->update(ChatApi::RUN, ['tokens_input' => 1500000, 'tokens_cached' => 1000000, 'tokens_output' => 400000],
        ['id' => $second['id']])->execute();
    $db->createCommand()->update(ChatApi::RUN, ['created_at' => time()], ['id' => $second['id']])->execute();
    $tokensToday = static fn() => (int)(new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')
        ->where(['c.site_id' => $site, 'r.created_by' => 1])->andWhere(['>=', 'r.created_at', $periods['day']['since']])
        ->sum('GREATEST(0, r.tokens_input - r.tokens_cached) + r.tokens_output');
    $base = $tokensToday() - 900000;
    $setLimits(['user' => ['tokensPerDay' => $base + 1000000]]);
    $ok(UsageLimits::refusal($site, 1) === null, '900 thousand tokens without the cache are under a limit of a million more (the cache is not counted)');
    $db->createCommand()->update(ChatApi::RUN, ['tokens_output' => 600000], ['id' => $second['id']])->execute();
    $text = (string)UsageLimits::refusal($site, 1);
    $ok(str_contains($text, 'токенов') && str_contains($text, 'на сегодня'), 'a spent token limit is refused with tokens in the text: ' . $text);

    // Runs at once.
    $setLimits(['user' => ['parallel' => 1]]);
    $finishAll();
    $busy = ChatApi::send(['message' => 'Лимит: долгое', 'clientKey' => $key(), 'engine' => 'codex'], []);
    $text = $refused(fn() => ChatApi::send(['message' => 'Лимит: ещё одно', 'clientKey' => $key(), 'engine' => 'codex'], []));
    $ok($text !== null && str_contains($text, 'предел одновременных (1)'), 'a second order at once is refused: ' . $text);
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => $busy['id']])->execute();
    $ok(UsageLimits::refusal($site, 1) === null, 'after the run ends a new order is accepted');

    // The project (site) per month, for every employee of the site.
    $month = (int)(new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')
        ->where(['c.site_id' => $site])->andWhere(['>=', 'r.created_at', $periods['month']['since']])->count();
    $setLimits(['project' => ['runsPerMonth' => $month]]);
    $text = $refused(fn() => ChatApi::send(['message' => 'Лимит проекта', 'clientKey' => $key(), 'engine' => 'codex'], []));
    $expectedReset = UsageLimits::resetText($periods['month']['reset']);
    $ok($text !== null && str_contains($text, 'Лимит SkeekS AI для этого сайта на этот месяц исчерпан') && str_contains($text, 'Сброс ' . $expectedReset),
        'the project limit of the month is refused with the reset day: ' . $text);
    $ok(UsageLimits::resetText((int)strtotime('2027-01-01 00:00:00'), (int)strtotime('2026-12-20 12:00:00')) === '1 января в 00:00'
        && UsageLimits::resetText((int)strtotime('2026-12-21 00:00:00'), (int)strtotime('2026-12-20 12:00:00')) === 'завтра в 00:00', 'reset texts');
    $ok(UsageLimits::tokens(950) === '950' && UsageLimits::tokens(12400) === '12 тыс.' && UsageLimits::tokens(1250000) === '1,3 млн'
        && UsageLimits::tokens(5000000) === '5 млн', 'token numbers for people');
    echo "OK: $checks checks — limits off, runs per day, refusal text and reset, nothing written on refusal, repeat and confirmation pass, "
        . "window notice and «Расход», yesterday, tokens without the cache, runs at once, project per month.\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
    $params['limits'] = $saved;
}
exit($exit);
