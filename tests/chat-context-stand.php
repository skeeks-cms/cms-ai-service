<?php
/**
 * The window of a chat and the price of long calls in process on the local stand: whose number the panel shows and where the history is folded up, the cost and the
 * units of a run with calls above the bound of the ordinary price, the estimate of going on after a break, the hint for an employee and «Сжать» for one run.
 *
 * No engine and no executor: what it tells is written here. One transaction, rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/chat-context-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ChatContext;
use skeeks\cms\ai\service\ChatResume;
use skeeks\cms\ai\service\ModelCatalog;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\RunUnits;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

$params['engines'] = ['codex', 'claude-deepseek', 'antigravity', 'opencode'];
$params['models'] = [
    'astra' => ['title' => 'Astra', 'engine' => 'codex', 'input' => 8, 'cached' => 0.4, 'output' => 40, 'context' => 272000, 'long' => ['from' => 272000, 'input' => 16, 'cached' => 0.8, 'output' => 60]],
    'plain' => ['title' => 'Plain', 'engine' => 'codex', 'input' => 8, 'cached' => 0.4, 'output' => 40],
    'neon' => ['title' => 'Neon', 'engine' => 'antigravity', 'input' => 3, 'cached' => 0.15, 'output' => 15],
];
$params['engineModels'] = ['codex' => 'astra', 'antigravity' => 'neon'];
$params['units'] = ['enabled' => true, 'runEstimate' => 1000];
unset($params['context'], $params['resume']);
$transaction = $db->beginTransaction();
$checks = 0;
$ok = static function (bool $condition, string $what, $detail = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ($detail === null ? '' : "\n" . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)));
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$exit = 0;
try {
    // ---------- the price ----------
    $ok(ModelCatalog::long('astra') === ['from' => 272000, 'input' => 16, 'cached' => 0.8, 'output' => 60] && ModelCatalog::long('plain') === null && ModelCatalog::long('nobody') === null, 'the second price is of the model that has it');
    foreach ([5, ['from' => '272000', 'input' => 1, 'output' => 1], ['from' => 0, 'input' => 1, 'output' => 1], ['from' => 5, 'input' => 1], ['from' => 5, 'input' => -1, 'output' => 1]] as $bad) {
        $params['models']['bad'] = ['engine' => 'codex', 'input' => 1, 'output' => 1, 'long' => $bad];
        if (ModelCatalog::long('bad') !== null) {
            throw new RuntimeException('FAILED: a wrong row is used: ' . json_encode($bad));
        }
    }
    unset($params['models']['bad']);
    // 400 000 of input (300 000 cached) and 10 000 of output in one long call; by the price list of OpenAI: 1.6 + 0.24 + 0.6 = 2.44 $.
    $run = static fn(array $more = []): array => $more + ['engine' => 'codex', 'model' => 'astra', 'status' => 'succeeded', 'tokens_input' => 400000, 'tokens_cached' => 300000, 'tokens_output' => 10000, 'model_calls' => 1, 'tool_calls' => 0,
        'long_calls' => 1, 'long_input' => 400000, 'long_cached' => 300000, 'long_output' => 10000];
    $units = static fn(array $r): ?int => RunUnits::calculate($r, ['started' => 1])['units'];
    $ok($units($run()) === 2440000 && $units($run(['long_calls' => 0])) === 1320000, 'a long call goes whole by the second price: 2,44 $ instead of 1,32', [$units($run()), $units($run(['long_calls' => 0]))]);
    $ok($units($run(['tokens_input' => 500000, 'tokens_cached' => 350000, 'tokens_output' => 12000])) === 2440000 + 400000 + 20000 + 80000, 'short calls of the same run stay at the ordinary one');
    $ok($units($run(['model' => 'plain'])) === 1320000, 'a model with one price: nothing changes');
    $ok($units($run(['long_input' => 900000, 'long_cached' => 900000, 'long_output' => 900000])) !== null && $units(array_diff_key($run(), ['long_calls' => 1, 'long_input' => 1, 'long_cached' => 1, 'long_output' => 1])) === 1320000, 'parts larger than the whole do not go below zero; code before the migration counts as before');
    $ok(ModelCatalog::estimate('astra', 400000, 300000, 10000, null, ['input' => 400000, 'cached' => 300000, 'output' => 10000]) === [2.44, 'catalog'] && ModelCatalog::estimate('astra', 400000, 300000, 10000, null) === [1.32, 'catalog'], 'the cost in dollars is counted the same way');

    // ---------- what the executor tells ----------
    $save = new ReflectionMethod(RunBridge::class, 'saveUsage');
    $save->setAccessible(true);
    $as(1);
    $params['units'] = [];
    $chat = ChatApi::send(['message' => 'Проверка', 'engine' => 'codex', 'model' => 'astra', 'clientKey' => 'ctx-' . bin2hex(random_bytes(9))], []);
    $tell = static function (array $usage) use ($save, $chat, $db): array {
        $save->invoke(null, ChatApi::findRun($chat['id']), $usage + ['input' => 400000, 'cached' => 300000, 'output' => 10000, 'calls' => 1, 'model' => 'astra']);
        $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time(), 'delivered_at' => time() - 5], ['id' => $chat['id']])->execute();
        return ChatApi::findRun($chat['id']);
    };
    $long = ['from' => 272000, 'calls' => 1, 'input' => 400000, 'cached' => 300000, 'output' => 10000];
    $r = $tell(['long' => $long]);
    $ok((int)$r['long_calls'] === 1 && (int)$r['long_input'] === 400000 && (float)$r['cost_usd'] === 2.44, 'the calls and the cost are kept with the run', $r);
    foreach (['another bound' => ['from' => 200000] + $long, 'not an array' => 'x', 'no calls' => ['calls' => 0] + $long, 'calls as text' => ['calls' => '1'] + $long] as $what => $bad) {
        $r = $tell(['long' => $bad]);
        $ok((int)$r['long_calls'] === 0 && (float)$r['cost_usd'] === 1.32, "not believed: $what — the ordinary price");
    }
    $r = $tell(['long' => ['input' => 9000000, 'cached' => 9000000, 'output' => 9000000] + $long]);
    $ok((int)$r['long_input'] === 400000 && (int)$r['long_cached'] === 300000 && (int)$r['long_output'] === 10000, 'a part is never larger than the whole');
    $r = $tell(['model' => 'plain', 'long' => $long]);
    $ok((int)$r['long_calls'] === 0, 'the engine has named another model: its own price');
    $r = $tell([]);
    $ok((int)$r['long_calls'] === 0 && (float)$r['cost_usd'] === 1.32, 'an executor of a former version: as before');

    // ---------- the panel ----------
    $panel = static function (array $context, string $engine = 'codex') use ($tell, $chat, $db): ?array {
        $tell(['context' => $context]);
        $db->createCommand()->update(ChatApi::CHAT, ['engine' => $engine], ['id' => $chat['chatId']])->execute();
        return ChatApi::chat($chat['chatId'])['context'];
    };
    $c = $panel(['lastInput' => 200000, 'lastCached' => 1000, 'window' => 828400, 'compactAt' => 784800, 'source' => 'engine']);
    $ok($c['window'] === 828400 && $c['compactAt'] === 784800 && $c['windowSource'] === 'engine' && str_contains($c['windowNote'], 'сообщил движок') && $c['hint'] === null, 'the window of the chat is what the engine has told, not the number of the catalog', $c);
    $c = $panel(['lastInput' => 200000, 'window' => 1048576, 'compactAt' => 943718, 'source' => 'docs'], 'antigravity');
    $ok($c['window'] === 1048576 && $c['compactAt'] === 943718 && str_contains($c['windowNote'], 'из описания модели у поставщика'), 'Gemini: the window, the point and whose number it is', $c);
    $c = $panel(['lastInput' => 1000, 'window' => 258400]);
    $ok($c['window'] === 258400 && $c['compactAt'] === 245480 && $c['windowSource'] === 'engine', 'an executor that tells no point: the end of the window, as before', $c);
    $c = $panel(['lastInput' => 1000]);
    $ok($c['window'] === 272000 && $c['windowSource'] === 'catalog', 'nobody has told — the catalog');
    $c = $panel(['lastInput' => 1000, 'window' => 1000, 'compactAt' => 99999, 'source' => '<b>']);
    $ok($c['compactAt'] === 950 && $c['windowSource'] === 'engine' && !str_contains(json_encode($c), '<b>'), 'a strange point and a strange source are not repeated');

    // ---------- the hint ----------
    $big = ['lastInput' => 320000, 'window' => 828400, 'compactAt' => 784800, 'source' => 'engine'];
    $h = $panel($big)['hint'];
    $ok($h !== null && $h['compact'] === true && str_contains($h['text'], 'Можно сжать переписку или начать новый чат.') && !preg_match('/\d/', $h['text']), 'a grown chat: a calm word, no figures', $h);
    $ok($panel(['lastInput' => 299999] + $big)['hint'] === null, 'below 300 thousand nothing is said');
    $h = $panel($big, 'opencode')['hint'];
    $ok($h['compact'] === false && !str_contains($h['text'], 'сжать'), 'a program that cannot be asked to fold up: only a new chat is offered');
    $params['context'] = ['hintTokens' => 400000];
    $ok($panel($big)['hint'] === null, 'the bound is a setting');
    $params['context'] = ['hintTokens' => 0];
    $ok($panel(['lastInput' => 800000] + $big)['hint'] === null, '0 — never');
    unset($params['context']);
    $clerk = $person('Клерк', true);
    Yii::$app->authManager->assign(Yii::$app->authManager->getPermission(skeeks\cms\ai\service\AiAccess::PERMISSION), $clerk);
    $contextOf = new ReflectionMethod(ChatApi::class, 'contextOf');
    $contextOf->setAccessible(true);
    $panel($big);
    $c = $contextOf->invoke(null, $chat['chatId'], 'codex', false);
    $ok(!empty($c['hint']) && $c['percent'] === 39 && !preg_match('/320000|828400|784800/', json_encode($c)), 'an employee without tokens: the hint and shares, no figures', $c);

    // ---------- «Сжать» ----------
    $send = static fn(array $more = []): array => ChatApi::send($more + ['message' => 'Дальше', 'model' => 'astra', 'chatId' => $chat['chatId'], 'clientKey' => 'ctx-' . bin2hex(random_bytes(9))], []);
    $start = static function (int $id) use ($db): array {
        $db->createCommand()->update(ChatApi::RUN, ['lease' => str_repeat('a', 40), 'deliveries' => 1], ['id' => $id])->execute();
        $r = ChatApi::findRun($id);
        return RunBridge::handle('agentStart', (new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->one(), ['run' => $id, 'lease' => $r['lease']])['context'];
    };
    $over = static fn(int $id) => $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => $id])->execute();
    $a = $send(['compact' => 1]);
    $ok($start($a['id']) === ['longFrom' => 272000, 'compact' => true], 'the executor is told to fold up first and where the ordinary price ends');
    $over($a['id']);
    $b = $send();
    $ok($start($b['id']) === ['longFrom' => 272000, 'compact' => false], 'only for that message');
    $over($b['id']);
    $b = $send(['model' => 'plain']);
    $ok($start($b['id'])['longFrom'] === null, 'a model with one price: no bound');
    $over($b['id']);
    $new = ChatApi::send(['message' => 'Новый', 'engine' => 'codex', 'model' => 'astra', 'compact' => 1, 'clientKey' => 'ctx-' . bin2hex(random_bytes(9))], []);
    $ok((int)ChatApi::findRun($new['id'])['compact'] === 0, 'a new chat has nothing to fold up');

    // ---------- going on after a break ----------
    $params['units'] = ['enabled' => true, 'runEstimate' => 1000];
    $at = static function (int $size) use ($db, $chat): ?array {
        $db->createCommand()->update(ChatApi::RUN, ['context' => json_encode(['lastInput' => $size])], ['chat_id' => $chat['chatId']])->execute();
        return ChatResume::of((new Query())->from(ChatApi::CHAT)->where(['id' => $chat['chatId']])->one(), ['astra' => 'astra', 'plain' => 'plain']);
    };
    $r = $at(400000)['costs'];
    $ok($r['astra']['units'] === 6400000 && $r['plain']['units'] === 3200000, 'read anew above the bound: by the second price, 6,4 mln units', $r);
    $ok($at(272000)['costs']['astra']['units'] === 2176000, 'the bound itself is ordinary');
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 1200) . "\n");
    $exit = 1;
} finally {
    skeeks\cms\ai\service\Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
    Yii::$app->authManager->invalidateCache();
}
exit($exit);
