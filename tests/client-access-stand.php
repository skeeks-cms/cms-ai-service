<?php
/**
 * Who comes into SkeekS AI (platform-plan crm/ai-client.md, section 12; step К1-5) on the local stand, in a transaction that is rolled back:
 * only the core's dealAccess decides — a contact without access, a role without and with the area, the area on a service, full access to
 * a company given and taken, the area closed in the service and in the type, two companies, services that do not work, a personal service
 * made the ordinary way, people of the params; «Впустить» from the deal of a request; what the check costs. One moment —
 * client-gift-stand.php, the middle of a run — client-stand.php, HTTP — client-api-http.php and client-card-http.php.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-access-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientLetInForm;
use skeeks\cms\ai\service\ClientRequests;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\Gifts;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitForm;
use skeeks\cms\ai\service\UnitServiceForm;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsLead;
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
$deal = static fn(int $id, array $change) => $db->createCommand()->update('{{%cms_deal}}', $change, ['id' => $id])->execute();
/** [is he let in, the keys of his profiles] of a person, by the same answers of the list, of one service and of the counting. */
$sees = static function (int $user, int $service) use ($as, $code, $keys): bool {
    $as($user);
    $one = Clients::uses($service, $user);
    if ($one !== in_array($user, Clients::people($service), true) || $one !== ($code(fn() => Clients::open((string)$service)) === 200)) {
        throw new RuntimeException('FAILED: the answers about one service differ');
    }
    Space::enter(null);
    return $one;
};
$transaction = $db->beginTransaction();
try {
    $openType();
    $db->createCommand()->delete(Gifts::TABLE)->execute();
    $access = Yii::$app->dealAccess;

    // ---------- people of a company: only a given access ----------
    [$anna, $boris, $stranger] = [$person('Анна'), $person('Борис'), $person('Прохожий')];
    foreach ([$anna, $boris, $stranger] as $i => $user) {
        $phone($user, '+7 000 900-00-0' . $i);
    }
    $firm = $company('Ромашка', [$anna, $boris], false);
    $a = $service($firm, null, 'SkeekS AI Ромашки');
    $as($anna);
    $ok($code(fn() => Clients::profiles()) === 403 && str_contains($text, 'скоро откроется') && !$sees($anna, $a), 'a contact without a given access: the door is closed');
    Space::enter($a);
    $ok($code(fn() => AiAccess::ensure()) === 403, 'also past the profiles');
    $grant = $allow($anna, $a, null, ['tasks' => 30, 'billing' => 10]);
    $ok($access->level($anna, $a, 'tasks') === 30 && !$sees($anna, $a) && $code(fn() => Clients::profiles()) === 403, 'a role without the area «SkeekS AI»: other areas of the service, not the chat');
    $grant->delete();
    $grant = $allow($anna, $a);
    $ok($sees($anna, $a) && !$sees($boris, $a), 'the area on this service lets him in, and nobody else');
    $as($anna);
    $ok($keys() === [(string)$a] && Clients::open() === (string)$a && $send()['chatId'] > 0, 'his profile is of the company, without a personal one; he works in it');
    $settled();
    $chat = (int)(new Query())->from(ChatApi::CHAT)->where(['owner_id' => $anna, 'space_deal_id' => $a])->select('id')->scalar();
    $grant->delete();
    $ok(!$sees($anna, $a) && $code(fn() => Clients::open('personal')) === 403 && (new Query())->from(ChatApi::CHAT)->where(['id' => $chat])->exists(), 'taken away: the closed door, no personal profile instead; the chat stays');
    $role = new skeeks\cms\models\CmsDealRole(['name' => 'Проверка чата', 'code' => 'ai-check-' . getmypid()]);
    $role->setLevels([Clients::AREA => Clients::LEVEL]);
    if (!$role->save()) {
        throw new RuntimeException(implode(' ', $role->getFirstErrors()));
    }
    $byRole = new skeeks\cms\models\CmsClientAccess(['cms_user_id' => $anna, 'cms_deal_id' => $a, 'cms_deal_role_id' => $role->id]);
    $ok($byRole->save() && $sees($anna, $a), 'a role with the area lets in');
    $byRole->delete();
    $full = $allow($anna, null, $firm, 'full');
    $ok($sees($anna, $a) && (int)CmsCompany2user::findOne(['cms_company_id' => $firm, 'cms_user_id' => $anna])->is_root === 1, 'full access to the company lets in to its service');
    $later = $service($firm, null, 'SkeekS AI Ромашки, вторая');
    $ok($sees($anna, $later), 'and to a service made later');
    $deal($later, ['cms_company_id' => $company('Другая', [], false)]);
    $full->delete();
    $ok(!$sees($anna, $a), 'full access taken off: closed');
    $full = $allow($anna, $a, null, 'full');
    $ok($sees($anna, $a), 'full access to the one service as well');

    // ---------- the area is closed ----------
    $access->saveDealOpenLevels(CmsDeal::findOne($a), [Clients::AREA => 0]);
    $ok(!$sees($anna, $a), 'closed in the service: nobody, whatever he was given');
    $db->createCommand()->delete('{{%cms_deal_area}}', ['cms_deal_id' => $a])->execute();
    $openType(false);
    $ok(!$sees($anna, $a) && $code(fn() => Clients::open()) === 403, 'not open in the type: nobody');
    $openType();
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 0], ['id' => $anna])->execute();
    $ok(!Clients::admits($anna) && !Clients::uses($a, $anna) && Clients::people($a) === [], 'an account switched off never');
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 1], ['id' => $anna])->execute();

    // ---------- two companies, services that do not work ----------
    $second = $company('Василёк', [$anna]);
    $b = $service($second, null, 'SkeekS AI Василька');
    $as($anna);
    $ok($keys() === [(string)$b, (string)$a] && array_column(Clients::profiles(), 'default') === [true, false], 'two companies: a profile of each, no personal one');
    $deal($a, ['end_at' => time() - 60]);
    $ok(Clients::open() === (string)$b && in_array((string)$a, $keys(), true), 'one is over: the other is opened, the first is there because of his chats');
    $deal($b, ['is_active' => 0]);
    $both = Clients::profiles();
    $ok(count($both) === 2 && !array_filter(array_column($both, 'active')) && !in_array(null, array_column($both, 'reason'), true) && count(array_filter(array_column($both, 'default'))) === 1, 'both do not work: he still comes in and reads why');
    Clients::open((string)$a);
    $ok(ChatApi::chat($chat)['chatId'] === $chat && $code(fn() => $send(['chatId' => $chat])) === 409, 'the chats are open to read, orders are not');
    $ok($code(fn() => Clients::open('personal')) === 404 && Gifts::refusal($anna) === Clients::COMPANY_PAYS, 'and no personal profile appears instead');
    CmsCompany2user::findOne(['cms_company_id' => $second, 'cms_user_id' => $anna])->delete();
    $ok($keys() === [(string)$a], 'out of one company: the other stays');

    // ---------- a personal service, made the ordinary way ----------
    $as(1);
    $form = new UnitServiceForm(['cms_user_id' => $stranger, 'commit' => true]);
    $ok($form->validate() && $form->accountId > 0, 'an employee makes a service «SkeekS AI» for a person: «Добавить», «Частное лицо»');
    $own = (int)$form->deal->id;
    $units = new UnitForm(['scenario' => UnitForm::GRANT, 'deal' => $form->deal, 'commit' => true, 'units' => '300 000', 'end_date' => UnitAccount::format('Y-m-d', time() + 14 * 86400)]);
    $ok($units->validate() && (int)UnitCrm::account($own)['balance'] === 300000, 'and gives units until a day: «Начислить»');
    $ok($sees($stranger, $own) && !$sees($stranger, $a), 'the service of his own lets him in, the list of the params is empty');
    $as($stranger);
    $ok($keys() === [(string)$own] && Clients::profiles()[0]['kind'] === 'personal' && Clients::open('personal') === (string)$own && $send()['chatId'] > 0 && !(new Query())->from(Gifts::TABLE)->where(['user_id' => $stranger])->exists(), 'his personal profile, orders are taken, no gift beside it');
    $settled();
    foreach (['over' => ['end_at' => time() - 60], 'switched off' => ['is_active' => 0]] as $what => $change) {
        $deal($own, $change);
        $mine = Clients::profiles();
        $ok(count($mine) === 1 && !$mine[0]['active'] && $mine[0]['reason'] !== null && Clients::open() === (string)$own && count(ChatApi::chat(null)['history']) > 0 && $code(fn() => $send()) >= 409, "$what: he comes in to read and to be told");
        $deal($own, ['is_active' => 1, 'end_at' => time() + 86400]);
    }
    $as($boris);
    $given = $allow($boris, $own);
    $ok($sees($boris, $own) && Clients::profiles()[0]['kind'] === 'company', 'a service of another person he was given access to: somebody else pays');
    $given->delete();
    $access->saveDealOpenLevels(CmsDeal::findOne($own), [Clients::AREA => 0]);
    $params['client']['users'] = [$stranger, $boris];
    $as($stranger);
    $ok($keys() === ['personal'] && !Clients::profiles()[0]['active'] && str_contains(Clients::profiles()[0]['reason'], 'закрыта') && Clients::open() === 'personal' && $code($send) === 409, 'his own service closed in its card: no second one with a new gift, though the params let him in');
    $db->createCommand()->delete('{{%cms_deal_area}}', ['cms_deal_id' => $own])->execute();

    // ---------- the params: people without a service ----------
    $as($boris);
    $ok($keys() === ['personal'] && Clients::profiles()[0]['gift'] !== null, 'a contact without access counts as a person without a service: listed, he has a personal profile with a gift');
    $params['client']['users'] = [];
    $ok($code(fn() => Clients::open()) === 403, 'not listed: closed');

    // ---------- «Впустить» from a deal ----------
    $consent = ['accepted' => true, 'document' => 'https://skeeks-ai.ru/consent', 'version' => '1'];
    $request = static function (int $user) use ($as, $consent): CmsLead {
        $as($user);
        ClientRequests::create(['kind' => 'access', 'key' => bin2hex(random_bytes(12)), 'comment' => 'человек №1', 'consent' => $consent]);
        $as(1);
        return CmsLead::find()->andWhere(['like', 'source_ref', 'skeeks-ai:' . $user . ':%', false])->orderBy(['id' => SORT_DESC])->one();
    };
    $guest = $person('Гость');
    $phone($guest, '+7 926 900-00-01');
    $phone($guest, '+7 926 900-00-02', false);
    $lead = $request($guest);
    $ok(Clients::standing($guest)['kind'] === 'none' && ($window = ClientLetInForm::forLead((int)$lead->id)) && (int)$window->person->id === $guest && $window->units === 500000 && $window->end_date === UnitAccount::format('Y-m-d', time() + 30 * 86400), 'the window of the deal: the person of the request, units and the term of a gift');
    $window->load(['AiLetIn' => ['form_key' => $window->form_key, 'units' => '250 000', 'end_date' => UnitAccount::format('Y-m-d', time() + 7 * 86400), 'person' => 1, 'lead' => 1]]);
    $window->commit = true;
    $ok($window->validate() && (int)$window->person->id === $guest, 'saved; a person sent in the form means nothing');
    $made = CmsDeal::findOne($window->dealId);
    $entry = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => UnitCrm::account((int)$made->id)['id']])->all();
    $ok((int)$made->cms_user_id === $guest && $made->cms_company_id === null && (int)$made->cms_lead_id === (int)$lead->id && (int)$made->end_at === UnitAccount::endOfDay(time() + 7 * 86400) && count($entry) === 1 && (int)$entry[0]['amount'] === 250000 && (int)$entry[0]['created_by'] === 1, 'an ordinary personal service: his, tied to the deal, the units until the day, one entry of the journal by the employee');
    $ok((int)(new Query())->from(Gifts::TABLE)->where(['user_id' => $guest])->count() === 1, 'the confirmed phone is remembered, the other one is not');
    $ok($window->validate() && (int)CmsDeal::find()->andWhere(['cms_user_id' => $guest])->count() === 1, 'the same form again: the same service');
    $other = ClientLetInForm::forLead((int)$lead->id);
    $other->commit = true;
    $ok(!$other->validate() && str_contains($other->getFirstError('units'), 'уже есть личная услуга'), 'another window: told that he has a service');
    $ok($sees($guest, (int)$made->id) && Clients::standing($guest)['kind'] === 'personal', 'he is in');
    foreach (['units' => ['units' => '0'], 'words' => ['units' => 'много'], 'a day that is over' => ['end_date' => '2020-01-01'], 'no key' => ['form_key' => 'x']] as $what => $fields) {
        $bad = ClientLetInForm::forLead((int)$request($person('Ошибка'))->id);
        $bad->setAttributes($fields);
        $bad->commit = true;
        $ok(!$bad->validate() && $bad->dealId === null && Clients::standing((int)$bad->person->id)['kind'] === 'none', "a wrong form ($what): refused, nothing is made");
    }
    // The same phone later at another account.
    $twin = $person('Двойник');
    $phone($twin, '8 926 900 00 01');
    $params['client']['users'] = [$twin];
    $as($twin);
    Clients::open();
    $ok($code($send) === 409 && str_contains($text, 'уже выдавались'), 'no gift for the phone of a person who was let in');
    $params['client']['users'] = [];
    $as(1);
    $ok(Gifts::letIn($twin, 1000, time() + 86400, UnitAccount::formKey())['repeated'] === false, 'an employee may still let him in');
    $nophone = $person('Без телефона');
    Gifts::letIn($nophone, 1000, time() + 86400, UnitAccount::formKey());
    $phone($nophone, '+7 926 900-00-05');
    $params['client']['users'] = [$nophone];
    $as($nophone);
    $ok(count($keys()) === 1 && Clients::profiles()[0]['kind'] === 'personal' && !isset(Clients::profiles()[0]['gift']) && !(new Query())->from(Gifts::TABLE)->where(['user_id' => $nophone])->exists(), 'let in without a phone: having confirmed one later he gets no gift, he has his service');
    $params['client']['users'] = [];
    // Who is not to get a personal service.
    $lead = $request($boris);
    $standing = Clients::standing($boris);
    $window = ClientLetInForm::forLead((int)$lead->id);
    $window->commit = true;
    $ok($standing['kind'] === 'contact' && $standing['deal'] === $a && $standing['name'] === 'Ромашка' && !$window->validate() && str_contains($window->getFirstError('units'), 'Дайте ему доступ') && !CmsDeal::find()->andWhere(['cms_user_id' => $boris])->exists(), 'a contact of a company with a service: told to give him access there, no personal service');
    $given = $allow($boris, $a);
    $ok(Clients::standing($boris)['kind'] === 'company' && str_contains((string)Gifts::letInRefusal($boris), 'за счёт услуги №' . $a), 'access given: he works at its expense');
    $ok(ClientLetInForm::forLead(999999999) === null && ClientRequests::personOf('api', 'x' . $lead->source_ref) === null && ClientRequests::personOf('form', $lead->source_ref) === null, 'other deals have no such window');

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
    $nobody = $person('Никто');
    $cost = ['the door, open' => $price(fn() => Clients::admits($boris)), 'the door, closed' => $price(fn() => Clients::admits($nobody))];
    $cost['a service of a company'] = $price(fn() => Clients::uses($a, $boris));
    $cost['a personal service'] = $price(fn() => Clients::uses((int)$own, $stranger));
    foreach ($cost as $what => [$questions, $ms]) {
        echo "   $what: $questions statements, $ms ms\n";
    }
    $ok(max(array_column($cost, 0)) <= 3 && max(array_column($cost, 1)) < 25, 'the check costs a few short statements');
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 900) . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
}
echo $exit ? "FAILED\n" : "OK: $checks checks\n";
exit($exit);
