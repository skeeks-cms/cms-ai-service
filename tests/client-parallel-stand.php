<?php
/**
 * Runs of clients at once (ClientQueue), on the local stand in a transaction that is rolled back: how many a service may have — by the tariff, its own, a term that is
 * over, a change on the way; several people of one company; whose turn it is at the executor; what the one who waits is told; the debit of runs that worked together.
 * Real processes against each other — client-parallel-race.php.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-parallel-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientQueue;
use skeeks\cms\ai\service\ProjectTargets;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunJobHandler;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitForm;
use skeeks\cms\ai\service\UsageLimits;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
require __DIR__ . '/support/silent-reporter.php';

Yii::$app->set('jobs', new class {
    public function push(string $type, array $payload, array $options = []): object { return (object)['id' => null]; }
});
Yii::$app->params['cmsAiExtensions'] = [];
$params['units']['tariffs'] = [['code' => 'start', 'name' => 'Старт', 'days' => 7, 'units' => 1000000], ['code' => 'pro', 'name' => 'Pro', 'days' => 30, 'units' => 1000000, 'parallel' => 2],
    ['code' => 'max', 'name' => 'Max', 'days' => 30, 'units' => 1000000, 'parallel' => 3], ['code' => 'ultra', 'name' => 'Ultra', 'days' => 30, 'units' => 1000000, 'parallel' => 5]];
$checks = $exit = 0;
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
$send = static fn(array $data = []): array => ChatApi::send($data + ['message' => 'Поручение', 'clientKey' => 'parallel-' . bin2hex(random_bytes(9))], []);
$run = static fn(int $id): array => ChatApi::findRun($id);
$set = static fn(int $id, array $values) => $db->createCommand()->update(ChatApi::RUN, $values, ['id' => $id])->execute();
$go = static fn(int $id) => $set($id, ['deliveries' => 1, 'delivered_at' => time(), 'contact_at' => time(), 'lease' => 'x' . $id, 'status' => 'running']);
$end = static fn(int ...$ids) => $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time(), 'lease' => null], ['id' => $ids])->execute();
$grant = static fn(int $deal, string $tariff) => UnitAccount::grant((int)UnitCrm::account($deal)['id'], 20000000, UnitAccount::formKey(), ['termEnd' => time() + 30 * 86400, 'userId' => 1, 'tariff' => $tariff]);
$transaction = $db->beginTransaction();
try {
    $openType();
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'failed'], ['status' => ChatApi::ACTIVE])->execute();
    [$anna, $boris, $vera, $gleb] = [$person('Анна'), $person('Борис'), $person('Вера'), $person('Глеб')];
    $firm = $company('Ромашка', [$anna, $boris]);
    $a = $service($firm, null, 'SkeekS AI Ромашки', 20000000);
    $b = $service($company('Василёк', [$vera]), null, 'SkeekS AI Василька', 20000000);
    $c = $service($company('Лютик', [$gleb]), null, 'SkeekS AI Лютика', 20000000);
    $row = static fn(int $deal): array => UnitCrm::account($deal);

    // ---------- how many ----------
    $ok(ClientQueue::allowedOf($a) === 1 && ClientQueue::allowedOf(null) === 1 && ClientQueue::allowedOf(Space::PERSONAL) === 1, 'no tariff, no service yet: one');
    $numbers = [];
    foreach (['start', 'pro', 'max', 'ultra', 'gone'] as $tariff) {
        $grant($a, $tariff);
        $numbers[$tariff] = ClientQueue::allowedOf($a);
    }
    $ok($numbers === ['start' => 1, 'pro' => 2, 'max' => 3, 'ultra' => 5, 'gone' => 1], 'by the tariff; a row without a number and a tariff that is no more — one');
    $grant($a, 'ultra');
    $form = static function (int $deal, $value): UnitForm {
        $form = new UnitForm(['scenario' => UnitForm::PARALLEL, 'deal' => skeeks\cms\models\CmsDeal::findOne($deal), 'userId' => 1, 'parallel' => $value]);
        $form->commit = true;
        $form->validate();
        return $form;
    };
    $ok(!$form($a, '2')->hasErrors() && ClientQueue::allowedOf($a) === 2, 'its own number stands above the tariff');
    $ok($form($a, '0')->hasErrors() && $form($a, 'два')->hasErrors() && ClientQueue::allowedOf($a) === 2, 'zero and words are refused');
    $ok(!$form($a, '')->hasErrors() && $row($a)['parallel'] === null && ClientQueue::allowedOf($a) === 5, 'empty — by the tariff again');
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => time() - 1], ['id' => $a])->execute();
    $ok(ClientQueue::allowedOf($a) === 1, 'the term is over: one');
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => time() + 86400, 'is_active' => 0], ['id' => $a])->execute();
    $ok(ClientQueue::allowedOf($a) === 1, 'switched off: one');
    $db->createCommand()->update('{{%cms_deal}}', ['is_active' => 1], ['id' => $a])->execute();

    // ---------- the bound when an order is sent ----------
    $grant($a, 'pro');
    $as($anna, $a);
    $one = $send();
    $ok($code(fn() => $send(['chatId' => $one['chatId']])) === 409, 'one chat — one run, whatever the tariff');
    $as($boris, $a);
    $two = $send();
    $ok($code(fn() => $send()) === 429 && str_contains($text, 'предельное число поручений (2)'), 'two people of the company have taken both: the third order is refused in words');
    $as($anna, $a);
    $ok($code(fn() => $send()) === 429 && ChatApi::blank()['limitNotice'] !== null, 'for the colleague too, and the window knows it before he writes');
    $as($vera, $b);
    $three = $send();
    $ok($code(fn() => $send()) === 429 && str_contains($text, 'уже выполняется поручение'), 'another service has its own count');

    // ---------- the tariff changes on the way ----------
    $go($one['id']);
    $go($two['id']);
    $grant($a, 'start');
    $as($anna, $a);
    $ok($run($one['id'])['status'] === 'running' && $run($two['id'])['status'] === 'running' && $code(fn() => $send()) === 429, 'a smaller tariff cuts nothing off, only new orders wait');
    $end($one['id']);
    $ok($code(fn() => $send()) === 429, 'one of two has ended: by the smaller tariff that is still the whole of it');
    $grant($a, 'max');
    $four = $send();
    $five = $send();
    $ok($code(fn() => $send()) === 429, 'a bigger one works at once: three');
    $end($two['id'], $three['id'], $four['id'], $five['id']);

    // ---------- the line ----------
    $grant($a, 'ultra');
    $old = static fn(int $id, int $seconds) => $set($id, ['created_at' => time() - $seconds]);
    $params['client']['parallel'] = 1;
    $as($anna, $a);
    $a1 = $send()['id'];
    $a2 = $send()['id'];
    $a3 = $send()['id'];
    $a4 = $send()['id'];
    foreach ([$a1 => 40, $a2 => 30, $a3 => 20, $a4 => 10] as $id => $seconds) {
        $old($id, $seconds);
    }
    $as($vera, $b);
    $b1 = $send()['id'];
    $may = static fn(int ...$ids): array => array_map([ClientQueue::class, 'mayGo'], $ids);
    $ok($may($a1, $a2, $b1) === [true, false, false], 'one place: the first come');
    $go($a1);
    $ok($may($a2, $b1) === [false, false] && ClientQueue::wait($b1)['ahead'] === 0 && ClientQueue::wait($a2)['reason'] === 'own', 'it is taken; the next is the one whose service has nothing going, though he came last');
    $params['client']['parallel'] = 3;
    $ok($may($a2, $a3, $b1) === [true, false, true], 'three places: the second of Ultra and the other service');
    $go($a2);
    $end($b1);
    $ok($may($a3, $a4) === [false, false] && ClientQueue::wait($a3)['reason'] === 'own', 'nobody else is there: the last place stays free all the same');
    $as($gleb, $c);
    $c1 = $send()['id'];
    $ok($may($a3, $c1) === [false, true], '…and the one who comes takes it without waiting');
    $params['client']['parallel'] = 6;
    $ok($may($a3, $a4, $c1) === [true, true, true], 'with six places Ultra has four and there is still one for others');
    $grant($a, 'pro');
    $ok($may($a3, $a4, $c1) === [false, false, true], 'accepted by the bigger tariff, not begun yet: they go by the new one');
    $grant($a, 'ultra');

    // Waiting is worth something: a service with much going is not put off for ever.
    $params['client']['parallel'] = 3;
    $set($a2, ['status' => 'succeeded', 'finished_at' => time()]);
    $go($c1);
    $as($vera, $b);
    $b2 = $send()['id'];
    $ok($may($a3, $b2) === [false, true], 'one place, one going against none: the newcomer');
    $old($a3, ClientQueue::AGE + 60);
    $old($a4, 5);
    $ok($may($a3, $b2) === [true, false], 'after five minutes his waiting outweighs it');

    // A run whose job is stuck.
    $set($a3, ['updated_at' => time() - 200]);
    $ok($may($b2) === [true], 'one that has not asked for long holds nobody');
    $ok($may($a3) === [true], '…and is in the line again as soon as it asks');
    $end($a1, $a3, $a4, $c1, $b2);

    // ---------- long work ----------
    $brief = ['state' => json_encode(['brief' => 'auto'])];
    $params['client']['parallel'] = 4;
    $long = [];
    foreach ([[$anna, $a], [$vera, $b], [$gleb, $c]] as [$who, $deal]) {
        $as($who, $deal);
        $long[] = $id = $send()['id'];
        $set($id, $brief);
        $old($id, 100 - count($long));
    }
    $as($anna, $a);
    $short = $send()['id'];
    $ok($may(...$long) === [true, true, false], 'four places: two builds at once, the third waits');
    $ok($may($short) === [true], 'a short question passes by the builds');
    $go($long[0]);
    $go($long[1]);
    $ok($may($long[2], $short) === [false, true] && ClientQueue::wait($long[2])['reason'] === 'line', 'also when they are going already');
    $params['client']['parallel'] = 2;
    $end($long[1]);
    $ok($may($long[2]) === [false], 'two places: one build, the other place is for questions');
    $end(...$long, ...[$short]);

    // ---------- one site ----------
    $params['client']['parallel'] = 4;
    $as($anna, $a);
    $shop = Projects::create(['name' => 'Сайт'])['id'];
    $plain = Projects::create(['name' => 'Без сайта'])['id'];
    $db->createCommand()->insert(ProjectTargets::TABLE, ['ai_project_id' => $shop, 'kind' => 'quick_site', 'record_id' => 987654321, 'created_by' => $anna, 'created_at' => time()])->execute();
    $s1 = $send(['project' => $shop])['id'];
    $s2 = $send(['project' => $shop])['id'];
    $p1 = $send(['project' => $plain])['id'];
    $p2 = $send(['project' => $plain])['id'];
    $ok($may($s1, $s2) === [true, false] && ClientQueue::wait($s2)['reason'] === 'site', 'two chats of one site: one after the other');
    $ok($may($p1, $p2) === [true, true], 'chats without a site go together with it and with each other');
    $go($s1);
    $end($p1);
    $ok($may($s2, $p2) === [false, true], 'the other project does not wait for the site');
    $end($s1);
    $ok($may($s2) === [true], 'the first has ended: the second goes');
    $end($s2, $p2);

    // ---------- the job: what the person sees ----------
    $params['client']['parallel'] = 1;
    $params['executorUrl'] = 'http://127.0.0.1:9';
    $params['runTiming'] = ['observeSeconds' => 3600];
    $job = static function (int $id) use ($db): void {
        $record = new skeeks\cms\job\models\CmsJobRun();
        $record->setAttributes(['uid' => bin2hex(random_bytes(16)), 'job_type' => ChatApi::JOB_TYPE, 'job_version' => 1, 'status' => 'running', 'queue_name' => 'ai-agent', 'visibility' => 'admin', 'trigger_type' => 'manual', 'priority' => 0,
            'payload_json' => json_encode(['run' => $id]), 'attempt' => 1, 'max_attempts' => 3, 'available_at' => time(), 'created_at' => time()], false);
        $record->save(false);
        $db->createCommand()->update(ChatApi::RUN, ['job_run_id' => $record->id], ['id' => $id])->execute();
        try {
            (new RunJobHandler())->run(new skeeks\cms\job\runtime\JobContext(['run' => $record]), new SilentReporter());
        } catch (skeeks\cms\job\exceptions\JobRequeueException $e) {
        }
    };
    $steps = static fn(int $id): array => (new Query())->from(ChatApi::EVENT)->where(['run_id' => $id, 'type' => 'step'])->orderBy(['id' => SORT_ASC])->select('text')->column();
    $as($anna, $a);
    $x = $send()['id'];
    $go($x);
    $as($vera, $b);
    $y = $send();
    $as($gleb, $c);
    $z = $send();
    $old($y['id'], 30);
    Space::enter(null);
    $job($y['id']);
    $job($z['id']);
    $said = $steps($z['id'])[0] ?? '';
    $ok(preg_match('/^В очереди: примерно \d+ мин$/u', $steps($y['id'])[0] ?? '') === 1 && preg_match('/^В очереди: примерно \d+ мин\. Перед вами поручений: 1$/u', $said) === 1, 'the one who waits sees how long: «' . $said . '»');
    $set($z['id'], ['updated_at' => time() - 50]);
    $job($z['id']);
    $ok(count($steps($z['id'])) === 1 && (int)$run($z['id'])['updated_at'] >= time() - 2, 'nothing has changed: no second line, but he is in the line');
    $as($gleb, $c);
    $ok(in_array($said, array_column(ChatApi::events($z['chatId'], 0)['events'], 'text'), true), 'the client reads it as it is');
    $end($x, $y['id'], $z['id']);

    // ---------- units of runs that worked together ----------
    $grant($a, 'ultra');
    $params['units']['runEstimate'] = 1000000;
    $account = (int)$row($a)['id'];
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 2500000], ['id' => $account])->execute();
    $as($anna, $a);
    $together = [$send()['id'], $send()['id'], $send()['id']];
    $ok($code(fn() => $send()) === 429 && ClientQueue::allowedOf($a) === 5, 'the tariff allows five, the balance covers three: the fourth is refused by the balance');
    $spent = 0;
    foreach ($together as $i => $id) {
        ChatApi::event($run($id), 'started', 'Начинаю работу.');
        $set($id, ['model' => 'secret-fast', 'cost_source' => 'estimate', 'cost_usd' => 0.1, 'deliveries' => 1, 'delivered_at' => time(), 'tokens_input' => 100000 * ($i + 1), 'tokens_output' => 1000, 'model_calls' => 1]);
        $db->transaction(static fn() => ChatApi::finish($run($id), 'succeeded', 'Готово', null));
        $spent += (int)$run($id)['units'];
    }
    $debits = array_map(static fn(int $id): int => (int)(UnitAccount::entry($account, 'run:' . $id)['amount'] ?? 0), $together);
    $ok($spent > 0 && min(array_map('abs', $debits)) > 0 && -array_sum($debits) === $spent && (int)$row($a)['balance'] === 2500000 - $spent, 'each is debited once, the balance is less by exactly their sum');

    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
}
exit($exit);
