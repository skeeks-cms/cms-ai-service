<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsDeal2bill;
use skeeks\cms\models\CmsDeal2payment;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\payment\PaymentAllocator;
use Yii;
use yii\base\BootstrapInterface;
use yii\base\Event;
use yii\db\Query;

/**
 * A paid bill of the service of a site extends the service (docs/site-order.md, «Жизнь сайта»; the owner, 28.12.2026). Whether a bill is paid in full is decided by skeeks/cms-shop
 * alone (`shop_bill.paid_at`, PaymentAllocator): its events are listened to, and the job looks the bills over again, so an event that was lost costs ten minutes. The site is switched
 * on by the hosting: it follows the term of the service and tries again until it works; what has not worked is told here.
 *
 * Only services of sites made by a request (SiteLife): the rule for all other services of the CRM is not decided and nothing is done to them.
 */
final class SitePaid implements BootstrapInterface
{
    /** The hosting looks for paid sites every three minutes: later than this it is worth telling. */
    private const WAIT = 900;
    /** A bill of more periods than this is a mistake. */
    private const MOST = 5;

    public function bootstrap($app)
    {
        // By name: the shop is not loaded for it.
        foreach (['billPaid', 'billUnpaid'] as $event) {
            Event::on('skeeks\cms\shop\payment\PaymentAllocator', $event, [self::class, 'onBill']);
        }
    }

    /** After the payment is stored for good; nothing here may break it. */
    public static function onBill(Event $event): void
    {
        $bill = (int)($event->bill->id ?? 0);
        $bill && SiteLife::quietly('счёт №' . $bill, static function () use ($bill): void {
            $services = SiteLife::installed() ? CmsDeal2bill::find()->select('cms_deal_id')->where(['shop_bill_id' => $bill])->column() : [];
            foreach ($services ? SiteLife::services($services) : [] as $known) {
                self::bill($known, $bill);
            }
        });
    }

    /**
     * The one place of the rule: till when the service is paid. From the end of its term if the bill was paid before it came, otherwise from the day of the payment — whenever the
     * payment has got into the CRM. Till the end of the day.
     */
    public static function until(?int $end, int $paidAt, string $period, int $count): int
    {
        $from = (new \DateTimeImmutable('@' . ($end && $end >= $paidAt ? $end : $paidAt)))->setTimezone(UnitAccount::dayZone());
        $months = $count * ($period === 'month' ? 1 : 12);
        $first = $from->modify('first day of this month')->modify("+$months months");
        return $first->setDate((int)$first->format('Y'), (int)$first->format('n'), min((int)$from->format('j'), (int)$first->format('t')))->setTime(23, 59, 59)->getTimestamp();
    }

    /**
     * How many periods the bill is for, or why it is not for the term at all. A multiple of the price (CmsDeal::createBill) — so many; less than the price — something else was sold;
     * a service without a price has nothing to compare with, so an employee decides. The price is that of now: he may have changed it.
     */
    private static function periods(CmsDeal $service, ShopBill $bill): int|string
    {
        if (!$service->is_periodic || !in_array($service->period, ['year', 'month'], true)) {
            return 'у услуги не указан период';
        }
        $price = round((float)$service->amount, 2);
        if ($price <= 0) {
            return 'в услуге не указана цена';
        }
        if ((string)$bill->currency_code !== (string)$service->currency_code) {
            return 'счёт в другой валюте, чем цена услуги';
        }
        $shares = PaymentAllocator::dealShares($bill);
        $sum = round((float)($shares[$service->id] ?? 0) + (count($shares) === 1 ? (float)$bill->discount_amount : 0), 2);
        if ($sum + 0.005 < $price) {
            return 'сумма меньше цены услуги';
        }
        $times = $sum / $price;
        return abs($times - round($times)) < 0.00001 ? min(self::MOST, (int)round($times)) : 1;
    }

    /** A bill the client pays: not ours to a supplier, whatever service it is written to. */
    private static function isPaid(?ShopBill $bill): bool
    {
        return $bill !== null && $bill->paid_at && !$bill->closed_at && !($bill->sender_contractor_id && $bill->senderContractor && $bill->senderContractor->is_our);
    }

    /** Bills paid before the service was known: nothing is done for them. */
    public static function before(int $lead, int $service): void
    {
        foreach (self::bills($service) as $bill) {
            self::isPaid($bill) && SiteLife::once('bill', (string)$bill->id, $lead, $service, ['state' => 'before']);
        }
    }

    /** @return ShopBill[] */
    private static function bills(int $service): array
    {
        return class_exists(ShopBill::class) ? ShopBill::find()->andWhere([ShopBill::tableName() . '.id' => CmsDeal2bill::find()->select('shop_bill_id')->where(['cms_deal_id' => $service])])->orderBy([ShopBill::tableName() . '.paid_at' => SORT_ASC, ShopBill::tableName() . '.id' => SORT_ASC])->all() : [];
    }

    /** What the events have missed, and whether the sites that were paid for work. @return int extended */
    public static function sweep(): int
    {
        $done = 0;
        foreach (class_exists(PaymentAllocator::class) ? SiteLife::services() : [] as $known) {
            SiteLife::quietly('счета услуги №' . $known['service'], static function () use ($known, &$done): void {
                $done += self::settle($known);
                self::refunds($known);
            });
        }
        foreach ((new Query())->from(SiteLife::TABLE)->where(['kind' => 'bill', 'state' => 'paid', 'done_at' => null])->all() as $row) {
            SiteLife::quietly('включение после счёта №' . $row['ref'], static fn() => self::watch($row));
        }
        return $done;
    }

    /** Every bill of the service, now. @return int extended */
    public static function settle(array $known): int
    {
        $ids = array_map(static fn(ShopBill $b): string => (string)$b->id, self::bills((int)$known['service']));
        $done = 0;
        // Also those that extended it and are untied or deleted since.
        foreach (array_unique(array_merge($ids, (new Query())->select('ref')->from(SiteLife::TABLE)->where(['kind' => 'bill', 'state' => 'paid', 'undone_at' => null, 'cms_deal_id' => $known['service']])->column())) as $id) {
            $done += (int)self::bill($known, (int)$id);
        }
        return $done;
    }

    /** True — the bill has extended the service just now. */
    private static function bill(array $known, int $id): bool
    {
        $service = (int)$known['service'];
        // Most of the time there is nothing to do, and nothing is locked for it.
        $seen = SiteLife::event('bill', (string)$id, $service);
        if (self::isPaid(ShopBill::findOne($id)) === ($seen !== null && $seen['undone_at'] === null) || ($seen['state'] ?? '') === 'before') {
            return false;
        }
        return Yii::$app->db->transaction(static function () use ($known, $id, $service): bool {
            $db = Yii::$app->db;
            // Whoever comes second waits here and then sees what the first has done.
            $db->createCommand('SELECT id FROM ' . SiteLife::TABLE . ' WHERE kind = :k AND ref = :r AND cms_deal_id = :d FOR UPDATE', [':k' => 'site', ':r' => $known['target'], ':d' => $service])->queryScalar();
            $db->createCommand('SELECT id FROM ' . CmsDeal::tableName() . ' WHERE id = :id FOR UPDATE', [':id' => $service])->queryScalar();
            $seen = SiteLife::event('bill', (string)$id, $service);
            $bill = ShopBill::findOne($id);
            $paid = self::isPaid($bill);
            if ($seen) {
                // A bill extends once: paid again after a mistake, it only stops being a trouble.
                if ($paid === ($seen['undone_at'] === null)) {
                    return false;
                }
                SiteLife::mark((int)$seen['id'], ['undone_at' => $paid ? null : time()]);
                if (!$paid && $seen['state'] === 'paid') {
                    SiteLife::tell($known, SiteLife::KIND_PAID, 'unpaid:' . $id . ':' . time(), "Счёт №$id больше не оплачен, а срок сайта " . SiteLife::host(SiteLife::site($known)['url']) . ' уже продлён.',
                        'Платёж вернули, отвязали или отменили. Сайт работает дальше до ' . SiteHandoverWords::day((int)$seen['end_at']) . ': решите сами, менять ли срок услуги.');
                }
                return false;
            }
            if (!$paid) {
                return false;
            }
            $deal = CmsDeal::findOne($service);
            if (!$deal || !SiteLife::alive($known)) {
                self::no($known, $id, 'gone', "Оплачен счёт №$id, а сайта у этой услуги уже нет.", 'Срок услуги не изменён. Свяжитесь с клиентом.');
                return false;
            }
            $count = self::periods($deal, $bill);
            if (is_string($count)) {
                self::no($known, $id, 'short', "Счёт №$id оплачен, но срок сайта " . SiteLife::host(SiteLife::site($known)['url']) . ' не продлён: ' . $count . '.', 'Если это оплата за сайт, продлите услугу сами: дата завершения — в её настройках.');
                return false;
            }
            $was = $deal->end_at ? (int)$deal->end_at : null;
            $end = self::until($was, (int)$bill->paid_at, (string)$deal->period, $count);
            // Never shorter than it was.
            $deal->end_at = max($end, (int)$was);
            if ($deal->update(false, ['end_at']) === false) {
                throw new \RuntimeException('The term of the service is not saved.');
            }
            SiteLife::once('bill', (string)$id, (int)$known['lead'], $service, ['state' => 'paid', 'end_at' => (int)$deal->end_at, 'was_at' => $was]);
            SiteLife::hush($service);
            return true;
        });
    }

    private static function no(array $known, int $bill, string $state, string $name, string $comment): void
    {
        SiteLife::once('bill', (string)$bill, (int)$known['lead'], (int)$known['service'], ['state' => $state]);
        SiteLife::tell($known, SiteLife::KIND_PAID, $state . ':' . $bill, $name, $comment);
    }

    /** Money given back is a payment of its own, out: the bill stays paid, so it is told apart. */
    private static function refunds(array $known): void
    {
        $since = (int)(new Query())->from(SiteLife::TABLE)->where(['kind' => 'site', 'ref' => $known['target'], 'cms_deal_id' => $known['service']])->select('created_at')->scalar();
        $ids = ShopPayment::find()->select('id')->where(['is_debit' => 0, 'id' => CmsDeal2payment::find()->select('shop_payment_id')->where(['cms_deal_id' => $known['service']])])->andWhere(['>=', 'created_at', $since])->column();
        foreach ($ids as $id) {
            Yii::$app->db->transaction(static function () use ($known, $id): void {
                if (SiteLife::once('refund', (string)$id, (int)$known['lead'], (int)$known['service'])) {
                    SiteLife::tell($known, SiteLife::KIND_PAID, 'refund:' . $id, 'По услуге сайта ' . SiteLife::host(SiteLife::site($known)['url']) . " записано списание, платёж №$id.", 'Если это возврат клиенту, решите, менять ли срок услуги. Сайт сам не отключится.');
                }
            });
        }
    }

    /** Paid for — does it work? The hosting goes on trying; the employee is told once. */
    private static function watch(array $row): void
    {
        $service = CmsDeal::findOne((int)$row['cms_deal_id']);
        $known = SiteLife::services([(int)$row['cms_deal_id']])[0] ?? null;
        if (!$known || !$service || (int)$service->end_at <= time()) {
            SiteLife::mark((int)$row['id'], ['done_at' => time()]);
            return;
        }
        $reason = !SiteLife::alive($known) ? 'Сайт удалён.' : ($service->is_active ? SiteLife::site($known)['reason'] : 'Услуга сайта выключена: включите её, и сайт заработает.');
        if ($reason === null) {
            SiteLife::mark((int)$row['id'], ['done_at' => time()]);
            return;
        }
        if ((int)$row['created_at'] > time() - self::WAIT) {
            return;
        }
        Yii::$app->db->transaction(static function () use ($known, $row, $reason, $service): void {
            if (SiteLife::once('trouble', (string)$row['ref'], (int)$known['lead'], (int)$known['service'])) {
                SiteLife::tell($known, SiteLife::KIND_PAID, 'trouble:' . $row['ref'], 'Сайт ' . SiteLife::host(SiteLife::site($known)['url']) . " оплачен (счёт №{$row['ref']}), но не работает.", $reason . ' Срок услуги уже продлён до ' . SiteHandoverWords::day((int)$service->end_at) . '.');
            }
        });
    }
}
