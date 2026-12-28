<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\backend\helpers\BackendUrlHelper;
use skeeks\cms\communication\services\LeadActions;
use skeeks\cms\models\CmsDeal2bill;
use skeeks\cms\models\CmsDeal2payment;
use skeeks\cms\models\CmsLead;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\widgets\admin\CrmContactBlockWidget;
use Yii;
use yii\db\Query;
use yii\helpers\Html;
use yii\helpers\Json;

/**
 * «Удалить сайт» of a request (docs/site-order.md, «Жизнь сайта»): SiteHandoverWords::KEEP days after the last day of an unpaid service, only by an employee, only by a window that says
 * what will be gone. Nothing is ever removed by itself. How a site is removed is known by its kind (TargetKind::remove); here is only whether it may be.
 */
final class SiteRemoval
{
    /** Money that has come so late in the term, or after it, may be for the next one: an employee looks first. */
    private const MONEY = 30 * 86400;

    /** Why the site may not be removed now, by the CRM's own data; null — it may. */
    public static function refusal(CmsLead $lead): ?string
    {
        $row = SiteLife::installed() ? SiteOrders::row((int)$lead->id) : null;
        if (!$row || $row['target'] === null) {
            return 'Сайта уже нет.';
        }
        $service = (string)$row['code'] !== '' ? SiteHandoverTerm::service($row) : null;
        if (!$service) {
            return 'Сайт заведён не по этой заявке: удалить его можно только в его карточке.';
        }
        $end = (int)$service->end_at;
        if (!$end) {
            return 'У услуги сайта нет срока: удалять нечего ждать.';
        }
        if ($end > time()) {
            return 'Услуга сайта действует до ' . SiteHandoverWords::day($end) . '.';
        }
        $from = (new \DateTimeImmutable('@' . $end))->setTimezone(UnitAccount::dayZone())->modify('+' . SiteHandoverWords::KEEP . ' days')->getTimestamp();
        if (SiteLife::days(time(), $end) > -SiteHandoverWords::KEEP) {
            return 'Сайт отключён и хранится. Удалить его можно с ' . SiteHandoverWords::day($from) . '.';
        }
        if (($money = self::money((int)$service->id, $end)) !== null) {
            return $money;
        }
        if (class_exists(LeadActions::class) && ($error = LeadActions::error(Yii::$app->user->identity, $lead)) !== null) {
            return $error;
        }
        [$code, $id] = explode(':', (string)$row['target']);
        $kind = ProjectTargets::kinds()[$code] ?? null;
        $what = $kind ? $kind->removal((int)$id, (int)Yii::$app->user->id) : null;
        return $what === null ? 'У вас нет права удалить этот сайт.' : ($what['reason'] ?? null);
    }

    /** Money of the client that has not become a term. */
    private static function money(int $service, int $end): ?string
    {
        if (!class_exists(ShopBill::class)) {
            return null;
        }
        $extended = (new Query())->select('ref')->from(SiteLife::TABLE)->where(['kind' => 'bill', 'state' => 'paid', 'cms_deal_id' => $service])->column();
        $counted = [];
        foreach (ShopBill::find()->andWhere([ShopBill::tableName() . '.id' => CmsDeal2bill::find()->select('shop_bill_id')->where(['cms_deal_id' => $service])])->all() as $bill) {
            if (in_array((string)$bill->id, $extended, true)) {
                $counted = array_merge($counted, array_keys(\skeeks\cms\shop\payment\PaymentAllocator::billRows($bill)));
            } elseif (!$bill->closed_at && ($bill->paid_at ? (int)$bill->paid_at > $end - self::MONEY : $bill->paidTotal > 0)) {
                return 'По счёту №' . $bill->id . ' есть оплата, а срок услуги не продлён. Сначала разберитесь с ней.';
            }
        }
        $payment = ShopPayment::find()->select('id')->where(['is_debit' => 1, 'id' => CmsDeal2payment::find()->select('shop_payment_id')->where(['cms_deal_id' => $service])])->andWhere(['>', 'created_at', $end - self::MONEY])
            ->andFilterWhere(['not in', 'id', $counted])->scalar();
        return $payment ? 'По услуге сайта есть платёж №' . $payment . ', а срок не продлён. Сначала разберитесь с ним.' : null;
    }

    /**
     * Everything is asked again: the page of the window may be old. $end and $url — as the window showed them. Null — the removal has begun, else why not.
     */
    public static function start(CmsLead $lead, int $end, string $url): ?string
    {
        $row = SiteOrders::row((int)$lead->id);
        $service = $row ? SiteHandoverTerm::service($row) : null;
        if (!$service) {
            return 'Сайта уже нет.';
        }
        // A payment whose event was lost.
        foreach (SiteLife::services([(int)$service->id]) as $known) {
            SitePaid::settle($known);
        }
        if (($why = self::refusal($lead)) !== null) {
            return $why;
        }
        $service->refresh();
        [$code, $id] = explode(':', (string)$row['target']);
        $kind = ProjectTargets::kinds()[$code];
        if ((int)$service->end_at !== $end || $kind->open((int)$id)['url'] !== $url) {
            return 'Пока окно было открыто, у сайта изменился срок или адрес. Откройте окно ещё раз.';
        }
        try {
            $kind->remove((int)$id, (int)Yii::$app->user->id, $end);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        SiteLife::quietly('запись об удалении сайта, сделка №' . $lead->id, static fn() => $lead->addSystemActivity('Сайт ' . Html::encode(SiteLife::host($url)) . ' удаляется: услуга закончилась ' . SiteHandoverWords::day($end) . '.', (int)Yii::$app->user->id));
        return null;
    }

    // ---------- the window ----------

    public static function button(int $lead): string
    {
        $url = (string)BackendUrlHelper::createByParams(['/cmsAiService/admin-site-handover/remove', 'lead' => $lead])->enableEmptyLayout()->enableNoActions()->url;
        return Html::a(CrmContactBlockWidget::icon('trash', 16) . ' Удалить сайт', '#', ['class' => 'sx-contact-add', 'data-pjax' => '0', 'aria-haspopup' => 'dialog',
            'onclick' => 'new sx.classes.backend.widgets.Action(' . Json::encode(['isOpenNewWindow' => true, 'url' => $url]) . ').go(); return false;']);
    }

    /** $done — null: ask; true: it has begun; words: why not. */
    public static function window(CmsLead $lead, bool|string|null $done = null): string
    {
        $refusal = is_string($done) ? $done : ($done === null ? self::refusal($lead) : null);
        $body = Html::tag('h1', 'Удалить сайт', ['style' => 'font-size:1.35rem;margin:0 0 1rem']);
        if ($done === true) {
            return self::wrap($body . Html::tag('p', 'Удаление началось. Обычно это меньше минуты: когда сайт исчезнет, в сделке снова можно будет собрать новый.', ['role' => 'status']));
        }
        if ($refusal !== null) {
            return self::wrap($body . Html::tag('p', Html::encode($refusal), ['role' => 'alert']));
        }
        $row = SiteOrders::row((int)$lead->id);
        [$code, $id] = explode(':', (string)$row['target']);
        $kind = ProjectTargets::kinds()[$code];
        $url = $kind->open((int)$id)['url'];
        $end = (int)SiteHandoverTerm::service($row)->end_at;
        $list = static fn(array $items): string => Html::tag('ul', implode('', array_map(static fn(string $i): string => Html::tag('li', Html::encode($i)), $items)), ['style' => 'margin:.25rem 0 1rem;padding-left:1.25rem']);
        return self::wrap($body
            . Html::tag('p', Html::tag('strong', Html::encode(SiteLife::host($url)), ['style' => 'font-size:1.15rem;overflow-wrap:anywhere']) . '<br>' . Html::encode('Услуга закончилась ' . SiteHandoverWords::day($end) . ', оплаты нет.'))
            . Html::tag('p', 'Удалится навсегда:', ['style' => 'margin:0']) . $list($kind->removal((int)$id, (int)Yii::$app->user->id)['what'])
            . Html::tag('p', 'Останется в CRM:', ['style' => 'margin:0']) . $list(['сделка, переписка и бриф', 'услуга сайта со счетами', 'проект и чат, где собирали сайт'])
            . Html::tag('p', Html::tag('strong', 'Вернуть сайт после удаления нельзя.'))
            . Html::beginForm('', 'post') . Html::hiddenInput('end', $end) . Html::hiddenInput('url', $url)
            . Html::submitButton('Удалить сайт навсегда', ['class' => 'btn btn-danger', 'onclick' => "var b=this;setTimeout(function(){b.disabled=true},0)"]) . Html::endForm());
    }

    private static function wrap(string $html): string
    {
        // On a phone the cross of the window lies over the first line.
        return Html::tag('style', '@media (max-width:600px){.sx-site-removal{padding-top:4rem !important}}') . Html::tag('div', $html, ['class' => 'sx-site-removal', 'style' => 'max-width:34rem;padding:1.25rem']);
    }
}
