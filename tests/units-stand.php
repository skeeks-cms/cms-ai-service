<?php
/**
 * Units of SkeekS AI runs (RunUnits, step У2-1; platform-plan crm/ai-units.md, section 3) on the local stand:
 * the examples of section 3.4 to the unit, other models and the profile factor, exact rounding without overflow, a
 * model without a rate, the special cases of section 3.5 (not started, unsaved answer, no tokens — by time, an engine
 * that refused before its first call), units written by ChatApi::finish, the recalculation command gives the same,
 * units in ChatApi::usage next to tokens.
 *
 * The model catalog and the units params are set by the test; everything written goes into one transaction that is
 * rolled back. Needs the migration m261221_180000 on the stand database.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/units-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\RunUnits;
use skeeks\cms\ai\service\console\UnitsController;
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
if (Yii::$app->db->getTableSchema(ChatApi::RUN, true)->getColumn('units') === null) {
    throw new RuntimeException('Apply the migration m261221_180000 on the stand first.');
}
Yii::$app->set('jobs', new class {
    public int $n = 0;
    public function push(string $type, array $payload, array $options = []): object
    {
        return (object)['id' => 980000000 + ++$this->n];
    }
    public function cancel($job, $userId = null): void
    {
    }
});

$db = Yii::$app->db;
$params = &Yii::$app->params['cmsAi'];
$saved = [$params['models'] ?? null, $params['units'] ?? null, $params['limits'] ?? null];
$params['limits'] = [];
// The starting table of section 3.3 (rows the test needs), USD per million tokens = units per token.
$params['models'] = [
    'gpt-6.2-sol' => ['title' => 'GPT-6.2 Sol', 'engine' => 'codex', 'input' => 2, 'cached' => 0.1, 'output' => 10],
    'gpt-6.3-astra' => ['title' => 'GPT-6.3 Astra', 'engine' => 'codex', 'input' => 8, 'cached' => 0.4, 'output' => 40],
    'gpt-6.1-terra' => ['title' => 'GPT-6.1 Terra', 'engine' => 'codex', 'input' => 1, 'cached' => 0.05, 'output' => 5],
    'gpt-6-luna' => ['title' => 'GPT-6 Luna', 'engine' => 'codex', 'input' => 0.1, 'cached' => 0.01, 'output' => 0.5],
    'kimi-k3.1-pro' => ['title' => 'Kimi K3.1 Pro', 'engine' => 'claude-kimi', 'input' => 2, 'cached' => 0.2, 'output' => 10],
    'deepseek-v4.1-flash' => ['title' => 'DeepSeek V4.1 Flash', 'engine' => 'opencode', 'input' => 0.3, 'cached' => 0.006, 'output' => 1.2],
    'no-output-price' => ['title' => 'Без цены выхода', 'engine' => 'codex', 'input' => 1],
    'no-cached-price' => ['title' => 'Без цены кеша', 'engine' => 'codex', 'input' => 3, 'output' => 15],
];
$params['units'] = [];

$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks) {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
};
$units = static fn(string $model, int $in, int $cached, int $out, string $engine = 'codex')
    => RunUnits::tokenUnits($in, $cached, $out, RunUnits::rates($model), RunUnits::factor($engine));

$transaction = $db->beginTransaction();
$exit = 0;
try {
    // Section 3.4: today's measurements on the weights of GPT-6.2 Sol (2 / 0.1 / 10), exact and as the table rounds them.
    $examples = [
        ['short, lower', 50000, 95, 300, 12750, 13], ['short, middle', 60000, 85, 1000, 33100, 33], ['short, upper', 75000, 70, 1000, 60250, 60],
        ['long, lower', 145000, 90, 2000, 62050, 62], ['long, middle', 215000, 85, 6000, 142775, 143], ['long, upper', 290000, 80, 11000, 249200, 249],
    ];
    foreach ($examples as [$what, $in, $percent, $out, $exact, $thousands]) {
        $cached = intdiv($in * $percent, 100);
        $got = $units('gpt-6.2-sol', $in, $cached, $out);
        $ok($got === $exact && (int)round($got / 1000) === $thousands, "section 3.4, $what: $got units (expected $exact, ≈ $thousands тыс.)");
        // The same tasks on Astra cost four times more, on Terra half, on Luna a twentieth (section 3.4).
        $ok($units('gpt-6.3-astra', $in, $cached, $out) === 4 * $exact, "Astra is four times Sol: $what");
        $ok($units('gpt-6.1-terra', $in, $cached, $out) * 2 === $exact || $units('gpt-6.1-terra', $in, $cached, $out) === intdiv($exact + 1, 2),
            "Terra is half of Sol (rounded up): $what");
    }
    // Luna (0.1 / 0.01 / 0.5) is about a twentieth of Sol: its cache is a tenth of Sol's, not a twentieth.
    $ok($units('gpt-6-luna', 50000, 47500, 300) === 875, 'Luna, short question: 250 + 475 + 150 = 875 units');
    // Owner's example (section 3.1): 100 thousand tokens of a model at 3 USD — 300 thousand units, at 1 USD — 100 thousand.
    $ok($units('gpt-6.1-terra', 100000, 0, 0) === 100000 && RunUnits::tokenUnits(100000, 0, 0, ['input' => 3000000, 'cached' => 0, 'output' => 0], 1000000) === 300000,
        'the owner\'s example: 100 thousand tokens — 100 / 300 thousand units');

    // Rounding up once, fractions of a unit kept exactly; DeepSeek cache 0.006 per token.
    $ok($units('gpt-6-luna', 1, 0, 0) === 1 && $units('gpt-6-luna', 10, 0, 0) === 1 && $units('gpt-6-luna', 11, 0, 0) === 2, 'a fraction of a unit rounds up, once per run');
    $ok($units('deepseek-v4.1-flash', 1000, 1000, 0, 'opencode') === 6 && $units('deepseek-v4.1-flash', 1001, 1000, 1, 'opencode') === 8,
        'DeepSeek: 1000 cached tokens = 6 units; +1 input 0.3 +1 output 1.2 → 7.5 → 8');
    // A big run: no overflow, still exact (5 billion input tokens of Astra = 40 billion units).
    $ok($units('gpt-6.3-astra', 5000000000, 0, 0) === 40000000000 && $units('gpt-6.3-astra', 5000000000, 5000000000, 5000000000) === 202000000000,
        'billions of tokens are counted exactly');

    // The profile factor (params cmsAi.units.factors): by the profile, then by the engine key; 1 by default.
    $ok(RunUnits::factor('codex') === 1000000 && RunUnits::factor('claude-kimi') === 1000000, 'without factors the correction is 1');
    $params['units'] = ['factors' => ['claude' => 1.25, 'claude-kimi' => 1.15, 'codex' => 'x']];
    $ok(RunUnits::factor('claude-kimi') === 1150000 && RunUnits::factor('claude') === 1250000 && RunUnits::factor('claude-other') === 1250000
        && RunUnits::factor('codex') === 1000000, 'the factor of a profile, else of its engine; a bad value means 1');
    $ok($units('kimi-k3.1-pro', 50000, 47500, 300, 'claude-kimi') === 20125, 'Kimi 2/0.2/10 × 1.15: 17500 × 1.15 = 20125');
    $ok(RunUnits::tokenUnits(50000, 47500, 300, RunUnits::rates('gpt-6.2-sol'), 1150000) === 14663, '12750 × 1.15 = 14662.5 → 14663');
    $params['units'] = [];

    // A model without a usable row: no rates (units unknown), never a silent zero or another model's price.
    $ok(RunUnits::rates('unknown-model') === null && RunUnits::rates('') === null && RunUnits::rates('no-output-price') === null,
        'a model without a row or without an output price has no rates');
    $ok(RunUnits::rates('no-cached-price') === ['input' => 3000000, 'cached' => 3000000, 'output' => 15000000], 'a row without a cache price counts the cache as input');
    $ok(RunUnits::decimal(100000) === '0.100000' && RunUnits::decimal(8000000) === '8.000000' && RunUnits::decimal(6000) === '0.006000', 'rates as decimals with six places');

    // Special cases (section 3.5), on rows without the database.
    $row = ['id' => 1, 'engine' => 'codex', 'model' => 'gpt-6.2-sol', 'status' => 'succeeded', 'tokens_input' => 60000, 'tokens_cached' => 51000,
        'tokens_output' => 1000, 'model_calls' => 3, 'tool_calls' => 2, 'created_at' => 1000, 'finished_at' => 1300];
    $started = ['started' => 1010, 'unsaved' => false, 'images' => 0, 'browserCalls' => 0];
    $r = RunUnits::calculate($row, $started);
    $ok($r['units'] === 33100 && $r['basis'] === 'tokens' && $r['factor'] === 1000000 && $r['rates']['cached'] === 100000, 'a run with tokens: 33100 by tokens');
    $ok(RunUnits::calculate($row, $started) === $r, 'the same run counted again gives the same');
    $r = RunUnits::calculate($row, ['unsaved' => true] + $started);
    $ok($r['units'] === 0 && $r['basis'] === 'unsaved', 'the CRM could not save the answer: nothing');
    $r = RunUnits::calculate(['status' => 'canceled'] + $row, ['started' => null] + $started);
    $ok($r['units'] === 0 && $r['basis'] === 'not_started', 'a run that never started: nothing');
    $r = RunUnits::calculate(['model' => 'unknown-model'] + $row, $started);
    $ok($r['units'] === null && $r['basis'] === 'unpriced', 'tokens of a model without a rate: units unknown («не задан расход»)');
    $zero = ['tokens_input' => 0, 'tokens_cached' => 0, 'tokens_output' => 0];
    $r = RunUnits::calculate(['status' => 'failed', 'model_calls' => 0, 'tool_calls' => 0] + $zero + $row, $started);
    $ok($r['units'] === 0 && $r['basis'] === 'not_started', 'an engine that refused before its first call: nothing');
    $r = RunUnits::calculate($zero + $row, $started);
    $ok($r['units'] === 193334 && $r['basis'] === 'time' && $r['seconds'] === 290, 'no tokens but worked 290 s: by time, 40 thousand a minute → 193334');
    $r = RunUnits::calculate(['model' => 'unknown-model', 'finished_at' => 1020] + $zero + $row, $started);
    $ok($r['units'] === 10000 && $r['basis'] === 'time', 'by time at least the minimum (10 s → 10 thousand), whatever the model');
    $params['units'] = ['perMinute' => 60000, 'minimum' => 5000, 'perImage' => 250000];
    $r = RunUnits::calculate($zero + $row, $started);
    $ok($r['units'] === 290000, 'perMinute from params');
    $r = RunUnits::calculate($row, ['images' => 2] + $started);
    $ok($r['units'] === 33100 + 500000 && $r['images'] === 2, 'pictures are added at perImage each');
    $params['units'] = [];
    $ok(RunUnits::facts(['id' => 0, 'chat_id' => 0, 'created_at' => 0, 'finished_at' => null])['images'] === 0
        && RunUnits::facts(['id' => 0, 'chat_id' => 0, 'created_at' => 0, 'finished_at' => null, 'images' => 3])['images'] === 3,
        'pictures of a run come from its row (cms_ai_run.images), none without it');

    // Through ChatApi on the stand: units are written when a run closes.
    $key = static fn() => 'units-' . bin2hex(random_bytes(10));
    $newRun = static function (array $set, bool $start = true) use ($db, $key): array {
        $sent = ChatApi::send(['message' => 'Юниты: проверка', 'clientKey' => $key(), 'engine' => 'codex'], []);
        $run = ChatApi::findRun($sent['id']);
        if ($start) {
            ChatApi::event($run, 'started', 'Начинаю работу.');
            $db->createCommand()->update(ChatApi::EVENT, ['created_at' => time() - 120], ['run_id' => $run['id'], 'type' => 'started'])->execute();
            $set += ['status' => 'running'];
        }
        if ($set) {
            $db->createCommand()->update(ChatApi::RUN, $set, ['id' => $run['id']])->execute();
        }
        return ChatApi::findRun($sent['id']);
    };
    $close = static function (array $run, string $status, string $text = 'Готово.') use ($db): array {
        $db->transaction(static function () use ($run, $status, $text) {
            ChatApi::lock((int)$run['chat_id']);
            ChatApi::finish(ChatApi::findRun((int)$run['id']), $status, $text, null);
        });
        return ChatApi::findRun((int)$run['id']);
    };
    $tokens = ['model' => 'gpt-6.2-sol', 'tokens_input' => 215000, 'tokens_cached' => 182750, 'tokens_output' => 6000, 'model_calls' => 9];
    $runs = [];
    $runs['tokens'] = $close($newRun($tokens), 'succeeded');
    $ok((int)$runs['tokens']['units'] === 142775 && $runs['tokens']['units_basis'] === 'tokens', 'ChatApi::finish writes units by tokens: 142775');
    $runs['stopped'] = $close($newRun($tokens), 'canceled', 'Остановлено.');
    $ok((int)$runs['stopped']['units'] === 142775 && $runs['stopped']['units_basis'] === 'tokens', 'a stopped run is charged what it reported');
    $runs['unsaved'] = $close($newRun($tokens), 'failed', RunBridge::ANSWER_UNSAVED);
    $ok((int)$runs['unsaved']['units'] === 0 && $runs['unsaved']['units_basis'] === 'unsaved', 'an unsaved answer (ANSWER_UNSAVED) costs nothing');
    $runs['queued'] = $close($newRun([], false), 'canceled', 'Поручение остановлено.');
    $ok((int)$runs['queued']['units'] === 0 && $runs['queued']['units_basis'] === 'not_started', 'a run stopped in the queue costs nothing');
    $runs['unpriced'] = $close($newRun(['model' => 'unknown-model'] + $tokens), 'succeeded');
    $ok($runs['unpriced']['units'] === null && $runs['unpriced']['units_basis'] === 'unpriced', 'a model without a rate: units null, basis unpriced');
    $runs['time'] = $close($newRun(['model_calls' => 0, 'tool_calls' => 4]), 'succeeded');
    $seconds = (int)$runs['time']['finished_at'] - (time() - 120);
    $ok($runs['time']['units_basis'] === 'time' && (int)$runs['time']['units'] >= 80000 && (int)$runs['time']['units'] <= 80000 + 2 * 667,
        'a run without tokens that worked about 2 minutes: ≈ 80 thousand by time (' . $runs['time']['units'] . ')');

    // The recalculation command over every closed run without units gives what finish wrote.
    $ids = array_map(static fn($r) => (int)$r['id'], $runs);
    $db->createCommand()->update(ChatApi::RUN, ['units' => null, 'units_basis' => null], ['id' => $ids])->execute();
    // The command prints its report to STDOUT (not captured): the checks read the database.
    $snapshot = static fn() => (new Query())->from(ChatApi::RUN)->where(['not in', 'status', ChatApi::ACTIVE])
        ->select(['units', 'units_basis', 'id'])->indexBy('id')->all();
    $controller = new UnitsController('cms-ai-units', Yii::$app);
    $controller->apply = true;
    $controller->actionRecalc();
    foreach ($runs as $what => $before) {
        $after = ChatApi::findRun((int)$before['id']);
        $ok($after['units'] === $before['units'] && $after['units_basis'] === $before['units_basis'],
            "recalc gives the same as finish: $what ({$after['units']} {$after['units_basis']})");
    }
    $first = $snapshot();
    $ok(!in_array(null, array_column($first, 'units_basis'), true), 'after recalc every closed run of the stand has its basis (' . count($first) . ' runs)');
    $controller->all = true;
    $controller->actionRecalc();
    $ok($snapshot() === $first, 'a second recalc of every closed run changes nothing');
    $ok(RunUnits::settle((int)$runs['tokens']['id'])['units'] === 142775 && RunUnits::settle((int)$runs['unsaved']['id'])['basis'] === 'unsaved',
        'settling a run again gives the same, an unsaved answer is found by its message');

    // ChatApi::usage: units next to tokens, runs without units counted apart.
    $usage = ChatApi::usage((int)$runs['tokens']['chat_id']);
    $ok($usage['chat']['units'] === 142775 && $usage['chat']['unitsUnknown'] === 0 && $usage['chat']['input'] === 215000, 'usage of the chat: units next to tokens');
    $ok(isset($usage['mine']['units'], $usage['mine']['unitsUnknown']) && $usage['mine']['units'] >= 142775 * 2 + 80000
        && $usage['mine']['unitsUnknown'] >= 1 && isset($usage['mineByModel'][0]['units']), 'usage of the month: units, runs without units, by model');

    echo "OK: $checks checks — section 3.4 to the unit (Sol, Astra, Terra; Luna), the owner's example, exact rounding and big runs, "
        . "the profile factor, a model without a rate, not started, unsaved, by time, pictures in the formula, units written at closing, "
        . "recalc gives the same and a repeat changes nothing, units in «Расход».\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
    [$params['models'], $params['units'], $params['limits']] = $saved;
}
exit($exit);
