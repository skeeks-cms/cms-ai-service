<?php
/**
 * The life of a site after it has been given to the client (SiteLife, SitePaid, SiteRemoval; docs/site-order.md, «Жизнь сайта»), in process: bills that extend the service, notices
 * to the employee, the mark «в разработке», the removal. Bills and payments are real ones of skeeks/cms-shop, sites are a test double (support/site-kind.php). Days pass by moving
 * the dates back. Everything is written in one transaction that is rolled back; nothing leaves the stand.
 *
 *   SKEEKS_AI_TEST=local php tests/site-life-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\Approval;
use skeeks\cms\ai\service\EngineLimits;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteHandovers;
use skeeks\cms\ai\service\SiteHandoverTerm;
use skeeks\cms\ai\service\SiteHandoverWords;
use skeeks\cms\ai\service\SiteLife;
use skeeks\cms\ai\service\SiteOrders;
use skeeks\cms\ai\service\SitePaid;
use skeeks\cms\ai\service\SiteRemoval;
use skeeks\cms\ai\service\SiteTalkAfter;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\communication\models\CmsCommMessage;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsUser;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\payment\PaymentAllocator;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
require_once __DIR__ . '/support/site-kind.php';
Yii::$app->params['cmsAiTargets'] = ['kinds' => ['quick_site' => ['class' => TestSiteTarget::class]]];
$db = Yii::$app->db;
Yii::$app->params['cmsAi']['siteApproval'] = true;
$checks = $exit = 0;
$ok = static function (bool $condition, string $what, $more = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ' ' . mb_substr(json_encode($more, JSON_UNESCAPED_UNICODE) ?: '', 0, 1200));
    }
    echo 'ok ' . ++$checks . " — $what\n";
};
$transaction = $db->beginTransaction();
try {
    $as(1);
    $siteId = (int)Yii::$app->skeeks->site->id;
    SiteOrders::turn(true, 1);
    // Orders of the stand itself are not looked at.
    $db->createCommand()->update(SiteOrders::TABLE, ['handed_at' => null, 'target' => null])->execute();
    $db->createCommand()->delete(SiteLife::TABLE)->execute();
    TestSiteTarget::$makers = [1];
    $company = $db->createCommand()->insert('{{%cms_company}}', ['name' => 'Проверка оплаты сайта', 'created_at' => time()])->execute() ? (int)$db->lastInsertID : 0;
    $brief = SiteBrief::merge(SiteBrief::blank(), ['kind' => 'venue', 'set' => array_map(static fn(string $f, $v): array => ['field' => $f, 'value' => $v, 'from' => 'said'], array_keys($set = ['about.what' => 'Кофейня', 'about.name' => 'Зерно']), $set)])[0];
    $type = (int)(new Query())->from('{{%cms_deal_type}}')->select('id')->scalar();
    $service = static function (array $more = []) use ($db, $type, $company): int {
        $db->createCommand()->insert('{{%cms_deal}}', $more + ['cms_deal_type_id' => $type, 'cms_company_id' => $company, 'name' => 'Быстрый сайт', 'description' => '', 'amount' => 9900, 'currency_code' => 'RUB', 'is_periodic' => 1, 'period' => 'year', 'is_active' => 1, 'start_at' => time(), 'created_at' => time()])->execute();
        return (int)$db->lastInsertID;
    };
    $n = 0;
    // A deal with a built site and its service; `given` — the client has the link and the free days have begun.
    $make = static function (?int $of = null, bool $given = true, array $lead = []) use ($db, $brief, $person, $siteId, $service, &$n): array {
        $db->createCommand()->insert('{{%cms_lead}}', $lead + ['name' => 'SkeekS Сайт: жизнь', 'description' => '', 'status' => CmsLead::STATUS_NEW, 'source_type' => CmsLead::SOURCE_API, 'source_ref' => 'skeeks-site:' . str_repeat('e', 32) . ':life-' . getmypid() . '-' . ++$n,
            'source_data' => json_encode(['kind' => 'site', 'text' => '', 'brief' => $brief], JSON_UNESCAPED_UNICODE), 'cms_user_id' => $person('Анна'), 'cms_site_id' => $siteId, 'executor_id' => 1, 'created_at' => time(), 'updated_at' => time()])->execute();
        $id = (int)$db->lastInsertID;
        $of ??= $service();
        $made = SiteOrders::create($id, ['code' => 'life-' . $n]);
        $site = array_key_last(TestSiteTarget::$sites);
        TestSiteTarget::$sites[$site]['development'] = true;
        TestSiteTarget::$services[$site] = $of;
        SiteLife::register($id);
        (new ReflectionMethod(SiteBrief::class, 'change'))->invoke(null, $made['project'], null, static fn(array $b): array => [['state' => 'made', 'built' => true] + $b, []]);
        if ($given && ($why = SiteHandovers::byHand(CmsLead::findOne($id))) !== null) {
            throw new RuntimeException($why);
        }
        return [$id, $of, $site, $made['project']];
    };
    $ends = static fn(int $service): ?int => ($v = (new Query())->from('{{%cms_deal}}')->select('end_at')->where(['id' => $service])->scalar()) ? (int)$v : null;
    // $days have passed for this service: its dates, those of the order, of its bills and of what has been told are so much earlier.
    $pass = static function (int $service, int $days) use ($db): void {
        $s = $days * 86400;
        $db->createCommand("UPDATE {{%cms_deal}} SET end_at = end_at - $s, start_at = start_at - $s WHERE id = $service")->execute();
        $db->createCommand("UPDATE {{%cms_ai_site_event}} SET ref = IF(kind IN ('soon','today','remove'), ref - $s, ref), end_at = end_at - $s, was_at = was_at - $s, created_at = created_at - $s WHERE cms_deal_id = $service ORDER BY id")->execute();
        $db->createCommand("UPDATE {{%cms_web_notify}} SET event_key = NULL WHERE event_key LIKE 'cms-ai.site:$service:%'")->execute();
    };
    $told = static fn(int $service, string $what = ''): array => (new Query())->from('{{%cms_web_notify}}')->where(['like', 'event_key', "cms-ai.site:$service:$what%", false])->orderBy(['id' => SORT_ASC])->all();
    $paySystem = (int)(new Query())->from('{{%shop_pay_system}}')->select('id')->scalar();
    $bill = static function (int|array $services, float $amount, array $more = []) use ($db, $paySystem, $company): int {
        $db->createCommand()->insert('{{%shop_bill}}', $more + ['shop_pay_system_id' => $paySystem, 'cms_company_id' => $company, 'amount' => $amount, 'currency_code' => 'RUB', 'created_at' => time(), 'code' => 'life-' . uniqid('', true)])->execute();
        $id = (int)$db->lastInsertID;
        foreach ((array)$services as $s) {
            $db->createCommand()->insert('{{%cms_deal2bill}}', ['cms_deal_id' => $s, 'shop_bill_id' => $id, 'created_at' => time()])->execute();
        }
        return $id;
    };
    // The money has come to the bill, $ago days ago. The events of the shop wait for the end of the outer transaction: here they are let go.
    $pay = static function (int $bill, float $amount, int $ago = 0, array $more = []) use ($company): int {
        $p = new ShopPayment();
        $p->setAttributes($more + ['is_debit' => 1, 'amount' => $amount, 'currency_code' => 'RUB', 'comment' => 'life', 'cms_company_id' => $company, 'operation_at' => time() - $ago * 86400], false);
        $p->bills = [$bill];
        if (!$p->save()) {
            throw new RuntimeException(json_encode($p->errors, JSON_UNESCAPED_UNICODE));
        }
        PaymentAllocator::flushPending();
        return (int)$p->id;
    };
    $morning = (new DateTimeImmutable('now', UnitAccount::dayZone()))->setTime(10, 0)->getTimestamp();
    $sweep = static fn(?int $now = null): array => SiteLife::sweep($now ?? $morning);
    $date = static fn(?int $t): ?string => $t === null ? null : UnitAccount::format('Y-m-d H:i:s', $t);
    $plus = static fn(int $from, string $what): string => (new DateTimeImmutable('@' . $from))->setTimezone(UnitAccount::dayZone())->modify($what)->format('Y-m-d') . ' 23:59:59';
    $lead = static fn(int $id): CmsLead => CmsLead::findOne($id);
    $card = static fn(int $id): string => SiteTalkAfter::cardBlock($lead($id));

    // ---------- the rule of the date ----------
    $at = static fn(string $s): int => (new DateTimeImmutable($s, UnitAccount::dayZone()))->getTimestamp();
    foreach ([['2027-01-04 23:59:59', '2027-01-01 12:00', 'year', 1, '2028-01-04', 'оплата до срока — год от его конца'], ['2027-01-04 23:59:59', '2027-01-04 23:00', 'year', 1, '2028-01-04', 'в последний день — тоже'], ['2027-01-04 23:59:59', '2027-01-20 09:00', 'year', 1, '2028-01-20', 'после срока — год от дня оплаты'],
                 [null, '2027-01-20 09:00', 'year', 1, '2028-01-20', 'срока не было — от дня оплаты'], ['2027-01-04 23:59:59', '2027-01-01 12:00', 'year', 2, '2029-01-04', 'оплачено два года'], ['2027-01-31 23:59:59', '2027-01-01 12:00', 'month', 1, '2027-02-28', 'месяц от 31 января'], ['2028-02-29 23:59:59', '2028-02-01 12:00', 'year', 1, '2029-02-28', 'год от 29 февраля']] as [$end, $paid, $period, $count, $right, $what]) {
        $ok($date(SitePaid::until($end ? $at($end) : null, $at($paid), $period, $count)) === $right . ' 23:59:59', $what);
    }

    // ---------- the text ----------
    [$l, $s] = $make(null, false);
    $until = SiteHandoverTerm::end(time());
    $url = SiteHandovers::state($lead($l))['url'];
    $ok(SiteHandoverWords::text($url, $until) === "Здравствуйте! Ваш сайт готов, посмотрите: $url. Первые 7 дней он работает бесплатно, до " . SiteHandoverWords::day($until) . '. Если захочется что-то поправить, просто напишите в ответ.', 'текст клиенту — утверждённый, дословно', SiteHandoverWords::text($url, $until));

    // ---------- the price ----------
    $ok(SiteOrders::price() === 19990.0 && (TestSiteTarget::$sites[(int)explode(':', SiteOrders::row($l)['target'])[1]]['owner']['price'] ?? null) === 19990.0, 'услуга сайта по заявке заводится с ценой года');
    Yii::$app->params['cmsAi']['client']['siteOrder'] = ['price' => 21990];
    $terms = static fn(string $price): string => "Первые 7 дней готовый сайт работает бесплатно, дальше $price в год, свой домен внутри.";
    $ok(SiteOrders::price() === 21990.0 && SiteOrders::differs($terms("19\u{00A0}990\u{00A0}₽")) && !SiteOrders::differs($terms("21\u{00A0}990\u{00A0}₽")) && !SiteOrders::differs('Цена на странице.'), 'другая цена — в одном параметре; страница обещает прежнюю — заметно');
    unset(Yii::$app->params['cmsAi']['client']['siteOrder']);
    $ok(!SiteOrders::differs($terms("19\u{00A0}990\u{00A0}₽")), 'слова страницы сейчас совпадают с CRM');

    // ---------- «в разработке» ----------
    $target = SiteOrders::row($l)['target'];
    [, , $site, $project] = [$l, $s, (int)explode(':', $target)[1], (int)SiteOrders::row($l)['ai_project_id']];
    $ok(Approval::preset($project) === Approval::AUTO, 'пока сайт не передан, помощник не спрашивает');
    $msg = static function (int $lead, string $status) use ($db, $siteId): int {
        $db->createCommand()->insert(CmsCommMessage::tableName(), array_intersect_key(['cms_comm_conversation_id' => (int)(new Query())->from('{{%cms_comm_conversation}}')->select('id')->scalar(), 'cms_comm_account_id' => (int)(new Query())->from('{{%cms_comm_account}}')->select('id')->scalar(), 'cms_site_id' => $siteId, 'channel' => 'email', 'direction' => 'out', 'status' => $status, 'created_at' => time(), 'updated_at' => time(), 'body_text' => 'life', 'external_id' => uniqid('life-', true)], CmsCommMessage::getTableSchema()->columns))->execute();
        $id = (int)$db->lastInsertID;
        SiteHandovers::mark($lead, 1, $id, null);
        return $id;
    };
    foreach ([CmsCommMessage::STATUS_QUEUED, CmsCommMessage::STATUS_FAILED, CmsCommMessage::STATUS_UNKNOWN] as $status) {
        $msg($l, $status);
        $sweep();
        $ok(TestSiteTarget::$given === [] && Approval::preset($project) === Approval::AUTO, "сообщение $status: отметка на месте");
    }
    $msg($l, CmsCommMessage::STATUS_SENT);
    $ok(Approval::preset($project) === Approval::ASK && TestSiteTarget::$given === [$site], 'сообщение ушло: помощник спрашивает сразу, не дожидаясь задания');
    $sweep();
    TestSiteTarget::$sites[$site]['development'] = true;
    $msg($l, CmsCommMessage::STATUS_SENT);
    $sweep();
    SiteLife::givenNow(SiteOrders::row($l));
    $ok(TestSiteTarget::$given === [$site] && Approval::preset($project) === Approval::AUTO, 'сотрудник вернул отметку: повторная передача её не трогает');
    [$l2, , $site2, $project2] = $make();
    $ok(TestSiteTarget::$given === [$site, $site2] && Approval::preset($project2) === Approval::ASK, '«Передал сам» снимает отметку тоже');

    // ---------- notices: days 0, 5, 7, 8, 20, 21 ----------
    [$l, $s, $site] = $make();
    $free = $ends($s);
    $ok($date($free) === $plus(time(), '+7 days') && $sweep()['told'] === 0 && $told($s) === [], 'день передачи: семь дней, никого не тревожим');
    $pass($s, 4);
    $ok($sweep()['told'] === 0, 'день 4: тихо');
    $pass($s, 1);
    $ok($sweep($morning - 2 * 3600)['told'] === 0, 'день 5, 8 утра: ещё рано');
    $ok($sweep()['told'] === 1 && $sweep()['told'] === 0 && count($t = $told($s, 'soon')) === 1 && (int)$t[0]['cms_user_id'] === 1 && str_contains($t[0]['name'], SiteHandoverWords::day($ends($s))) && $t[0]['model_id'] == $l, 'день 5: ответственному — за два дня, один раз', $t);
    $pass($s, 1);
    $ok($sweep()['told'] === 0, 'день 6: второй раз не напоминаем');
    $pass($s, 1);
    $ok($sweep()['told'] === 1 && $sweep()['told'] === 0 && str_contains($told($s, 'today')[0]['name'], 'сегодня работает последний день'), 'день 7: сегодня последний день');
    $pass($s, 1);
    TestSiteTarget::$sites[$site]['reason'] = 'Сайт отключён.';
    $ok($sweep()['told'] === 0 && str_contains($card($l), 'Удалить его можно с ') && !str_contains($card($l), 'admin-site-handover/remove'), 'день 8: отключён, хранится; кнопки удаления нет', $card($l));
    $pass($s, 12);
    $ok($sweep()['told'] === 0 && SiteRemoval::refusal($lead($l)) !== null, 'день 20: ещё хранится');
    $pass($s, 1);
    $ok($sweep()['told'] === 1 && $sweep()['told'] === 0 && str_contains($told($s, 'remove')[0]['name'], '14 дней'), 'день 21: пора удалить, один раз');
    $ok(str_contains($card($l), 'admin-site-handover') && str_contains($card($l), 'Удалить сайт') && isset(TestSiteTarget::$sites[$site]), 'в сделке — кнопка; сам сайт никто не удалил');

    // ---------- the bill: before the term, after it, after the 21st day ----------
    $db->createCommand()->update('{{%cms_deal}}', ['is_active' => 1], ['id' => $s])->execute();
    $b = $bill($s, 9900);
    $pay($b, 9900);
    $ok($date($ends($s)) === $plus(time(), '+1 year') && (new Query())->from(SiteLife::TABLE)->where(['kind' => 'bill', 'cms_deal_id' => $s])->count() == 1, 'оплатили после 21-го дня: год со дня оплаты', $date($ends($s)));
    $ok((int)$told($s, 'remove')[0]['is_read'] === 1 && SiteRemoval::refusal($lead($l)) === 'Услуга сайта действует до ' . SiteHandoverWords::day($ends($s)) . '.' && $sweep()['told'] === 0, 'напоминание об удалении погашено, удалить нельзя');
    $ok(str_contains(SiteRemoval::start($lead($l), $ends($s), 'https://x') ?? '', 'действует до') && TestSiteTarget::$removed === [], 'и мимо окна');

    // The site has not come on.
    $ok($told($s, 'trouble') === [] && str_contains($card($l), 'Сейчас сайт не работает: Сайт отключён.') && str_contains($card($l), "Счёт №$b продлил услугу."), 'сразу видно в сделке, что оплачен, но ещё не работает');
    $db->createCommand()->update(SiteLife::TABLE, ['created_at' => time() - 86400], ['kind' => 'bill', 'cms_deal_id' => $s])->execute();
    $sweep();
    $sweep();
    $ok(count($t = $told($s, 'trouble')) === 1 && str_contains($t[0]['name'], 'но не работает') && str_contains($t[0]['comment'], 'Сайт отключён.') && $date($ends($s)) === $plus(time(), '+1 year'), 'не включился: сотруднику один раз и с причиной, срок остаётся');
    unset(TestSiteTarget::$sites[$site]['reason']);
    $sweep();
    $ok((new Query())->from(SiteLife::TABLE)->where(['kind' => 'bill', 'cms_deal_id' => $s])->select('done_at')->scalar() !== null && !str_contains($card($l), 'не работает'), 'включился: больше не следим');

    // The same bill again and again.
    $was = $ends($s);
    $event = new skeeks\cms\shop\payment\AllocationEvent(['name' => 'billPaid', 'bill' => ShopBill::findOne($b), 'eventKey' => 'again']);
    for ($i = 0; $i < 3; $i++) {
        yii\base\Event::trigger(PaymentAllocator::class, 'billPaid', $event);
        ShopBill::findOne($b)->save(false);
        $sweep();
    }
    foreach (ShopPayment::find()->where(['comment' => 'life'])->all() as $p) {
        $p->save();
    }
    PaymentAllocator::flushPending();
    $ok($ends($s) === $was, 'повтор события, сохранения счёта и платежа, три прохода задания: срок тот же');

    // The money goes away.
    $p = ShopPayment::find()->where(['comment' => 'life'])->orderBy(['id' => SORT_DESC])->one();
    $p->delete();
    PaymentAllocator::flushPending();
    $sweep();
    $ok(ShopBill::findOne($b)->paid_at === null && $ends($s) === $was && count($t = $told($s, 'unpaid')) === 1 && str_contains($t[0]['name'], "Счёт №$b больше не оплачен") && str_contains($card($l), 'больше не оплачен, срок оставлен'), 'платёж отменили: сайт работает, сотрудник знает, один раз', $t);
    $pay($b, 9900);
    $ok($ends($s) === $was && !str_contains($card($l), 'больше не оплачен'), 'оплатили тот же счёт снова: второй раз не продлевает');
    $out = new ShopPayment();
    $out->setAttributes(['is_debit' => 0, 'amount' => 9900, 'currency_code' => 'RUB', 'comment' => 'life', 'cms_company_id' => $company], false);
    $out->save();
    $db->createCommand()->insert('{{%cms_deal2payment}}', ['cms_deal_id' => $s, 'shop_payment_id' => $out->id, 'created_at' => time()])->execute();
    $sweep();
    $sweep();
    $ok($ends($s) === $was && count($told($s, 'refund')) === 1, 'возврат отдельным платежом: срок не тронут, сотрудник знает');

    // Before the end of the free days.
    [$l, $s] = $make();
    $free = $ends($s);
    $pass($s, 5);
    $sweep();
    $b = $bill($s, 9900);
    $part = $pay($b, 5000);
    $ok($date($ends($s)) === $date($free - 5 * 86400) && SiteRemoval::refusal($lead($l)) !== null, 'частичная оплата не продлевает');
    $pay($b, 4900);
    $ok($date($ends($s)) === $plus($free - 5 * 86400, '+1 year') && (int)$told($s, 'soon')[0]['is_read'] === 1, 'доплатили до срока: год от конца бесплатных дней, напоминание погашено', $date($ends($s)));
    $ok($sweep()['told'] === 0 && !str_contains($card($l), 'бесплатно до'), 'после оплаты не напоминаем');
    // The money came in time, the bank told of it late, when the site was off already.
    [$l, $s] = $make();
    $pass($s, 9);
    $was = $ends($s);
    $pay($bill($s, 9900), 9900, 5);
    $ok($date($ends($s)) === $plus($was, '+1 year'), 'оплатили в срок, банк сообщил позже: клиент дней не теряет', $date($ends($s)));
    // The event is lost with the process.
    [$l, $s] = $make();
    $b = $bill($s, 9900);
    $p = new ShopPayment();
    $p->setAttributes(['is_debit' => 1, 'amount' => 9900, 'currency_code' => 'RUB', 'comment' => 'life', 'cms_company_id' => $company], false);
    $p->bills = [$b];
    $p->save();
    $was = $ends($s);
    PaymentAllocator::dropPending();
    $ok($ends($s) === $was && $sweep()['paid'] === 1 && $date($ends($s)) === $plus($was, '+1 year'), 'событие потеряно: задание находит счёт само');
    // Two different bills are two years.
    $pay($bill($s, 9900), 9900);
    $ok($date($ends($s)) === $plus($was, '+2 years'), 'второй счёт — ещё год');

    // ---------- the price of the service ----------
    foreach ([[9900, 9900, '+1 year', 'ровно цена'], [9900, 19800, '+2 years', 'две цены — два года'], [9900, 12000, '+1 year', 'больше цены, но не вдвое — год'], [9900, 1500, null, 'меньше цены — это не за год']] as [$price, $sum, $more, $what]) {
        [$l, $s] = $make($service(['amount' => $price]));
        $was = $ends($s);
        $pay($b = $bill($s, $sum), $sum);
        $ok($date($ends($s)) === ($more ? $plus($was, $more) : $date($was)) && count($told($s, 'short:' . $b)) === ($more ? 0 : 1), $what . ($more ? '' : ': срок тот же, сотрудник знает'), [$date($ends($s)), $told($s)]);
    }
    [$l, $s] = $make($service(['amount' => 9900]));
    $was = $ends($s);
    $pay($bill($s, 8910, ['discount_amount' => 990]), 8910);
    $ok($date($ends($s)) === $plus($was, '+1 year'), 'со скидкой — тоже год');
    [$l, $s] = $make($service(['amount' => 0]));
    $was = $ends($s);
    $pay($b = $bill($s, 19990), 19990);
    $sweep();
    $ok($ends($s) === $was && count($t = $told($s, 'short:' . $b)) === 1 && str_contains($t[0]['name'], 'в услуге не указана цена') && str_contains($t[0]['comment'], 'продлите услугу сами'), 'цены в услуге нет: не продлеваем, сотрудник знает почему', $t);
    [$l, $s] = $make($service(['amount' => SiteOrders::price()]));
    $was = $ends($s);
    $db->createCommand()->update('{{%cms_deal}}', ['amount' => 15000], ['id' => $s])->execute();
    $sweep();
    $pay($bill($s, 15000), 15000);
    $ok($date($ends($s)) === $plus($was, '+1 year') && (float)(new Query())->from('{{%cms_deal}}')->select('amount')->where(['id' => $s])->scalar() === 15000.0, 'сотрудник дал скидку: счёт сверяется с его ценой, цену никто не вернул');
    $other = $service(['amount' => 100]);
    [$l, $s] = $make($service(['amount' => 9900]));
    $was = $ends($s);
    $pay($bill([$s, $other], 10000), 10000);
    $ok($date($ends($s)) === $plus($was, '+1 year') && $ends($other) === null, 'один счёт на две услуги: продлена только услуга сайта');

    // ---------- other services, other money ----------
    $foreign = $service(['end_at' => time() + 86400]);
    $was = $ends($foreign);
    $pay($bill($foreign, 5000), 5000);
    $sweep();
    $ok($ends($foreign) === $was && $told($foreign) === [], 'чужая услуга с оплаченным счётом: не тронута, о ней не пишем');
    [$l, $s, $site] = $make(null, false);
    $db->createCommand()->update(SiteOrders::TABLE, ['code' => null], ['cms_lead_id' => $l])->execute();
    $db->createCommand()->delete(SiteLife::TABLE, ['cms_deal_id' => $s])->execute();
    $sweep();
    $pay($bill($s, 9900), 9900);
    $ok($ends($s) === null && str_contains((string)SiteRemoval::refusal($lead($l)), 'не по этой заявке'), 'сайт был у клиента до заявки: оплата его срок не меняет, удалить отсюда нельзя');
    $s = $service();
    $pay($b = $bill($s, 9900), 9900);
    [$l] = $make($s, false);
    $sweep();
    $ok($ends($s) === null && SiteLife::event('bill', (string)$b, $s)['state'] === 'before', 'счёт оплачен до того, как услуга стала известна: задним числом не продлеваем');
    [$l, $s] = $make(null, false);
    $pay($bill($s, 9900), 9900);
    $ok($date($ends($s)) === $plus(time(), '+1 year') && !str_contains(SiteHandoverWords::text('u', SiteHandoverTerm::of(SiteOrders::row($l))['until']), 'бесплатно'), 'оплатили раньше передачи: год со дня оплаты, о бесплатных днях не говорим');
    $ours = (new Query())->from('{{%cms_contractor}}')->where(['is_our' => 1])->select('id')->scalar();
    [$l, $s] = $make();
    $was = $ends($s);
    $pay($bill($s, 700, ['sender_contractor_id' => $ours, 'paid_at' => time()]), 700, 0, ['is_debit' => 0]);
    $sweep();
    $ok($ours && $ends($s) === $was, 'счёт поставщика, который платим мы, сайт не продлевает');

    // ---------- the service is off; the site is gone ----------
    [$l, $s] = $make();
    $db->createCommand()->update('{{%cms_deal}}', ['is_active' => 0], ['id' => $s])->execute();
    $pay($b = $bill($s, 9900), 9900);
    $db->createCommand()->update(SiteLife::TABLE, ['created_at' => time() - 86400], ['kind' => 'bill', 'cms_deal_id' => $s])->execute();
    $sweep();
    $ok(str_contains($told($s, 'trouble')[0]['comment'] ?? '', 'выключена'), 'услугу выключил сотрудник: оплата её не включает, но он знает');
    [$l, $s, $site] = $make();
    unset(TestSiteTarget::$sites[$site]);
    $was = $ends($s);
    $pay($bill($s, 9900), 9900);
    $ok($ends($s) === $was && count($told($s, 'gone')) === 1, 'сайт удалён, а счёт оплатили: сотрудник знает');

    // ---------- to whom ----------
    $worker = $person('Сотрудник', true);
    $gone = $person('Уволен', true);
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 0], ['id' => $gone])->execute();
    $soon = static function (array $lead, array $order = []) use ($make, $pass, $sweep, $told, $db): array {
        [$l, $s] = $make(null, true, $lead);
        $order && $db->createCommand()->update(SiteOrders::TABLE, $order, ['cms_lead_id' => $l])->execute();
        $pass($s, 5);
        $sweep();
        return array_map('intval', array_column($told($s, 'soon'), 'cms_user_id'));
    };
    $ok($soon(['executor_id' => $worker]) === [$worker], 'пишем ответственному за сделку');
    $ok($soon(['executor_id' => null], ['handed_by' => $worker]) === [$worker] && $soon(['executor_id' => $gone], ['handed_by' => $worker]) === [$worker], 'ответственного нет или он уволен — тому, кто передал сайт');
    $ok($soon(['executor_id' => null], ['handed_by' => $gone, 'created_by' => $worker]) === [$worker], 'его тоже нет — тому, кто завёл сайт');
    $admins = EngineLimits::administrators();
    $all = $soon(['executor_id' => null], ['handed_by' => $gone, 'created_by' => $gone]);
    sort($all);
    sort($admins);
    $ok($admins !== [] && $all === $admins, 'никого нет — всем администраторам');

    // ---------- moved by an employee ----------
    [$l, $s] = $make();
    $pass($s, 5);
    $sweep();
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => $ends($s) + 30 * 86400], ['id' => $s])->execute();
    $sweep();
    $ok((int)$told($s, 'soon')[0]['is_read'] === 1, 'сотрудник продлил сам: старое напоминание погашено');
    $pass($s, 30);
    $ok($sweep()['told'] === 1, 'у нового срока — своё напоминание');

    // ---------- the removal ----------
    Yii::$app->request->setUrl('/remove');
    [$l, $s, $site] = $make();
    $pass($s, 21);
    $end = $ends($s);
    $url = TestSiteTarget::$sites[$site]['url'];
    $window = SiteRemoval::window($lead($l));
    $ok(str_contains($window, "life-$n.sites.example.test") && str_contains($window, 'страницы и база') && str_contains($window, 'Вернуть сайт после удаления нельзя') && str_contains($window, '_csrf'), 'окно: адрес, что удалится, что вернуть нельзя', $window);
    $ok(str_contains((string)SiteRemoval::start($lead($l), $end - 86400, $url), 'изменился срок') && str_contains((string)SiteRemoval::start($lead($l), $end, 'https://other.example'), 'изменился срок') && TestSiteTarget::$removed === [], 'окно устарело — отказ');
    $b = $bill($s, 9900);
    $pay($b, 100);
    $ok(str_contains((string)SiteRemoval::start($lead($l), $end, $url), "По счёту №$b есть оплата"), 'есть частичная оплата — не удаляем');
    $db->createCommand()->update('{{%shop_bill}}', ['closed_at' => time()], ['id' => $b])->execute();
    $db->createCommand('DELETE FROM {{%cms_deal2payment}} WHERE cms_deal_id = ' . $s)->execute();
    $as($worker);
    $ok(SiteHandovers::lead($l) === null && SiteRemoval::refusal($lead($l)) !== null, 'чужой сотрудник: сделки не видит, удалить не может');
    $db->createCommand()->update('{{%cms_lead}}', ['executor_id' => $worker], ['id' => $l])->execute();
    $ok(SiteRemoval::refusal($lead($l)) !== null && SiteRemoval::start($lead($l), $end, $url) !== null, 'ответственный без права на сайты — тоже', SiteRemoval::refusal($lead($l)));
    $as(1);
    // Paid while the window was open, and the event was lost.
    [$l2, $s2, $site2] = $make();
    $pass($s2, 21);
    $end2 = $ends($s2);
    $p = new ShopPayment();
    $p->setAttributes(['is_debit' => 1, 'amount' => 9900, 'currency_code' => 'RUB', 'comment' => 'life', 'cms_company_id' => $company], false);
    $p->bills = [$bill($s2, 9900)];
    $p->save();
    PaymentAllocator::dropPending();
    $ok(str_contains((string)SiteRemoval::start($lead($l2), $end2, TestSiteTarget::$sites[$site2]['url']), 'действует до') && isset(TestSiteTarget::$sites[$site2]) && $ends($s2) > time(), 'оплатили, пока окно было открыто: сайт цел, услуга продлена');
    $sites = array_keys(TestSiteTarget::$sites);
    $ok(SiteRemoval::start($lead($l), $end, $url) === null && TestSiteTarget::$removed === [[$site, 1, $end]] && array_values(array_diff($sites, array_keys(TestSiteTarget::$sites))) === [$site], 'удалён этот сайт и только он');
    $ok(str_contains((string)SiteRemoval::start($lead($l), $end, $url), 'Сайта уже нет') && count(TestSiteTarget::$removed) === 1, 'второе нажатие: уже нет');
    $sweep();
    $ok($told($s, 'remove') === [] && !str_contains($card($l), 'Удалить сайт'), 'после удаления не напоминаем');
    echo "OK: $checks checks\n";
} catch (\Throwable $e) {
    echo get_class($e) . ' ' . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 900) . "\n";
    $exit = 1;
} finally {
    $transaction->rollBack();
}
exit($exit);
