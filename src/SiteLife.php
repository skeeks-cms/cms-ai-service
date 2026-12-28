<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\communication\models\CmsCommMessage;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsUser;
use skeeks\cms\models\CmsWebNotify;
use Yii;
use yii\db\IntegrityException;
use yii\db\Query;

/**
 * The life of a site made by a request after it has been given to the client (docs/site-order.md, «Жизнь сайта»; the owner, 28.12.2026): what is told to the employee and when, and
 * what has been done already. Bills are SitePaid, the removal is SiteRemoval; the site is switched off and on by the term of its service (the hosting), not here.
 *
 * Everything that must happen once is a row of the table, unique by its kind, service and `ref`, written in one transaction with what it stands for: a second webhook, a second
 * process and a repeated job find it there. Only services of sites that were made by a request are known (`site` rows): no other service of the CRM is ever read or changed.
 *
 * Nothing here writes to the client.
 */
final class SiteLife
{
    public const TABLE = '{{%cms_ai_site_event}}';
    public const KIND_TERM = 'cms-ai.site-term';
    public const KIND_PAID = 'cms-ai.site-paid';
    /** Notices of a term: they are for one end of the service, so a new end has its own. */
    private const NOTICES = ['soon', 'today', 'remove'];
    /** Nobody is told at night. */
    private const MORNING = 9;

    public static function installed(): bool
    {
        static $is = null;
        return $is ??= SiteOrders::installed() && Yii::$app->db->getTableSchema(self::TABLE) !== null;
    }

    /** cms-ai.site-talk, every ten minutes. $now — the hour and the day the notices go by. Each part and each site by itself: one that fails is tried again next time. */
    public static function sweep(?int $now = null): array
    {
        if (!self::installed()) {
            return [];
        }
        $now ??= time();
        self::given();
        self::register();
        return ['paid' => SitePaid::sweep(), 'told' => self::warn($now)];
    }

    // ---------- the table ----------

    /** The row is written; false — it has been there already. */
    public static function once(string $kind, string $ref, int $lead, int $service, array $more = []): bool
    {
        if (self::event($kind, $ref, $service) !== null) {
            return false;
        }
        try {
            Yii::$app->db->createCommand()->insert(self::TABLE, $more + ['kind' => $kind, 'ref' => $ref, 'cms_lead_id' => $lead, 'cms_deal_id' => $service, 'created_at' => time()])->execute();
        } catch (IntegrityException $e) {
            return false;
        }
        return true;
    }

    public static function event(string $kind, string $ref, int $service): ?array
    {
        return (new Query())->from(self::TABLE)->where(['kind' => $kind, 'ref' => $ref, 'cms_deal_id' => $service])->one() ?: null;
    }

    public static function mark(int $event, array $values): void
    {
        Yii::$app->db->createCommand()->update(self::TABLE, $values, ['id' => $event])->execute();
    }

    // ---------- whose service ----------

    /** Services of the sites that requests have made become known. Bills paid before that were dealt with by employees. */
    public static function register(?int $lead = null): void
    {
        if (!self::installed()) {
            return;
        }
        // Chosen, not made (`code` is empty): the site was there before the request, on conditions of its own.
        $rows = (new Query())->from(SiteOrders::TABLE)->where(['not', ['target' => null]])->andWhere(['not', ['code' => null]])->andWhere(['<>', 'code', ''])->andFilterWhere(['cms_lead_id' => $lead])->all();
        foreach ($rows as $row) {
            self::quietly('услуга сайта сделки №' . $row['cms_lead_id'], static function () use ($row): void {
                $service = SiteHandoverTerm::service($row);
                if (!$service || self::event('site', (string)$row['target'], (int)$service->id) !== null) {
                    return;
                }
                Yii::$app->db->transaction(static function () use ($row, $service): void {
                    if (self::once('site', (string)$row['target'], (int)$row['cms_lead_id'], (int)$service->id)) {
                        SitePaid::before((int)$row['cms_lead_id'], (int)$service->id);
                    }
                });
            });
        }
    }

    /** Known services as [service, lead, target]; $services — only these. */
    public static function services(?array $services = null): array
    {
        return (new Query())->select(['service' => 'cms_deal_id', 'lead' => 'cms_lead_id', 'target' => 'ref'])->from(self::TABLE)->where(['kind' => 'site'])->andFilterWhere(['cms_deal_id' => $services])->orderBy(['id' => SORT_ASC])->all();
    }

    /** The site is still there and this is its service. */
    public static function alive(array $known): bool
    {
        [$code, $id] = explode(':', $known['target'] . ':');
        $kind = ProjectTargets::kinds()[$code] ?? null;
        return $kind && $kind->exists((int)$id) && (int)(SiteHandoverTerm::service($known)->id ?? 0) === (int)$known['service'];
    }

    /** `url` and `reason` of TargetKind::open(). */
    public static function site(array $known): array
    {
        [$code, $id] = explode(':', $known['target'] . ':');
        $kind = ProjectTargets::kinds()[$code] ?? null;
        return $kind ? $kind->open((int)$id) : ['url' => '', 'reason' => 'Сайты этого вида сейчас не подключены.'];
    }

    // ---------- given to the client ----------

    /**
     * The first time the client surely has the link, the site stops being «в разработке» (TargetKind::given): from now on the assistant asks before it changes anything. Once for a
     * site: when an employee has put the mark back, no later handover takes it off. A message that is still on its way, has failed or is unknown changes nothing.
     */
    public static function given(?string $target = null): int
    {
        if (!self::installed() || !SiteHandovers::available()) {
            return 0;
        }
        $rows = (new Query())->select('o.*')->from(['o' => SiteOrders::TABLE])->leftJoin(['m' => CmsCommMessage::tableName()], 'm.id = o.handed_message_id')
            ->where(['not', ['o.target' => null]])->andWhere(['not', ['o.handed_at' => null]])
            ->andWhere(['or', ['o.handed_message_id' => null], ['m.status' => CmsCommMessage::STATUS_SENT]])->andFilterWhere(['o.target' => $target])->indexBy('target')->all();
        // Not a join: tables of an installation may compare strings in different ways.
        $known = $rows ? (new Query())->select('ref')->from(self::TABLE)->where(['kind' => 'given', 'ref' => array_map('strval', array_keys($rows))])->column() : [];
        $done = 0;
        foreach (array_diff_key($rows, array_flip($known)) as $row) {
            self::quietly('отметка «В разработке», сделка №' . $row['cms_lead_id'], static function () use ($row, &$done): void {
                $done += (int)self::givenNow($row);
            });
        }
        return $done;
    }

    /** The same for a site the caller knows to be with the client («Передал сам»). */
    public static function givenNow(array $row): bool
    {
        [$code, $id] = explode(':', $row['target'] . ':');
        $kind = ProjectTargets::kinds()[$code] ?? null;
        return self::installed() && $kind && Yii::$app->db->transaction(static function () use ($row, $kind, $id): bool {
            if (!self::once('given', (string)$row['target'], (int)$row['cms_lead_id'], 0)) {
                return false;
            }
            $kind->given((int)$id);
            return true;
        });
    }

    // ---------- what the employee is told ----------

    /** Two days before the last day, on the last day, and when the site has been off for SiteHandoverWords::KEEP days. @return int told */
    private static function warn(int $now): int
    {
        self::hush();
        if ((int)UnitAccount::format('G', $now) < self::MORNING) {
            return 0;
        }
        $told = 0;
        $ends = (new Query())->select('end_at')->from(CmsDeal::tableName())->where(['is_active' => 1])->andWhere(['>', 'end_at', 0])->andWhere(['<=', 'end_at', $now + (SiteHandoverWords::WARN + 1) * 86400])
            ->andWhere(['id' => (new Query())->select('cms_deal_id')->from(self::TABLE)->where(['kind' => 'site'])])->indexBy('id')->select(['end_at', 'id'])->column();
        foreach ($ends ? self::services(array_keys($ends)) : [] as $known) {
            self::quietly('напоминание об услуге №' . $known['service'], static function () use ($known, $ends, $now, &$told): void {
                $end = (int)$ends[$known['service']];
                $left = self::days($now, $end);
                $notice = $end > $now ? ($left > SiteHandoverWords::WARN ? null : ($left > 0 ? 'soon' : 'today')) : (-$left >= SiteHandoverWords::KEEP ? 'remove' : null);
                if ($notice === null || self::event($notice, (string)$end, (int)$known['service']) !== null || !self::alive($known)) {
                    return;
                }
                $host = self::host(self::site($known)['url']);
                [$name, $comment] = match ($notice) {
                    'soon' => ["Сайт $host скоро отключится: последний день — " . SiteHandoverWords::day($end) . '.', 'Напишите клиенту, сам сайт ему ничего не пришлёт. Оплаченный счёт продлит услугу сам.'],
                    'today' => ["Сайт $host сегодня работает последний день, ночью он отключится.", 'Если клиент остаётся, выставьте счёт или продлите услугу сайта. После оплаты сайт включится сам.'],
                    'remove' => ["Сайт $host отключён уже " . SiteHandoverWords::KEEP . ' дней: его пора удалить.', 'Сам он не удалится. Кнопка «Удалить сайт» — в сделке, блок «Где ждёт ответа». Если клиент ещё думает, оставьте как есть.'],
                };
                Yii::$app->db->transaction(static function () use ($known, $notice, $end, $name, $comment, &$told): void {
                    if (self::once($notice, (string)$end, (int)$known['lead'], (int)$known['service'], ['end_at' => $end])) {
                        self::tell($known, self::KIND_TERM, $notice . ':' . $end, $name, $comment);
                        $told++;
                    }
                });
            });
        }
        return $told;
    }

    /** Whole days of the calendar of the CRM from one moment to another. */
    public static function days(int $from, int $to): int
    {
        $day = static fn(int $t): int => intdiv((int)(new \DateTimeImmutable(UnitAccount::format('Y-m-d', $t), new \DateTimeZone('UTC')))->getTimestamp(), 86400);
        return $day($to) - $day($from);
    }

    /** Notices of a term that is no more — paid, moved, the site removed: unread ones are read, so what waits for a messenger does not go either. */
    public static function hush(?int $service = null): void
    {
        $rows = (new Query())->from(self::TABLE)->where(['kind' => self::NOTICES, 'done_at' => null])->andFilterWhere(['cms_deal_id' => $service])->all();
        foreach ($rows as $row) {
            self::quietly('напоминания услуги №' . $row['cms_deal_id'], static function () use ($row): void {
                $known = self::services([(int)$row['cms_deal_id']])[0] ?? null;
                $end = (new Query())->from(CmsDeal::tableName())->select('end_at')->where(['id' => $row['cms_deal_id'], 'is_active' => 1])->scalar();
                if ($known && (int)$end === (int)$row['end_at'] && self::alive($known)) {
                    return;
                }
                CmsWebNotify::updateAll(['is_read' => 1, 'is_seen' => 1], ['event_key' => self::key((int)$row['cms_deal_id'], $row['kind'] . ':' . $row['ref']), 'is_read' => 0]);
                self::mark((int)$row['id'], ['done_at' => time()]);
            });
        }
    }

    private static function key(int $service, string $what): string
    {
        return 'cms-ai.site:' . $service . ':' . $what;
    }

    /** The bell, and whatever the employee has chosen beside it. Called inside the transaction of its row. */
    public static function tell(array $known, string $kind, string $what, string $name, string $comment = ''): void
    {
        if (!Yii::$app->has('notifications')) {
            return;
        }
        $model = CmsLead::findOne((int)$known['lead']) ?? CmsDeal::findOne((int)$known['service']);
        Yii::$app->notifications->notify(self::recipients((int)$known['lead']), $kind, array_filter(['name' => $name, 'comment' => $comment, 'model' => $model, 'eventKey' => self::key((int)$known['service'], $what)]));
    }

    /** The responsible of the deal; there is none or he works no more — who has given the site, then who has made it; nobody of them — every administrator. @return int[] */
    public static function recipients(int $lead): array
    {
        $row = (new Query())->from(SiteOrders::TABLE)->where(['cms_lead_id' => $lead])->one() ?: [];
        foreach ([CmsLead::find()->select('executor_id')->where(['id' => $lead])->scalar(), $row['handed_by'] ?? null, $row['created_by'] ?? null] as $id) {
            $user = $id ? CmsUser::findOne((int)$id) : null;
            if ($user && $user->is_active && $user->is_worker) {
                return [(int)$user->id];
            }
        }
        return EngineLimits::administrators();
    }

    public static function host(string $url): string
    {
        $host = (string)parse_url($url, PHP_URL_HOST);
        return idn_to_utf8($host) ?: ($host ?: 'клиента');
    }

    /** One that fails does not stop the others, and is tried again by the next job. */
    public static function quietly(string $what, callable $do): void
    {
        try {
            $do();
        } catch (\Throwable $e) {
            Yii::error('SkeekS Сайт: ' . $what . ': ' . get_class($e) . ' ' . $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine(), self::class);
        }
    }

    // ---------- the card of the deal ----------

    /** «Срок сайта»: till when, whether it is off, what a bill has done; and the removal when its time has come. */
    public static function cardRow(CmsLead $lead, array $row): string
    {
        $service = self::installed() && (string)$row['code'] !== '' ? SiteHandoverTerm::service($row) : null;
        if (!$service || !$service->end_at) {
            return '';
        }
        $end = (int)$service->end_at;
        $known = ['service' => (int)$service->id, 'lead' => (int)$lead->id, 'target' => (string)$row['target']];
        $bill = (new Query())->from(self::TABLE)->where(['kind' => 'bill', 'state' => 'paid', 'cms_deal_id' => $service->id])->orderBy(['id' => SORT_DESC])->one();
        $notes = [];
        if ($bill) {
            $notes[] = 'Счёт №' . $bill['ref'] . ($bill['undone_at'] ? ' больше не оплачен, срок оставлен.' : ' продлил услугу.');
        }
        if ($end > time()) {
            $reason = $service->is_active ? self::site($known)['reason'] : 'Услуга сайта выключена.';
            $notes[] = $reason === null ? '' : 'Сейчас сайт не работает: ' . $reason;
            return UnitCrmActions::row('calendar', 'Срок сайта', 'До ' . SiteHandoverWords::day($end), implode(' ', array_filter($notes)));
        }
        $refusal = SiteRemoval::refusal($lead);
        $notes[] = $refusal ?? 'Сайт можно удалить.';
        return UnitCrmActions::row('calendar', 'Срок сайта', 'Закончился ' . SiteHandoverWords::day($end), implode(' ', array_filter($notes))) . ($refusal === null ? SiteRemoval::button((int)$lead->id) : '');
    }
}
