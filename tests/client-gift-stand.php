<?php
/**
 * The personal service and the free units of a new person (platform-plan crm/ai-client.md, step К1-1) on the local stand.
 *
 * Part one, in a transaction that is rolled back: nothing before the first message, the term and the amount, one gift for a person and
 * for a phone for good, the limit of a day with its notification, no gift where a service is there already. Part two, separate
 * processes at one moment, committed and removed afterwards: first messages of one person, the same message twice, two people with one
 * phone, the last gift of the day.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-gift-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\Gifts;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
$params['executorUrl'] = 'http://127.0.0.1:18795';
$params['client']['everyone'] = true;
$queue = new class {
    public array $pushed = [];
    public function push(string $type, array $payload, array $options = []): object
    {
        $this->pushed[] = $payload;
        return (object)['id' => 970000000 + getmypid() % 10000 * 1000 + count($this->pushed)];
    }
    public function cancel($job, $userId = null): void
    {
    }
};
Yii::$app->set('jobs', $queue);

if (($argv[1] ?? '') === 'letin') {
    [, , $user, $source, , $startAt] = $argv;
    Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne(1));
    time_sleep_until((float)$startAt);
    try {
        echo json_encode(Gifts::letIn((int)$user, 200000, time() + 10 * 86400, $source));
    } catch (yii\base\UserException $e) {
        echo json_encode(['refused' => 409, 'text' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['error' => get_class($e) . ': ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit(0);
}
if (($argv[1] ?? '') === 'child') {
    [, , $user, $key, $perDay, $startAt] = $argv;
    $params['client']['gift'] = ['perDay' => (int)$perDay];
    Yii::$app->user->setIdentity(skeeks\cms\models\CmsUser::findOne((int)$user));
    Clients::open('personal');
    time_sleep_until((float)$startAt);
    try {
        $sent = ChatApi::send(['message' => 'Первое сообщение', 'clientKey' => $key], []);
        echo json_encode(['run' => $sent['id'], 'chat' => $sent['chatId'], 'space' => Space::current()]);
    } catch (yii\web\HttpException $e) {
        echo json_encode(['refused' => $e->statusCode, 'text' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['error' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_UNICODE);
    }
    exit(0);
}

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
$key = static fn(): string => 'gift-' . bin2hex(random_bytes(12));
$first = static fn(string $k = ''): array => ChatApi::send(['message' => 'Первое сообщение', 'clientKey' => $k !== '' ? $k : $key()], []);
$services = static fn(int $user): array => (new Query())->from('{{%cms_deal}}')->where(['cms_user_id' => $user, 'cms_deal_type_id' => UnitCrm::dealTypeId()])->all();
$settled = static fn() => $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded'], ['and', ['not', ['space_deal_id' => null]], ['status' => ChatApi::ACTIVE]])->execute();
$exit = 0;
$transaction = $db->beginTransaction();
try {
    $openType();
    $db->createCommand()->delete(Gifts::TABLE)->execute();
    $new = $person('Новый');
    $as($new, null);
    $profile = Clients::profiles();
    $ok(count($profile) === 1 && $profile[0]['key'] === 'personal' && !$profile[0]['active'] && str_contains($profile[0]['reason'], 'Подтвердите телефон') && $profile[0]['gift'] === null, 'without a confirmed phone: the personal profile says what to do');
    $phone($new, '+7 000 111-22-33', false);
    Clients::open();
    $ok(Space::current() === Space::PERSONAL && $code($first) === 409 && $services($new) === [], 'a phone not confirmed is no phone: refused, no service');
    $db->createCommand()->update('{{%cms_user_phone}}', ['is_approved' => 1], ['cms_user_id' => $new])->execute();
    $phone($new, '8 (000) 111-22-34');
    $profile = Clients::profiles();
    $ok($profile[0]['active'] && $profile[0]['gift'] === ['units' => 500000, 'days' => 30] && $services($new) === [], 'a confirmed one: the units are promised, looking in makes nothing');
    $blank = ChatApi::blank();
    $ok($blank['units']['refusal'] === null && $blank['units']['gift'] === ['units' => 500000, 'days' => 30] && ChatApi::chat(null)['chatId'] === null && Projects::list() === [] && $code(fn() => Projects::create(['name' => 'x'])) === 409 && $services($new) === [], 'the empty chat neither; a project waits for the first message');
    $ok($code(fn() => ChatApi::send(['message' => '', 'clientKey' => $key()], [])) === 400 && $code(fn() => ChatApi::send(['message' => 'x', 'clientKey' => $key(), 'model' => 'nope'], [])) === 400 && $services($new) === [], 'nor a message that is refused');
    $sent = $first($k = $key());
    $deal = $services($new)[0];
    $account = UnitCrm::account((int)$deal['id']);
    $entry = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $account['id']])->all();
    $ok(count($services($new)) === 1 && $deal['cms_company_id'] === null && (int)$deal['is_active'] === 1 && Space::current() === (int)$deal['id'], 'the first message makes the personal service and goes on in it');
    $ok(count($entry) === 1 && $entry[0]['kind'] === 'grant' && (int)$entry[0]['amount'] === 500000 && $entry[0]['source'] === 'gift:' . $new && (int)$account['balance'] === 500000, 'one entry of the journal with a key of its own');
    $ok(abs((int)$deal['end_at'] - UnitAccount::endOfDay(time() + 30 * 86400)) < 5 && (int)ChatApi::findRun($sent['id'])['account_id'] === (int)$account['id'], 'for 30 days; the message is paid from it');
    $as($new, null);
    Clients::open('personal');
    $ok($first($k)['id'] === $sent['id'] && count($services($new)) === 1, 'the same message again: the same run');
    $settled();
    $first();
    $settled();
    $ok(count($services($new)) === 1 && (int)(new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $account['id'], 'kind' => 'grant'])->count() === 1, 'the next message gives nothing more');
    $ok((int)(new Query())->from(Gifts::TABLE)->where(['user_id' => $new])->count() === 2 && !str_contains(json_encode((new Query())->from(Gifts::TABLE)->all()), '0001112233'), 'both confirmed phones are remembered, by their fingerprints');

    // ---------- once for a phone, for good ----------
    $other = $person('Второй');
    $phone($other, '80001112234');
    $as($other, null);
    Clients::open();
    $ok($code($first) === 409 && str_contains($text, 'уже выдавались') && $services($other) === [], 'another account with the same number, written otherwise: no second gift');
    $db->createCommand()->delete('{{%cms_user_phone}}', ['cms_user_id' => $new])->execute();
    $ok(Clients::profiles()[0]['reason'] !== null, 'also when the first account has given the number up');
    $db->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
    $db->createCommand()->delete('{{%cms_user}}', ['id' => $new])->execute();
    $db->createCommand()->delete('{{%cms_deal}}', ['id' => $deal['id']])->execute();
    $db->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
    $ok($code($first) === 409, 'and when the first account and its service are deleted');

    // ---------- where a service is there ----------
    $paid = $person('Платящий');
    $phone($paid, '+7 000 333-22-33');
    $own = $service(null, $paid, 'SkeekS AI', 100);
    $as($paid, null);
    $ok(Clients::open() === (string)$own && $first() && count($services($paid)) === 1 && !(new Query())->from(Gifts::TABLE)->where(['user_id' => $paid])->exists(), 'a service made by the studio is the personal profile: no second one, no gift');
    $settled();
    $worker = $person('Контакт');
    $phone($worker, '+7 000 444-22-33');
    $firm = $company('Фирма', [$worker]);
    $firmDeal = $service($firm, null, 'SkeekS AI фирмы');
    $as($worker, null);
    $ok(Clients::open() === (string)$firmDeal && $first() && $services($worker) === [], 'a contact who works in the profile of the company gets no gift');
    $settled();
    $ok($code(fn() => Clients::open('personal')) === 404 && Gifts::refusal($worker) === Clients::COMPANY_PAYS && array_column(Clients::profiles(), 'kind') === ['company'], 'and has no personal profile to get one in');
    foreach (['over' => ['end_at' => time() - 60], 'switched off' => ['is_active' => 0]] as $what => $change) {
        $was = (new Query())->from('{{%cms_deal}}')->where(['id' => $firmDeal])->select(array_keys($change))->one();
        $db->createCommand()->update('{{%cms_deal}}', $change, ['id' => $firmDeal])->execute();
        $only = Clients::profiles();
        $ok(array_column($only, 'key') === [(string)$firmDeal] && !$only[0]['active'] && $code(fn() => Clients::open('personal')) === 404, "the service of the company $what: still no personal profile");
        Space::enter(Space::PERSONAL);
        $ok($code($first) === 409 && $text === Clients::COMPANY_PAYS && $services($worker) === [] && !(new Query())->from(Gifts::TABLE)->where(['user_id' => $worker])->exists(), "the service of the company $what: a first message past the profiles gives nothing");
        $db->createCommand()->update('{{%cms_deal}}', $was, ['id' => $firmDeal])->execute();
    }
    // The window was opened before the company got its service.
    $early = $person('Ранний');
    $phone($early, '+7 000 444-22-44');
    $earlyFirm = $company('Фирма позже', [$early]);
    $as($early, null);
    $ok(Clients::open() === 'personal' && ChatApi::blank()['units']['gift'] !== null, 'a company without a service: a personal profile with a gift');
    $service($earlyFirm, null, 'SkeekS AI позже');
    $ok($code($first) === 409 && $text === Clients::COMPANY_PAYS && $services($early) === [], 'the company has got its service since: the first message makes no personal one');
    $ok($code(fn() => Clients::open('personal')) === 404 && array_column(Clients::profiles(), 'kind') === ['company'], 'the next request is told to choose the profile of the company');
    // A personal service from before stays.
    $both = $person('Обе');
    $phone($both, '+7 000 444-22-55');
    $as($both, null);
    Clients::open();
    $first();
    $settled();
    $mine = (int)$services($both)[0]['id'];
    $bothDeal = $service($company('Фирма обеих', [$both]), null, 'SkeekS AI обеих');
    $ok(array_column(Clients::profiles(), 'key') === [(string)$bothDeal, (string)$mine] && array_column(Clients::profiles(), 'default') === [true, false] && Clients::open('personal') === (string)$mine && $first() && count($services($both)) === 1, 'a personal service there already stays the second profile and works');
    $settled();
    $db->createCommand()->update('{{%cms_deal}}', ['is_active' => 0], ['id' => $bothDeal])->execute();
    $ok(Clients::open() === (string)$mine, 'and is the one opened when the service of the company does not work');

    // ---------- settings ----------
    $params['client']['gift'] = ['perDay' => 2];
    $late = $person('Опоздавший');
    $phone($late, '+7 000 555-22-33');
    $as($late, null);
    Clients::open();
    $ok($code($first) === 409 && str_contains($text, 'на сегодня закончились') && $services($late) === [], 'the limit of the day (two are given: the new one and the one with both)');
    $params['client']['gift'] = ['perDay' => 3, 'units' => 1000, 'days' => 5];
    // Nobody is named in the settings: the administrators, whatever role gives them the right.
    unset($params['client']['notify']);
    $first();
    $settled();
    $given = $services($late)[0];
    $ok((int)UnitCrm::account((int)$given['id'])['balance'] === 1000 && abs((int)$given['end_at'] - UnitAccount::endOfDay(time() + 5 * 86400)) < 5, 'the amount and the term are settings');
    $ok((new Query())->from('{{%cms_web_notify}}')->where(['cms_user_id' => 1, 'kind' => Gifts::KIND_LIMIT])->exists(), 'the studio is told that the day is over');
    $params['client']['gift'] = ['units' => 0];
    $none = $person('Безподарка');
    $phone($none, '+7 000 666-22-33');
    $as($none, null);
    Clients::open();
    $ok($code($first) === 409 && str_contains($text, 'выберите тариф'), 'no gifts at all is a setting too');
    unset($params['client']['gift']);
    $openType(false);
    $ok($code($first) === 409 && $services($none) === [], 'a type not open to clients makes no service nobody could enter');
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 1200) . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
}

// ---------- part two: at one moment ----------
if (!$exit) {
    $as(1);
    $type = UnitCrm::dealTypeId();
    $areas = (new Query())->from('{{%cms_deal_type_area}}')->where(['cms_deal_type_id' => (int)$type])->all();
    $people = [];
    try {
        if ((new Query())->from(Gifts::TABLE)->exists()) {
            throw new RuntimeException('Gifts on this stand: run on a copy without them.');
        }
        $openType();
        /** Children at one moment: [[user, key], …], gifts of a day. @return array answers */
        $together = static function (array $calls, int $perDay, array $modes = []): array {
            $at = microtime(true) + 3;
            $children = array_map(static function (array $c, int $i) use ($at, $perDay, $modes): array {
                $process = proc_open([PHP_BINARY, __FILE__, $modes[$i] ?? 'child', (string)$c[0], $c[1], (string)$perDay, (string)$at], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
                return [$process, $pipes[1]];
            }, $calls, array_keys($calls));
            return array_map(static function (array $c): array {
                $out = (string)stream_get_contents($c[1]);
                proc_close($c[0]);
                return json_decode($out, true) ?? ['error' => 'no answer: ' . mb_substr($out, 0, 300)];
            }, $children);
        };
        $grants = static fn(array $users): int => (int)(new Query())->from(['e' => UnitAccount::ENTRY])->innerJoin(['a' => UnitAccount::ACCOUNT], 'a.id = e.account_id')->innerJoin(['d' => '{{%cms_deal}}'], 'd.id = a.cms_deal_id')
            ->where(['d.cms_user_id' => $users, 'e.kind' => 'grant'])->count();
        $show = static fn(array $answers): string => json_encode($answers, JSON_UNESCAPED_UNICODE);

        $one = $people[] = $person('Одновременный');
        $phone($one, '+7 000 700-00-01');
        $answers = $together([[$one, $key()], [$one, $key()], [$one, $key()], [$one, $key()]], 20);
        $ok(count(array_filter($answers, static fn($x) => isset($x['run']))) === 1 && count(array_filter($answers, static fn($x) => ($x['refused'] ?? 0) === 429)) === 3 && count($services($one)) === 1 && $grants([$one]) === 1,
            'four first messages of one person: one service, one gift, one run, three are asked to wait ' . $show($answers));
        // «Впустить» from a deal: the same form twice, two employees, an employee and the person himself.
        $guests = [$person('Впущен'), $person('Впущен'), $person('Впущен')];
        array_push($people, ...$guests);
        foreach ($guests as $i => $user) {
            $phone($user, '+7 000 700-02-0' . $i);
        }
        $form = UnitAccount::formKey();
        $answers = $together([[$guests[0], $form], [$guests[0], $form], [$guests[0], $form]], 20, ['letin', 'letin', 'letin']);
        $ok(count(array_unique(array_column($answers, 'deal'))) === 1 && count(array_column($answers, 'deal')) === 3 && count($services($guests[0])) === 1 && $grants([$guests[0]]) === 1, 'the same form three times at one moment: one service, one grant ' . $show($answers));
        $answers = $together([[$guests[1], UnitAccount::formKey()], [$guests[1], UnitAccount::formKey()]], 20, ['letin', 'letin']);
        $ok(count(array_column($answers, 'deal')) === 1 && str_contains((string)(array_column($answers, 'text')[0] ?? ''), 'уже есть личная услуга') && count($services($guests[1])) === 1, 'two employees: one lets in, the other is told ' . $show($answers));
        $answers = $together([[$guests[2], UnitAccount::formKey()], [$guests[2], $key()]], 20, ['letin', 'child']);
        $ok(count($services($guests[2])) === 1 && $grants([$guests[2]]) === 1 && isset($answers[1]['run']), 'an employee and the first message of the person: one service, one grant, the message is taken ' . $show($answers));
        $ok((int)(new Query())->from(Gifts::TABLE)->where(['user_id' => $guests])->count() === 3, 'their phones are remembered as with a gift');
        $two = $people[] = $person('Повтор');
        $phone($two, '+7 000 700-00-02');
        $same = $key();
        $answers = $together([[$two, $same], [$two, $same], [$two, $same]], 20);
        $ok(count(array_unique(array_column($answers, 'run'))) === 1 && count(array_column($answers, 'run')) === 3 && count($services($two)) === 1 && $grants([$two]) === 1, 'the same message three times: one run for all ' . $show($answers));
        [$three, $four] = [$person('Телефон'), $person('Телефон')];
        array_push($people, $three, $four);
        $phone($three, '+7 000 700-00-03');
        $phone($four, '8 000 700 00 03');
        $answers = $together([[$three, $key()], [$four, $key()]], 20);
        $ok(count(array_column($answers, 'run')) === 1 && $grants([$three, $four]) === 1 && count($services($three)) + count($services($four)) === 1, 'two people with one phone: one gift ' . $show($answers));
        $rest = [$person('День'), $person('День'), $person('День')];
        array_push($people, ...$rest);
        foreach ($rest as $i => $user) {
            $phone($user, '+7 000 700-01-0' . $i);
        }
        $answers = $together(array_map(static fn(int $u): array => [$u, $key()], $rest), 7);
        $ok(count(array_column($answers, 'run')) === 1 && $grants($rest) === 1, 'six given today, the limit is seven: one of three gets the last ' . $show($answers));
        $ok(UnitAccount::reconcile() === [] || !array_intersect(array_column(UnitAccount::reconcile(), 'id'), array_map(static fn($u) => (int)(UnitCrm::account((int)($services($u)[0]['id'] ?? 0))['id'] ?? 0), $people)), 'the journals add up');
    } catch (Throwable $e) {
        fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
        $exit = 1;
    } finally {
        // Only what this part has made: by the numbers of its own people.
        $deals = $people ? (new Query())->from('{{%cms_deal}}')->where(['cms_user_id' => $people])->select('id')->column() : [];
        $accounts = $deals ? (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deals])->select('id')->column() : [];
        foreach ([[ChatApi::CHAT, ['space_deal_id' => $deals]], [Projects::TABLE, ['space_deal_id' => $deals]], [UnitAccount::ENTRY, ['account_id' => $accounts]], [UnitAccount::ACCOUNT, ['id' => $accounts]],
            [Gifts::TABLE, ['user_id' => $people]], ['{{%cms_web_notify}}', ['kind' => Gifts::KIND_LIMIT]], ['{{%cms_deal}}', ['id' => $deals]], ['{{%cms_user_phone}}', ['cms_user_id' => $people]], ['{{%cms_user}}', ['id' => $people]]] as [$table, $where]) {
            reset($where) && $db->createCommand()->delete($table, $where)->execute();
        }
        $made = UnitCrm::dealTypeId();
        $db->createCommand()->delete('{{%cms_deal_type_area}}', ['cms_deal_type_id' => (int)$made])->execute();
        $type === null && $made !== null && $db->createCommand()->delete('{{%cms_deal_type}}', ['id' => $made])->execute();
        foreach ($areas as $area) {
            $db->createCommand()->insert('{{%cms_deal_type_area}}', $area)->execute();
        }
    }
}
echo $exit ? "FAILED\n" : "OK: $checks checks\n";
exit($exit);
