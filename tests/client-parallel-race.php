<?php
/**
 * Runs of clients at once, real processes against committed rows (ClientQueue, UsageLimits, UnitGate): on a throwaway copy of the database only (SKEEKS_AI_RACE=copy).
 *
 *   orders — two people of one company send six orders in the same moment: as many are accepted as the tariff allows, never one more;
 *   units  — the balance covers fewer than the tariff allows: as many as it covers, the debits of all of them are one by one in the balance;
 *   pictures — two runs of a service ask for eight pictures in the same moment, five are left: five, never six;
 *   places — jobs of four waiting runs ask for a place together: as many are handed over as there are places.
 *
 *   SKEEKS_AI_TEST=local SKEEKS_AI_RACE=copy php /shared-vendor/skeeks/cms-ai-service/tests/client-parallel-race.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientPictures;
use skeeks\cms\ai\service\RunJobHandler;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use yii\db\Query;

if (getenv('SKEEKS_AI_RACE') !== 'copy') {
    throw new RuntimeException('Set SKEEKS_AI_RACE=copy: this suite commits, a copy of the database only.');
}
require __DIR__ . '/support/clients.php';
require __DIR__ . '/support/silent-reporter.php';

Yii::$app->set('jobs', new class {
    public function push(string $type, array $payload, array $options = []): object { return (object)['id' => null]; }
});
Yii::$app->params['cmsAiExtensions'] = [];
$params['units']['tariffs'] = [['code' => 'max', 'name' => 'Max', 'days' => 30, 'units' => 1000000, 'parallel' => 3], ['code' => 'ultra', 'name' => 'Ultra', 'days' => 30, 'units' => 1000000, 'parallel' => 5, 'pictures' => 5]];
$params['units']['runEstimate'] = 1000000;
$params['client']['parallel'] = 2;
$params['runTiming'] = ['observeSeconds' => 3600];

if (in_array($argv[1] ?? '', ['send', 'finish', 'job', 'draw'], true)) {
    [, $what, $id, $deal, $at, $extra] = $argv;
    $params['executorUrl'] = 'http://127.0.0.1:18797';
    $what === 'send' && $as((int)$id, (int)$deal);
    while (microtime(true) < (float)$at) {
        usleep(200);
    }
    try {
        if ($what === 'send') {
            $made = ChatApi::send(['message' => 'Гонка', 'clientKey' => 'race-' . bin2hex(random_bytes(9))], [])['id'];
            echo 'run ', $made;
        } elseif ($what === 'finish') {
            $db->transaction(static function () use ($id) {
                ChatApi::lock((int)ChatApi::findRun((int)$id)['chat_id']);
                ChatApi::finish(ChatApi::findRun((int)$id), 'succeeded', 'Готово', null);
            });
            echo 'done';
        } elseif ($what === 'draw') {
            echo ClientPictures::ask(ChatApi::findRun((int)$id), ['take' => bin2hex(random_bytes(8))])['granted'] ? 'yes' : 'no';
        } else {
            (new RunJobHandler())->run(new skeeks\cms\job\runtime\JobContext(['run' => skeeks\cms\job\models\CmsJobRun::findOne((int)$extra)]), new SilentReporter());
            echo 'ended';
        }
    } catch (skeeks\cms\job\exceptions\JobRequeueException $e) {
        echo 'asked';
    } catch (yii\web\HttpException $e) {
        echo $e->statusCode;
    } catch (Throwable $e) {
        echo get_class($e), ' ', $e->getMessage();
    }
    exit;
}

/** Starts all of them at one moment, gives what they have said. */
$together = static function (array $calls): array {
    $at = (string)(microtime(true) + 2);
    $going = [];
    foreach ($calls as $call) {
        $process = proc_open(array_merge(['php', __FILE__], array_map('strval', array_slice($call, 0, 3)), [$at, (string)($call[3] ?? '')]), [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $going[] = [$process, $pipes[1]];
    }
    $said = [];
    foreach ($going as [$process, $pipe]) {
        $said[] = (string)stream_get_contents($pipe);
        proc_close($process);
    }
    return $said;
};
$checks = $exit = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$auth = Yii::$app->authManager;
$db->createCommand()->update(ChatApi::RUN, ['status' => 'failed'], ['status' => ChatApi::ACTIVE])->execute();
$openType();
$dir = sys_get_temp_dir() . '/race-' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents("$dir/r.php", "<?php header('Content-Type: application/json'); if (\$_SERVER['REQUEST_METHOD'] === 'POST') { http_response_code(202); echo '{\"accepted\":true}'; } else { echo '{\"state\":\"unknown\"}'; } return true;");
$server = proc_open(['php', '-S', '127.0.0.1:18797', "$dir/r.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
try {
    [$anna, $boris, $vera] = [$person('Анна'), $person('Борис'), $person('Вера')];
    $a = $service($company('Гонка-1', [$anna, $boris]), null, 'Гонка 1');
    $b = $service($company('Гонка-2', [$vera]), null, 'Гонка 2');
    $grant = static fn(int $deal, string $tariff, int $units) => UnitAccount::grant((int)UnitCrm::account($deal)['id'], $units, UnitAccount::formKey(), ['termEnd' => time() + 30 * 86400, 'userId' => 1, 'tariff' => $tariff]);
    $active = static fn(int $deal): array => array_map('intval', (new Query())->from(ChatApi::RUN)->where(['space_deal_id' => $deal, 'status' => ChatApi::ACTIVE])->orderBy(['id' => SORT_ASC])->select('id')->column());
    $account = (int)UnitCrm::account($a)['id'];
    $balance = static fn(): int => (int)(new Query())->from(UnitAccount::ACCOUNT)->where(['id' => $account])->select('balance')->scalar();

    $grant($a, 'max', 50000000);
    for ($round = 1; $round <= 4; $round++) {
        $said = $together([['send', $anna, $a], ['send', $boris, $a], ['send', $anna, $a], ['send', $boris, $a], ['send', $anna, $a], ['send', $boris, $a]]);
        $taken = count(array_filter($said, static fn(string $s): bool => str_starts_with($s, 'run ')));
        $ok($taken === 3 && count($active($a)) === 3 && count(array_keys($said, '429', true)) === 3, "round $round: six orders of two people at once — three are accepted, three refused");
        $db->createCommand()->update(ChatApi::RUN, ['status' => 'canceled', 'finished_at' => time()], ['space_deal_id' => $a])->execute();
    }

    $grant($a, 'ultra', 50000000);
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 2500000], ['id' => $account])->execute();
    $said = $together(array_fill(0, 6, ['send', $anna, $a]));
    $ids = $active($a);
    $ok(count($ids) === 3, 'the tariff allows five, the balance covers three: three, whoever came first');
    foreach ($ids as $i => $id) {
        ChatApi::event(ChatApi::findRun($id), 'started', 'Начинаю работу.');
        $db->createCommand()->update(ChatApi::RUN, ['model' => 'secret-fast', 'cost_source' => 'estimate', 'cost_usd' => 0.1, 'deliveries' => 1, 'delivered_at' => time(), 'tokens_input' => 100000 * ($i + 1), 'tokens_output' => 1000, 'model_calls' => 1], ['id' => $id])->execute();
    }
    $said = $together(array_map(static fn(int $id): array => ['finish', $id, $a], array_merge($ids, $ids)));
    $spent = (int)(new Query())->from(ChatApi::RUN)->where(['id' => $ids])->sum('units');
    $written = -(int)(new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $account, 'source' => array_map(static fn(int $id): string => 'run:' . $id, $ids)])->sum('amount');
    $ok($spent > 0 && $written === $spent && $balance() === 2500000 - $spent, 'three end in the same moment, each twice: every one is debited once, the balance agrees');

    $grant($a, 'ultra', 50000000);
    $two = array_map(static fn(array $who): int => (int)substr($together([$who])[0], 4), [['send', $anna, $a], ['send', $boris, $a]]);
    for ($round = 1; $round <= 3; $round++) {
        $said = $together([['draw', $two[0], $a], ['draw', $two[1], $a], ['draw', $two[0], $a], ['draw', $two[1], $a], ['draw', $two[0], $a], ['draw', $two[1], $a], ['draw', $two[0], $a], ['draw', $two[1], $a]]);
        $ok(count(array_keys($said, 'yes', true)) === 5 && count(array_keys($said, 'no', true)) === 3 && ClientPictures::made(null, null, $a) === 5, "round $round: two runs ask for eight pictures at once, the day has five — five");
        $db->createCommand()->delete(ClientPictures::TABLE)->execute();
    }
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'canceled', 'finished_at' => time()], ['space_deal_id' => $a, 'status' => ChatApi::ACTIVE])->execute();

    $grant($b, 'ultra', 50000000);
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 50000000], ['id' => $account])->execute();
    for ($round = 1; $round <= 3; $round++) {
        $together([['send', $anna, $a], ['send', $boris, $a], ['send', $vera, $b], ['send', $vera, $b]]);
        $jobs = [];
        foreach (array_merge($active($a), $active($b)) as $id) {
            $record = new skeeks\cms\job\models\CmsJobRun();
            $record->setAttributes(['uid' => bin2hex(random_bytes(16)), 'job_type' => ChatApi::JOB_TYPE, 'job_version' => 1, 'status' => 'running', 'queue_name' => 'ai-agent', 'visibility' => 'admin', 'trigger_type' => 'manual', 'priority' => 0,
                'payload_json' => json_encode(['run' => $id]), 'attempt' => 1, 'max_attempts' => 3, 'available_at' => time(), 'created_at' => time()], false);
            $record->save(false);
            $db->createCommand()->update(ChatApi::RUN, ['job_run_id' => $record->id], ['id' => $id])->execute();
            $jobs[] = ['job', $id, $a, $record->id];
        }
        $said = $together(array_merge($jobs, $jobs));
        $handed = (new Query())->from(ChatApi::RUN)->where(['space_deal_id' => [$a, $b], 'status' => ChatApi::ACTIVE])->andWhere(['>', 'deliveries', 0])->select(['n' => 'COUNT(*)'])->groupBy('space_deal_id')->column();
        $ok(count($jobs) === 4 && count($handed) <= 2 && array_sum($handed) === 2 && array_map('intval', $handed) === [1, 1], "round $round: eight jobs of four runs at once — two places, one for each service");
        $db->createCommand()->update(ChatApi::RUN, ['status' => 'canceled', 'finished_at' => time(), 'lease' => null], ['space_deal_id' => [$a, $b], 'status' => ChatApi::ACTIVE])->execute();
    }
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . (isset($said) ? ' said ' . json_encode($said, JSON_UNESCAPED_UNICODE) : '') . "\n");
    $exit = 1;
} finally {
    proc_terminate($server);
}
exit($exit);
