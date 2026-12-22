<?php
/**
 * Unit accounts of SkeekS AI (UnitAccount, step У2-2; platform-plan crm/ai-units.md, section 4) on the local stand:
 * a repeated operation with the same key changes nothing, the balance goes below zero and a grant pays the debt off,
 * the three rules of the remainder at a renewal, a term already over at a grant, a top-up only within the term,
 * corrections and refunds, the burn once per term and its skip while a run of the account is working, the sum of the
 * journal equals the balance (also the `cms-ai-units/check` command), and parallel debits from several processes.
 *
 * Part one works on services, accounts, chats and runs it creates in one transaction that is rolled back. Part two
 * (parallel debits) needs committed rows: it creates its own service and account and removes them at the end.
 * Needs the migrations m261221_180000 and m261221_200000 on the stand database.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/wallet-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\console\UnitsController;
use yii\base\UserException;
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
if (Yii::$app->db->getTableSchema(UnitAccount::ACCOUNT, true) === null) {
    throw new RuntimeException('Apply the migration m261221_180000 on the stand first.');
}

/** A fake closed run for a debit: no row is needed, the journal keeps the run's number. */
$fakeRun = static fn(int $id, int $site = 0) => ['id' => $id, 'engine' => 'codex', 'created_by' => 1, 'site_id' => $site, 'ai_project_id' => $site,
    'tokens_input' => 1000, 'tokens_cached' => 0, 'tokens_output' => 100];
$fakeUnits = static fn(int $units) => ['units' => $units, 'basis' => 'tokens', 'model' => 'gpt-6.2-sol', 'images' => 0, 'factor' => 1000000,
    'rates' => ['input' => 2000000, 'cached' => 100000, 'output' => 10000000]];

// Child of part two: debits keys [from, to] from the account, each in its own transaction, and exits.
if (($argv[1] ?? '') === 'child') {
    [, , $account, $from, $to, $startAt] = $argv;
    // All children start their debits at the same moment, after their slow bootstrap.
    time_sleep_until((float)$startAt);
    for ($i = (int)$from; $i <= (int)$to; $i++) {
        UnitAccount::debit((int)$account, $fakeRun(970000000 + $i), $fakeUnits(1000 + $i));
    }
    exit(0);
}

$db = Yii::$app->db;
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks) {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
};
$throws = static function (callable $call, string $class = Throwable::class): ?string {
    try {
        $call();
    } catch (Throwable $e) {
        return $e instanceof $class ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage();
    }
    return null;
};
$template = (new Query())->from('{{%cms_deal}}')->orderBy(['id' => SORT_ASC])->one();
if (!$template) {
    throw new RuntimeException('The stand has no service (cms_deal) to copy.');
}
$newDeal = static function (?int $end) use ($db, $template): int {
    $row = array_diff_key($template, ['id' => true]);
    $row['name'] = 'Проверка юнитов SkeekS AI';
    $row['end_at'] = $end;
    $row['is_active'] = 1;
    $db->createCommand()->insert('{{%cms_deal}}', $row)->execute();
    return (int)$db->lastInsertID;
};
$balance = static fn(int $account) => (int)UnitAccount::find($account)['balance'];
$entries = static fn(int $account) => (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $account])->orderBy('id')->all();
$now = time();
$day = 86400;

$transaction = $db->beginTransaction();
$exit = 0;
try {
    // An account per service, created once.
    $deal = $newDeal(null);
    $account = UnitAccount::open($deal, 1);
    $ok($account > 0 && UnitAccount::open($deal) === $account && $balance($account) === 0, 'one service — one account, empty');
    $ok($throws(fn() => UnitAccount::open(999999999)) !== null, 'no account for a service that does not exist');

    // A grant by a tariff sets the end of the service (the end of the chosen day) and makes it active.
    $form = UnitAccount::formKey();
    $ok((bool)preg_match('/^form:[0-9a-f]{32}$/', $form), 'a form key');
    $end = $now + 20 * $day;
    $grant = UnitAccount::grant($account, 10000000, $form, ['termEnd' => $end, 'tariff' => 'pro20', 'userId' => 1, 'comment' => 'Первое начисление', 'now' => $now]);
    $dealRow = (new Query())->from('{{%cms_deal}}')->where(['id' => $deal])->one();
    $acc = UnitAccount::find($account);
    $ok($grant['repeated'] === false && (int)$grant['balance_after'] === 10000000 && $grant['kind'] === 'grant' && $grant['tariff'] === 'pro20',
        'a grant: entry with the balance after it');
    $ok((int)$dealRow['end_at'] === UnitAccount::endOfDay($end) && UnitAccount::format('H:i:s', (int)$dealRow['end_at']) === '23:59:59' && (int)$dealRow['is_active'] === 1,
        'the grant sets the end of the service at the end of the day and makes it active');
    $ok((int)$acc['granted'] === 10000000 && $acc['tariff'] === 'pro20' && (int)$acc['term_started_at'] === $now, 'granted, tariff and the term start on the account');

    // A repeated operation with the same key: the same entry, nothing changes.
    $again = UnitAccount::grant($account, 10000000, $form, ['termEnd' => $end, 'tariff' => 'pro20', 'now' => $now]);
    $ok($again['repeated'] === true && (int)$again['id'] === (int)$grant['id'] && $balance($account) === 10000000 && count($entries($account)) === 1,
        'a repeated grant with the same form key changes nothing');
    $ok($throws(fn() => UnitAccount::grant($account, 1, 'bad key', ['termEnd' => $end])) !== null
        && $throws(fn() => UnitAccount::grant($account, 0, UnitAccount::formKey(), ['termEnd' => $end])) !== null
        && $throws(fn() => UnitAccount::grant($account, 5, UnitAccount::formKey(), [])) !== null, 'a grant needs a key, a positive amount and a term end');

    // Debits of runs: one entry per run, the rates kept; a run without units writes nothing.
    $debit = UnitAccount::debit($account, $fakeRun(910000001, 5), $fakeUnits(33100));
    $ok($debit['repeated'] === false && (int)$debit['amount'] === -33100 && (int)$debit['balance_after'] === 9966900 && $debit['source'] === 'run:910000001'
        && $debit['rate_cached'] === '0.100000' && $debit['rate_factor'] === '1.000000' && $debit['basis'] === 'tokens' && (int)$debit['site_id'] === 5,
        'a debit by a run: run key, rates and project kept');
    $ok(UnitAccount::debit($account, $fakeRun(910000001), $fakeUnits(99999))['repeated'] === true && $balance($account) === 9966900,
        'a repeated debit of the same run (a repeated answer) changes nothing');
    $ok(UnitAccount::debit($account, $fakeRun(910000002), ['units' => 0] + $fakeUnits(0)) === null
        && UnitAccount::debit($account, $fakeRun(910000003), ['units' => null, 'basis' => 'unpriced'] + $fakeUnits(0)) === null
        && count($entries($account)) === 2, 'a run without units writes no entry');

    // A top-up within the term: the balance and «granted» grow, the term stays.
    $top = UnitAccount::topup($account, 2000000, UnitAccount::formKey(), ['userId' => 1, 'now' => $now]);
    $ok((int)$top['balance_after'] === 11966900 && (int)UnitAccount::find($account)['granted'] === 12000000
        && (int)(new Query())->from('{{%cms_deal}}')->where(['id' => $deal])->select('end_at')->scalar() === UnitAccount::endOfDay($end),
        'a top-up: balance and granted grow, the term does not change');

    // A correction needs a comment; a refund returns no more than debited, once.
    $ok($throws(fn() => UnitAccount::adjust($account, -100, UnitAccount::formKey(), ' ')) !== null, 'a correction without a comment is refused');
    $adj = UnitAccount::adjust($account, -66900, UnitAccount::formKey(), 'Исправление ошибки', 1);
    $ok((int)$adj['balance_after'] === 11900000 && $adj['comment'] === 'Исправление ошибки', 'a correction minus with its comment');
    $ok(str_contains((string)$throws(fn() => UnitAccount::refund($account, 910000009, null, 'Нет такого')), 'не списывались'), 'no refund for a run not debited here');
    $ok(str_contains((string)$throws(fn() => UnitAccount::refund($account, 910000001, 40000, 'Больше')), 'не больше'), 'no refund above the debit');
    $refund = UnitAccount::refund($account, 910000001, null, 'Сбой на нашей стороне', 1);
    $ok((int)$refund['amount'] === 33100 && $refund['source'] === 'refund:910000001' && (int)$refund['run_id'] === 910000001
        && UnitAccount::refund($account, 910000001, 100, 'Ещё раз')['repeated'] === true && $balance($account) === 11933100,
        'a refund of the whole debit, once');

    // Below zero: a run already working is debited whatever is left; the next grant pays the debt off.
    UnitAccount::debit($account, $fakeRun(910000010), $fakeUnits(12053100));
    $ok($balance($account) === -120000, 'a debit larger than the balance leaves a debt of 120 thousand');
    $paid = UnitAccount::grant($account, 2000000, UnitAccount::formKey(), ['termEnd' => $now + 40 * $day, 'now' => $now]);
    $kinds = array_column($entries($account), 'kind');
    $ok((int)$paid['balance_after'] === 1880000 && end($kinds) === 'grant' && !in_array('burn', $kinds, true)
        && (int)UnitAccount::find($account)['granted'] === 2000000, 'a grant pays the debt off first: 1.88 million left, nothing burnt');

    // The three rules of a positive remainder at a renewal before the end of the term (section 4.5, owner decision: cap).
    $renew = static function (string $rule, int $left, int $package) use ($newDeal, $now, $day, $balance, $entries): array {
        $account = UnitAccount::open($newDeal(null));
        UnitAccount::grant($account, 5000000, UnitAccount::formKey(), ['termEnd' => $now + 10 * $day, 'now' => $now - 20 * $day]);
        UnitAccount::adjust($account, $left - 5000000, UnitAccount::formKey(), 'Израсходовано');
        $termEnd = UnitAccount::renewalEnd($account, 30, $rule, $now);
        $grant = UnitAccount::grant($account, $package, $key = UnitAccount::formKey(), ['termEnd' => $termEnd, 'remainder' => $rule, 'now' => $now]);
        $burn = UnitAccount::entry($account, 'renew:' . $key);
        return ['balance' => $balance($account), 'burn' => $burn ? -(int)$burn['amount'] : 0, 'termEnd' => $termEnd,
            'granted' => (int)UnitAccount::find($account)['granted'], 'entries' => count($entries($account)), 'grant' => $grant];
    };
    $oldEnd = UnitAccount::endOfDay($now + 10 * $day);
    $cap = $renew('cap', 3000000, 2000000);
    $ok($cap['burn'] === 1000000 && $cap['balance'] === 4000000 && $cap['granted'] === 4000000 && $cap['termEnd'] === UnitAccount::endOfDay($oldEnd + 30 * $day),
        'cap: 3 million left, a package of 2 — 2 carried, 1 burnt, the term from the old end');
    $capSmall = $renew('cap', 1000000, 2000000);
    $ok($capSmall['burn'] === 0 && $capSmall['balance'] === 3000000, 'cap: a remainder smaller than the package is carried whole');
    $carry = $renew('carry', 3000000, 2000000);
    $ok($carry['burn'] === 0 && $carry['balance'] === 5000000 && $carry['termEnd'] === $cap['termEnd'], 'carry: everything carried, the term from the old end');
    $burnAll = $renew('burn', 3000000, 2000000);
    $ok($burnAll['burn'] === 3000000 && $burnAll['balance'] === 2000000 && $burnAll['termEnd'] === UnitAccount::endOfDay($now + 30 * $day),
        'burn: the remainder burns, the term from the day of the grant');
    $ok($throws(fn() => UnitAccount::grant($account, 1, UnitAccount::formKey(), ['termEnd' => $now, 'remainder' => 'other'])) !== null,
        'an unknown remainder rule is refused');
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
    $exit = 1;
}
if ($exit === 0) {
    try {
        // A term already over at a grant: its remainder burns with the key of the scheduled burn, then the new package.
        $deal = $newDeal(null);
        $account = UnitAccount::open($deal);
        UnitAccount::grant($account, 3000000, UnitAccount::formKey(), ['termEnd' => $now - 40 * $day, 'now' => $now - 70 * $day]);
        $expiredEnd = UnitAccount::endOfDay($now - 40 * $day);
        $ok(str_contains((string)$throws(fn() => UnitAccount::topup($account, 1, UnitAccount::formKey(), ['now' => $now]), UserException::class),
            'докупка возможна только в действующем сроке'), 'no top-up after the end of the term');
        UnitAccount::grant($account, 2000000, UnitAccount::formKey(), ['termEnd' => $now + 30 * $day, 'now' => $now]);
        $burnt = UnitAccount::entry($account, 'burn:' . date('Y-m-d', $expiredEnd));
        $ok($burnt !== null && (int)$burnt['amount'] === -3000000 && $balance($account) === 2000000,
            'a grant after the end burns the old remainder as the scheduled burn would (burn:<old end>)');

        // The burn of a term: not before its end, not while a run of the account works, once per term; a debt stays.
        $deal = $newDeal(null);
        $account = UnitAccount::open($deal);
        UnitAccount::grant($account, 1000000, UnitAccount::formKey(), ['termEnd' => $now + 5 * $day, 'now' => $now - 25 * $day]);
        $site = (int)Yii::$app->skeeks->site->id;
        $boundElsewhere = (new Query())->from(UnitAccount::PROJECT)->where(['site_id' => $site])->exists();
        if (!$boundElsewhere) {
            UnitAccount::bindProject($account, $site, 1);
        }
        $ok(UnitAccount::projects($account) === [$site] || $boundElsewhere, 'the project of the stand spends from the account');
        $otherAccount = UnitAccount::open($newDeal(null));
        $ok(str_contains((string)$throws(fn() => UnitAccount::bindProject($otherAccount, $site), UserException::class), 'другой услуги'),
            'a project spends from one account only');
        $ok(UnitAccount::burn($account, $now)['status'] === 'not_due', 'no burn before the end of the term');
        $termEnd = UnitAccount::termEnd(UnitAccount::find($account));
        $db->createCommand()->insert(ChatApi::CHAT, ['owner_id' => 1, 'site_id' => $site, 'ai_project_id' => $site, 'title' => 'Проверка сгорания', 'engine' => 'codex', 'updated_at' => $now])->execute();
        $chat = (int)$db->lastInsertID;
        $db->createCommand()->insert(ChatApi::MESSAGE, ['chat_id' => $chat, 'role' => 'user', 'text' => 'x', 'created_at' => $now])->execute();
        $db->createCommand()->insert(ChatApi::RUN, ['chat_id' => $chat, 'message_id' => (int)$db->lastInsertID, 'request_key' => str_repeat('b', 64),
            'engine' => 'codex', 'status' => 'running', 'state' => '{}', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now,
            'account_id' => $account])->execute();
        $run = (int)$db->lastInsertID;
        // A working run of the same project accepted without accounting (no account_id) does not hold the burn.
        $db->createCommand()->insert(ChatApi::RUN, ['chat_id' => $chat, 'message_id' => (int)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat])->max('id'),
            'request_key' => str_repeat('c', 64), 'engine' => 'codex', 'status' => 'running', 'state' => '{}', 'created_by' => 1,
            'created_at' => $now, 'updated_at' => $now])->execute();
        $after = $termEnd + 60;
        $ok(UnitAccount::activeRuns($account) === 1 && UnitAccount::burn($account, $after)['status'] === 'active' && $balance($account) === 1000000,
            'the burn skips an account while its run is working');
        UnitAccount::debit($account, ['site_id' => $site, 'ai_project_id' => $site] + ChatApi::findRun($run), $fakeUnits(250000));
        $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => $after], ['id' => $run])->execute();
        $ok(UnitAccount::activeRuns($account) === 0, 'runs of the account are found by their account_id, not by the project');
        $burn = UnitAccount::burn($account, $after + 60);
        $ok($burn['status'] === 'burned' && (int)$burn['entry']['amount'] === -750000 && $burn['entry']['source'] === 'burn:' . date('Y-m-d', $termEnd)
            && $balance($account) === 0, 'after the run is debited from this term the rest burns: burn:<end>');
        $repeat = UnitAccount::burn($account, $after + 3600);
        $ok($repeat['status'] === 'repeated' && count(array_filter($entries($account), static fn($e) => $e['kind'] === 'burn')) === 1, 'the burn happens once per term');
        UnitAccount::adjust($account, -5000, UnitAccount::formKey(), 'Долг');
        $ok(UnitAccount::burn($account, $after + 7200)['status'] === 'repeated' && $balance($account) === -5000, 'a debt is never burnt');
        $debtDeal = $newDeal($now - $day);
        $debtAccount = UnitAccount::open($debtDeal);
        UnitAccount::adjust($debtAccount, -7000, UnitAccount::formKey(), 'Долг без срока');
        $ok(UnitAccount::burn($debtAccount, $now)['status'] === 'nothing' && $balance($debtAccount) === -7000, 'a term over with a debt: nothing to burn');

        // The sum of the journal equals the balance for every account; the check command finds a broken one.
        $ok(UnitAccount::reconcile() === [], 'every account: the sum of its journal equals its balance');
        $controller = new UnitsController('cms-ai-units', Yii::$app);
        $ok($controller->actionCheck() === 0, 'cms-ai-units/check: everything adds up');
        $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 1], ['id' => $debtAccount])->execute();
        $bad = UnitAccount::reconcile();
        $ok(count($bad) === 1 && $bad[0]['id'] === $debtAccount && $bad[0]['sum'] === -7000 && $controller->actionCheck() === 1,
            'a balance that differs from its journal is found');
    } catch (Throwable $error) {
        fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
        $exit = 1;
    }
}
$transaction->rollBack();

// Part two: parallel debits from three processes over overlapping keys (committed, removed at the end).
if ($exit === 0) {
    $deal = $account = null;
    try {
        $deal = $newDeal($now + 30 * $day);
        $account = UnitAccount::open($deal);
        UnitAccount::grant($account, 100000, UnitAccount::formKey(), ['termEnd' => $now + 30 * $day]);
        $ranges = [[1, 60], [31, 90], [61, 120], [1, 120]];
        $procs = [];
        $startAt = (string)(microtime(true) + 6);
        foreach ($ranges as [$from, $to]) {
            $procs[] = proc_open([PHP_BINARY, __FILE__, 'child', (string)$account, (string)$from, (string)$to, $startAt],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $children[] = $pipes;
        }
        $failed = 0;
        foreach ($procs as $i => $proc) {
            $errors = stream_get_contents($children[$i][2]);
            stream_get_contents($children[$i][1]);
            if (proc_close($proc) !== 0) {
                $failed++;
                fwrite(STDERR, "child $i: $errors\n");
            }
        }
        $ok($failed === 0, 'four processes debited at the same time without errors');
        $times = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $account, 'kind' => 'debit'])->select(['MIN(created_at)', 'MAX(created_at)'])->one();
        $ok((int)reset($times) >= (int)$startAt, 'the debits started together after the common start');
        $expected = 100000;
        for ($i = 1; $i <= 120; $i++) {
            $expected -= 1000 + $i;
        }
        $debits = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $account, 'kind' => 'debit'])->count();
        $ok((int)$debits === 120 && $balance($account) === $expected && $expected < 0,
            "parallel debits over overlapping keys: 120 entries, balance $expected (below zero), no key twice");
        $ok(UnitAccount::reconcile($account) === [], 'after parallel debits the sum of the journal equals the balance');
        $chain = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $account])->orderBy('id')->select(['amount', 'balance_after'])->all();
        $running = 0;
        $consistent = true;
        foreach ($chain as $e) {
            $running += (int)$e['amount'];
            $consistent = $consistent && $running === (int)$e['balance_after'];
        }
        $ok($consistent, 'every entry\'s balance_after is the running sum of the journal (no lost update)');
    } catch (Throwable $error) {
        fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n" . $error->getTraceAsString() . "\n");
        $exit = 1;
    } finally {
        if ($account) {
            $db->createCommand()->delete(UnitAccount::ENTRY, ['account_id' => $account])->execute();
            $db->createCommand()->delete(UnitAccount::PROJECT, ['account_id' => $account])->execute();
            $db->createCommand()->delete(UnitAccount::ACCOUNT, ['id' => $account])->execute();
        }
        if ($deal) {
            $db->createCommand()->delete('{{%cms_deal}}', ['id' => $deal])->execute();
        }
    }
}
if ($exit === 0) {
    echo "OK: $checks checks — one account per service, a grant sets the term, repeats with the same key change nothing, debits keep "
        . "their rates, top-up within the term, correction, refund once, below zero and the debt paid by a grant, the three remainder "
        . "rules, a grant after the end burns the old remainder, the burn waits for a working run and happens once, a debt never burns, "
        . "the journal adds up (and check finds a broken account), parallel debits from four processes.\n";
}
exit($exit);
