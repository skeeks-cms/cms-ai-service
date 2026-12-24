<?php
/**
 * Who comes into SkeekS AI and the list «Пробный доступ» (platform-plan crm/ai-client.md, section 12; step К1-5) on the local stand, in a
 * transaction that is rolled back: the three ways in, people of one and of two companies, chosen ones, services that are over, the rules
 * of the list and its history, the person of a request, what the check costs. The middle of a run — client-stand.php, one moment —
 * client-gift-stand.php, HTTP — client-api-http.php and client-card-http.php.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-trial-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientInvites;
use skeeks\cms\ai\service\ClientRequests;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\Gifts;
use skeeks\cms\ai\service\models\AiClientInvite;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\models\CmsClientAccess;
use skeeks\cms\models\CmsCompany2user;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
$params['executorUrl'] = 'http://127.0.0.1:18795';
Yii::$app->set('jobs', new class {
    private int $n = 0;
    public function push(string $type, array $payload, array $options = []): object
    {
        return (object)['id' => 980000000 + getmypid() % 10000 * 1000 + ++$this->n];
    }
    public function cancel($job, $userId = null): void
    {
    }
});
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
$send = static fn(array $data = []): array => ChatApi::send($data + ['message' => 'Поручение', 'clientKey' => 'trial-' . bin2hex(random_bytes(9))], []);
$settled = static fn() => $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded'], ['and', ['not', ['space_deal_id' => null]], ['status' => ChatApi::ACTIVE]])->execute();
$keys = static fn(): array => array_column(Clients::profiles(), 'key');
$invite = static function (int $user, array $fields = []): array {
    $row = new AiClientInvite();
    $row->setAttributes(['user_id' => $user] + $fields);
    $row->save();
    return [$row, implode(' ', $row->getFirstErrors())];
};
$row = static fn(int $id): array => (new Query())->from(ClientInvites::TABLE)->where(['id' => $id])->one();
$deal = static fn(int $id, array $change) => $db->createCommand()->update('{{%cms_deal}}', $change, ['id' => $id])->execute();
$transaction = $db->beginTransaction();
try {
    $openType();
    $db->createCommand()->delete(ClientInvites::TABLE)->execute();
    $db->createCommand()->delete(Gifts::TABLE)->execute();

    // ---------- people of a company ----------
    [$anna, $boris, $stranger] = [$person('Анна'), $person('Борис'), $person('Прохожий')];
    foreach ([$anna, $boris, $stranger] as $i => $user) {
        $phone($user, '+7 000 900-00-0' . $i);
    }
    $firm = $company('Ромашка', [$anna, $boris]);
    $as($anna);
    $ok($code(fn() => Clients::profiles()) === 403 && str_contains($text, 'скоро откроется'), 'a contact of a company without a service: the door is closed');
    $a = $service($firm, null, 'SkeekS AI Ромашки');
    $ok($keys() === [(string)$a] && Clients::open() === (string)$a && $send()['chatId'] > 0, 'the company has got one: its contact comes in without any list and works in it');
    $settled();
    $as($stranger);
    $ok($code(fn() => Clients::open()) === 403 && $code(fn() => Clients::open((string)$a)) === 403, 'nobody else does');
    Space::enter($a);
    $ok($code(fn() => AiAccess::ensure()) === 403, 'nor past the profiles');
    $as(1);
    Clients::setPeople($a, Clients::CHOSEN);
    $as($boris);
    $ok($code(fn() => Clients::open()) === 403, 'only the chosen ones: a contact who is not chosen meets the closed door');
    $grant = new CmsClientAccess(['cms_user_id' => $boris, 'cms_deal_id' => $a]);
    $grant->setLevels([Clients::AREA => Clients::LEVEL]);
    $ok($grant->save() && $keys() === [(string)$a], 'chosen: he comes in');
    $as(1);
    Clients::setPeople($a, Clients::ALL);
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 0], ['id' => $boris])->execute();
    $ok(!Clients::admits($boris) && !Clients::uses($a, $boris), 'an account switched off never does');

    // ---------- two companies ----------
    $second = $company('Василёк', [$anna]);
    $b = $service($second, null, 'SkeekS AI Василька');
    $as($anna);
    $ok($keys() === [(string)$b, (string)$a] && array_column(Clients::profiles(), 'default') === [true, false] && Clients::open((string)$a) === (string)$a && Clients::open((string)$b) === (string)$b, 'a person of two companies: a profile of each, no personal one');
    $deal($a, ['end_at' => time() - 60]);
    $ok(Clients::open() === (string)$b && in_array((string)$a, $keys(), true), 'one is over: the other is opened, the first is there because of his chats');
    $deal($b, ['is_active' => 0]);
    $both = Clients::profiles();
    $ok(count($both) === 2 && !array_filter(array_column($both, 'active')) && !in_array(null, array_column($both, 'reason'), true) && count(array_filter(array_column($both, 'default'))) === 1, 'both do not work: he still comes in and reads why');
    Clients::open((string)$a);
    $chat = (int)(new Query())->from(ChatApi::CHAT)->where(['owner_id' => $anna, 'space_deal_id' => $a])->select('id')->scalar();
    $ok(ChatApi::chat($chat)['chatId'] === $chat && $code(fn() => $send(['chatId' => $chat])) === 409, 'the chats are open to read, orders are not');
    $ok($code(fn() => Clients::open('personal')) === 404 && Gifts::refusal($anna) === Clients::COMPANY_PAYS, 'and no personal profile appears instead');
    $deal($a, ['end_at' => time() + 86400]);
    $deal($b, ['is_active' => 1]);
    CmsCompany2user::findOne(['cms_company_id' => $second, 'cms_user_id' => $anna])->delete();
    $ok($keys() === [(string)$a], 'out of one company: the other stays');
    CmsCompany2user::findOne(['cms_company_id' => $firm, 'cms_user_id' => $anna])->delete();
    $ok($code(fn() => Clients::open()) === 403 && $code(fn() => Clients::open('personal')) === 403 && (new Query())->from(ChatApi::CHAT)->where(['id' => $chat, 'space_deal_id' => $a])->exists(), 'out of both: the closed door, not a personal profile; the chat stays with the service');

    // ---------- the list ----------
    $as(1);
    [$access, $error] = $invite($stranger, ['until_at' => UnitAccount::parseDay(UnitAccount::format('Y-m-d', time())), 'note' => '  знакомый  ']);
    $saved = $row((int)$access->id);
    $ok($error === '' && (int)$saved['until_at'] === UnitAccount::endOfDay(time()) && $saved['note'] === 'знакомый' && (int)$saved['created_by'] === 1 && $saved['removed_at'] === null, 'let in until today: to the end of the day, with the note and who has done it');
    $as($stranger);
    $ok($keys() === ['personal'] && Clients::profiles()[0]['gift'] !== null && $code(fn() => Clients::open((string)$a)) === 404 && Clients::open() === 'personal', 'he comes in to a personal profile with the gift and to nobody else\'s');
    $send();
    $settled();
    $own = Space::current();
    $ok($code(fn() => ChatApi::chat($chat)) === 404 && (int)UnitCrm::account((int)$own)['balance'] > 0, 'the first message makes his service; chats of others are not found');
    $as(1);
    $ok(str_contains($invite($stranger)[1], 'уже впущен до'), 'a second access of the same person is refused');
    $ok(str_contains($invite($anna, ['until_at' => time() - 2 * 86400])[1], 'сегодняшний день') && str_contains($invite(999999999)[1], 'не найден') && str_contains($invite($boris)[1], 'отключена') && str_contains($invite($anna, ['note' => str_repeat('я', 501)])[1], '500') && $invite($anna, ['until_at' => 'завтра'])[1] !== '', 'a day that is over, nobody, a switched off account, a long note, words for a date');
    $ok((new AiClientInvite(['user_id' => $stranger]))->save(false) === false, 'also when it is saved without the check of the form');
    CmsCompany2user::deleteAll(['cms_user_id' => $boris]);
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 1], ['id' => $boris])->execute();
    $contact = $person('Контакт');
    $link = new CmsCompany2user(['cms_company_id' => $firm, 'cms_user_id' => $contact, 'is_root' => 0]);
    $link->save();
    $ok(str_contains($invite($contact)[1], 'за счёт компании Ромашка'), 'a person who works through his company needs none');
    $params['client']['trial'] = ['max' => 1];
    $ok(str_contains($invite($anna)[1], 'у 1 человек'), 'the limit of people is a setting');
    $access->note = 'другая заметка';
    $access->until_at = time() + 5 * 86400;
    $ok($access->save() && $row((int)$access->id)['note'] === 'другая заметка', 'a change of an access that works does not need a place');
    $access->setAttributes(['user_id' => $anna, 'removed_at' => 5, 'current' => null]);
    $ok((int)$access->user_id === $stranger && $access->removed_at === null && (int)$access->current === 1, 'a form cannot put another person into it or take it back by a field');
    $over = static fn() => $db->createCommand()->update(ClientInvites::TABLE, ['until_at' => time() - 1], ['id' => $access->id])->execute();
    $over();
    $as($stranger);
    $ok($code(fn() => Clients::open()) === 403 && !Clients::uses((int)$own, $stranger) && (new Query())->from(ChatApi::CHAT)->where(['space_deal_id' => $own])->exists(), 'the term is over: closed at once, chats are kept');
    $ok(Clients::uses((int)$own, $stranger, true), 'only a run the executor already has goes on');
    $as(1);
    [$next, $error] = $invite($anna);
    $ok($error === '', 'his place is free for another person');
    $access->refresh();
    $access->until_at = time() + 86400;
    $ok(!$access->save() && str_contains($access->getFirstError('until_at'), 'у 1 человек'), 'to prolong it he needs a place again');
    $ok($next->delete() === 1 && $next->delete() === 0 && ($gone = $row((int)$next->id)) && $gone['current'] === null && (int)$gone['removed_by'] === 1 && (int)$gone['removed_at'] > 0, 'taken back: the row stays with who and when');
    $next->note = 'x';
    $ok(!$next->save(), 'and is not changed any more');
    [$again, $error] = $invite($stranger);
    $former = $row((int)$access->id);
    $ok($error === '' && $former['current'] === null && $former['removed_at'] !== null && $former['removed_by'] === null && count(AiClientInvite::find()->andWhere(['user_id' => $stranger])->all()) === 2, 'added again after the term: a new access, the former one is history');
    $as($stranger);
    $ok(Clients::open() === (string)$own, 'his service and chats are his again');
    $as(1);
    $states = static fn(string $state): array => array_map('intval', AiClientInvite::find()->state($state)->select('id')->orderBy('id')->column());
    $ok($states('acting') === [(int)$again->id] && $states('ended') === [] && $states('removed') === [(int)$access->id, (int)$next->id] && $states('') === [(int)$again->id], 'states of the list; the former ones only when asked for');

    // ---------- what an employee sees ----------
    $facts = ClientInvites::facts([$stranger, $contact, $boris]);
    $ok($facts[$stranger]['phone'] && $facts[$stranger]['balance'] > 0 && $facts[$stranger]['used'] !== null && $facts[$contact]['company'] === 'Ромашка' && !$facts[$contact]['phone'] && $facts[$boris] === ['company' => null, 'balance' => null, 'phone' => true, 'used' => null], 'the phone, the company, the units and the beginning of use');
    $ok(ClientInvites::state($stranger) === ['Впущен без срока', 'success'] && str_contains(ClientInvites::state($contact)[0], 'Ромашка') && ClientInvites::state($boris) === ['Не впущен', ''] && ClientInvites::state($anna) === ['Доступ убран', ''], 'one line about a person');
    $ref = 'skeeks-ai:' . $boris . ':' . str_repeat('k', 16);
    $ok(ClientRequests::personOf('api', $ref) === $boris && ClientRequests::personOf('form', $ref) === null && ClientRequests::personOf('api', 'x' . $ref) === null && ClientRequests::personOf('api', $ref . "\n") === null && ClientRequests::personOf('api', 'skeeks-ai:0:' . str_repeat('k', 16)) === null, 'the person of a request — only from the record of its source');

    // ---------- the cost ----------
    $price = static function (callable $call) use ($db): array {
        $before = (int)$db->createCommand("SHOW SESSION STATUS LIKE 'Questions'")->queryOne()['Value'];
        $start = hrtime(true);
        for ($i = 0; $i < 50; $i++) {
            $call();
        }
        $time = (hrtime(true) - $start) / 50e6;
        return [((int)$db->createCommand("SHOW SESSION STATUS LIKE 'Questions'")->queryOne()['Value'] - $before - 1) / 50, round($time, 2)];
    };
    $params['client']['users'] = [];
    $cost = [];
    foreach (['by the list' => $stranger, 'by a company' => $contact, 'closed' => $boris] as $what => $user) {
        $cost[$what] = $price(fn() => Clients::admits($user));
    }
    $cost['the service of a company'] = $price(fn() => Clients::uses($a, $contact));
    $cost['a personal service'] = $price(fn() => Clients::uses((int)$own, $stranger));
    foreach ($cost as $what => [$questions, $ms]) {
        echo "   $what: $questions statements, $ms ms\n";
    }
    $ok(max(array_column($cost, 0)) <= 12 && max(array_column($cost, 1)) < 25, 'the door costs a few short statements');
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 900) . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
}
echo $exit ? "FAILED\n" : "OK: $checks checks\n";
exit($exit);
