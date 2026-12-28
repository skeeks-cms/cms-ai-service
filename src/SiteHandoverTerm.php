<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\communication\models\CmsCommMessage;
use skeeks\cms\models\CmsDeal;
use Yii;
use yii\db\Query;

/**
 * The free days of a site made by a request (the owner, 28.12.2026): SiteHandoverWords::DAYS from the day the link is given to the client, once. The client is told a date, and the
 * very same date becomes the term of the service of the site (cms_deal.end_at) — but only when the message has really gone, or an employee says that the client has the link. The
 * rest is done by what lives by the term of a service: the hosting switches the site off when it is over.
 *
 * Only the service SiteOrders has made together with the site, and only while it has no term, bill or payment: whatever an employee has set is never touched.
 */
final class SiteHandoverTerm
{
    /** `until` — the end of the days, `since` — when they began (null — not yet), `why` — why there are none, for the employee. */
    public static function of(array $row): array
    {
        if ($row['free_since'] !== null) {
            $service = self::service($row);
            // Moved by an employee since: the promise to the client is not repeated.
            $same = $service && (int)$service->end_at === (int)$row['free_until'];
            $going = $same && (int)$row['free_until'] > time();
            return ['until' => $going ? (int)$row['free_until'] : null, 'since' => (int)$row['free_since'], 'why' => $going ? null : ($same ? 'Бесплатные дни закончились ' . SiteHandoverWords::day((int)$row['free_until']) . '.' : 'Бесплатные дни уже были, теперь срок — в услуге сайта' . ($service && $service->end_at ? ': до ' . SiteHandoverWords::day((int)$service->end_at) : '') . '.')];
        }
        $why = self::refusal($row);
        return ['until' => $why === null ? self::end(time()) : null, 'since' => null, 'why' => $why];
    }

    /** The last second of the day DAYS after $from, by the calendar of the CRM. */
    public static function end(int $from): int
    {
        return (new \DateTimeImmutable('@' . $from))->setTimezone(UnitAccount::dayZone())->modify('+' . SiteHandoverWords::DAYS . ' days')->setTime(23, 59, 59)->getTimestamp();
    }

    /** The service of the site of the row (`target`), as it is now. */
    public static function service(array $row): ?CmsDeal
    {
        [$code, $id] = explode(':', (string)$row['target'] . ':');
        foreach (isset(ProjectTargets::kinds()[$code]) ? ProjectTargets::kinds()[$code]->links((int)$id) : [] as [$type, $deal]) {
            if ($type === 'cms_deal') {
                return CmsDeal::findOne((int)$deal);
            }
        }
        return null;
    }

    /** Why the term of the service is not ours to set; null — it is. */
    private static function refusal(array $row): ?string
    {
        // Chosen, not made (SiteOrders::create): the site was there before the request, on conditions of its own.
        if ((string)$row['code'] === '') {
            return 'Сайт заведён не по этой заявке: срок его услуги не меняем.';
        }
        $service = self::service($row);
        if (!$service || !$service->is_active) {
            return $service ? 'Услуга сайта выключена: срок не меняем.' : 'У сайта нет услуги: срок поставить некуда.';
        }
        if ($service->end_at) {
            return 'У услуги сайта уже есть срок, до ' . SiteHandoverWords::day((int)$service->end_at) . ': его не меняем.';
        }
        $line = \skeeks\cms\shop\models\ShopBillItem::class;
        return $service->getCmsDeal2bills()->exists() || $service->getCmsDeal2payments()->exists() || (class_exists($line) && (new $line())->hasAttribute('cms_deal_id') && $line::find()->andWhere(['cms_deal_id' => $service->id])->exists())
            ? 'По услуге сайта уже есть счёт или оплата: срок не меняем.' : null;
    }

    /** The days begin: the promised date goes into the service, once. Whether the client has the link is known by the caller. */
    public static function start(int $lead): bool
    {
        return Yii::$app->db->transaction(static function () use ($lead): bool {
            $db = Yii::$app->db;
            $row = $db->createCommand('SELECT * FROM ' . SiteOrders::TABLE . ' WHERE cms_lead_id = :id FOR UPDATE', [':id' => $lead])->queryOne();
            if (!$row || $row['free_since'] !== null || !$row['free_until']) {
                return false;
            }
            $service = self::service($row);
            $service && $db->createCommand('SELECT id FROM ' . CmsDeal::tableName() . ' WHERE id = :id FOR UPDATE', [':id' => $service->id])->queryScalar();
            // Set by an employee meanwhile, or the promised day is over before the message has gone: nothing is written, nobody is asked again.
            if (self::refusal($row) !== null || (int)$row['free_until'] <= time()) {
                $db->createCommand()->update(SiteOrders::TABLE, ['free_until' => null], ['id' => $row['id']])->execute();
                return false;
            }
            $service = CmsDeal::findOne($service->id);
            $service->end_at = (int)$row['free_until'];
            if ($service->update(false, ['end_at']) === false) {
                throw new \RuntimeException('The term of the service is not saved.');
            }
            $db->createCommand()->update(SiteOrders::TABLE, ['free_since' => time()], ['id' => $row['id']])->execute();
            return true;
        });
    }

    /** The messages that have gone since: their days begin (SiteTalkJobHandler). One that failed or is unknown begins nothing. @return int begun */
    public static function settle(): int
    {
        if (!SiteHandovers::available()) {
            return 0;
        }
        $leads = (new Query())->select('o.cms_lead_id')->from(['o' => SiteOrders::TABLE])->innerJoin(['m' => CmsCommMessage::tableName()], 'm.id = o.handed_message_id')
            ->where(['o.free_since' => null, 'm.status' => CmsCommMessage::STATUS_SENT])->andWhere(['not', ['o.free_until' => null]])->column();
        $begun = 0;
        foreach ($leads as $lead) {
            try {
                $begun += (int)self::start((int)$lead);
            } catch (\Throwable $e) {
                Yii::error('SkeekS Сайт: сделка №' . (int)$lead . ', бесплатные дни не записаны: ' . get_class($e) . ' ' . $e->getMessage(), self::class);
            }
        }
        return $begun;
    }

    // ---------- words for the employee ----------

    /** In the window, before anything is pressed. */
    public static function note(array $free): string
    {
        return match (true) {
            $free['until'] !== null && $free['since'] !== null => 'Сайт работает бесплатно до ' . SiteHandoverWords::day($free['until']) . '. Повторная передача срок не меняет.',
            $free['until'] !== null => 'Сайт будет работать бесплатно до ' . SiteHandoverWords::day($free['until']) . '. Этот срок запишется в услугу, когда сообщение уйдёт; потом сайт отключится, если услугу не продлить.',
            default => (string)$free['why'],
        };
    }

    /** In the card, after the site has been given. */
    public static function told(array $state): string
    {
        [$free, $handed] = [$state['free'], $state['handed']];
        return match (true) {
            $free['since'] !== null => $free['until'] !== null ? 'Бесплатно до ' . SiteHandoverWords::day($free['until']) . '.' : $free['why'],
            $free['until'] === null || $handed['failed'] => '',
            $handed['unknown'] => 'Бесплатные дни не начались. Если ссылка у клиента, нажмите «Сообщение дошло».',
            default => 'Бесплатные дни начнутся, когда сообщение уйдёт.',
        };
    }

    /** The question of «Передал сам». */
    public static function ask(array $state): string
    {
        return 'Ссылка точно у клиента?' . ($state['free']['until'] !== null && $state['free']['since'] === null ? ' Бесплатные дни начнутся сейчас.' : '');
    }

    /** The date in the text is the date of the service, whatever the employee has changed: a sentence about the free days may be dropped, not altered. Null — all is well. */
    public static function mismatch(string $text, ?int $until): ?string
    {
        $flat = trim((string)preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
        if (!preg_match_all('/бесплатн\p{L}*[^.!?]{0,40}?\bдо\s+(\d{1,2}(?:\s+\p{L}+|[.\/-]\d{1,2})(?:[\s.\/-]+\d{2,4})?)/ui', $flat, $m)) {
            return null;
        }
        if ($until === null) {
            return 'В тексте назван срок бесплатной работы, а у услуги сайта он другой. Уберите дату из текста.';
        }
        $right = array_map(static fn(string $f): string => UnitAccount::format($f, $until), ['j.n.Y', 'd.m.Y', 'd.m.y', 'j.n', 'd.m']);
        $day = str_replace(' года', '', SiteHandoverWords::day($until));
        foreach ($m[1] as $date) {
            $date = mb_strtolower(rtrim(trim($date), '.'));
            if (!in_array($date, array_merge($right, [$day, trim((string)preg_replace('/ \d{4}$/', '', $day))]), true)) {
                return 'В тексте срок «до ' . $date . '», а сайт будет работать бесплатно до ' . SiteHandoverWords::day($until) . '. Поставьте эту дату или уберите её. Дольше — продлите услугу после передачи.';
            }
        }
        return null;
    }
}
