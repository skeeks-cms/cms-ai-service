<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;

/**
 * Money clients spend at the supplier of the model while it is paid by a key and not by a subscription: the limit of a day for all of them together.
 * Units are the measure of one service; this one is the studio's own protection from many newcomers, an abuse or a mistake.
 *
 *     'cmsAi' => ['client' => ['spend' => ['perDay' => 15, 'warnPercent' => 70]]]   // dollars by the prices of the catalog; no perDay — no limit
 *
 * Counted are runs of clients closed since the beginning of the day (days of the CRM), the ones the studio pays for too, plus UnitGate::estimate() for each still
 * working: many at once do not slip past. A run without a price goes by its units. Pictures are not in it: they are made by another connection.
 *
 * Asked where the other limits of a client are (UsageLimits::refusal): before a new order only. A repeat, a confirmation and a message added on the way go on.
 *
 * Pictures have a number of their own for the day: 'pictures' => ['perDay' => 60] (picturesLeft).
 *
 * Here is also the answer to an account without money: the supplier has said it takes no requests (EngineCheck), so an order could only fail. A check too old says nothing.
 */
final class ClientSpend
{
    public const KIND = 'cms-ai.client.spend';
    public const WARN_PERCENT = 70;

    private const TOMORROW = 'Помощник сегодня выполнил все поручения, на которые рассчитан день. Отправьте сообщение завтра, юниты не потрачены.';
    private const AWAY = 'Помощник временно недоступен. Попробуйте позже, юниты не потрачены.';

    /** Dollars a day for all clients, null — without a limit. A value that is not a number is a mistake of the settings: nothing is let through. */
    public static function perDay(): ?float
    {
        $value = ((array)(Clients::params()['spend'] ?? []))['perDay'] ?? null;
        if ($value === null || $value === 0 || $value === false) {
            return null;
        }
        if (!is_numeric($value) || (float)$value < 0) {
            Yii::error('SkeekS AI: cmsAi.client.spend.perDay is not a number of dollars.', self::class);
            return 0.0;
        }
        return (float)$value;
    }

    private static function since(int $now): int
    {
        return (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', $now));
    }

    /** Dollars spent by clients today: [spent, reserved — for the runs still working]. */
    public static function today(?int $now = null): array
    {
        $base = static fn(): Query => (new Query())->from(ChatApi::RUN)->where(['kind' => null])->andWhere(['not', ['space_deal_id' => null]]);
        $spent = (float)$base()->andWhere(['>=', 'finished_at', self::since($now ?? time())])->sum('COALESCE([[cost_usd]], [[units]] / 1000000, 0)');
        $reserved = 0;
        foreach ($base()->andWhere(['status' => ChatApi::ACTIVE])->select('engine')->column() as $engine) {
            $reserved += UnitGate::estimate((string)$engine);
        }
        return ['spent' => $spent, 'reserved' => $reserved / 1000000];
    }

    /** Why a client's new order is not taken now, null — it is. $engine — the one it is going to run on, when it is known. */
    public static function refusal(?int $now = null, ?string $engine = null): ?string
    {
        $now ??= time();
        if (self::empty($engine === null ? ClientModels::engines() : [$engine], $now)) {
            return self::AWAY;
        }
        $limit = self::perDay();
        if ($limit === null) {
            return null;
        }
        $today = self::today($now);
        return $today['spent'] + $today['reserved'] >= $limit ? self::TOMORROW : null;
    }

    /**
     * Pictures all clients together may still have today, null — not limited. Everybody's pictures are made by the studio's own connection
     * (skeeks-ai-runner, «Картинки»), whose limit is common with employees; a client pays for one in units (RunUnits, perImage), which does not
     * protect that limit. Told to the executor when a run begins; the ones still working are not in it.
     */
    public static function picturesLeft(?int $now = null): ?int
    {
        $limit = ((array)(Clients::params()['pictures'] ?? []))['perDay'] ?? null;
        if (!is_numeric($limit)) {
            return null;
        }
        $made = (int)(new Query())->from(ChatApi::RUN)->where(['kind' => null])->andWhere(['not', ['space_deal_id' => null]])->andWhere(['>=', 'finished_at', self::since($now ?? time())])->sum('images');
        return max(0, (int)$limit - $made);
    }

    /** No connection of the list can work: each has been told by its supplier to have no money. */
    private static function empty(array $engines, int $now): bool
    {
        if (!$engines) {
            return false;
        }
        $states = EngineCheck::states();
        foreach ($engines as $engine) {
            $state = $states[$engine] ?? null;
            if ($state === null || $state['balance'] === null || $state['balance']['available'] || (int)$state['balanceAt'] < $now - EngineCheck::STALE) {
                return false;
            }
        }
        return true;
    }

    /** The administrators hear of the day coming to its limit and of its end, once a day each. From the job of the connections (EngineCheck), never in the way of an order. */
    public static function tell(?int $now = null): void
    {
        $now ??= time();
        $limit = Clients::enabled() ? self::perDay() : null;
        if ($limit === null || $limit <= 0 || !Yii::$app->has('notifications')) {
            return;
        }
        try {
            $spent = self::today($now)['spent'];
            $warn = ((array)(Clients::params()['spend'] ?? []))['warnPercent'] ?? null;
            $warn = is_numeric($warn) && $warn > 0 && $warn <= 100 ? (float)$warn : self::WARN_PERCENT;
            if ($spent < $limit * $warn / 100) {
                return;
            }
            $over = $spent >= $limit;
            $money = EngineCheck::amount('USD', $spent) . ' из ' . EngineCheck::amount('USD', $limit);
            $ids = array_filter(array_map('intval', (array)(Clients::params()['notify'] ?? []))) ?: EngineLimits::administrators();
            Yii::$app->notifications->notify($ids, self::KIND, [
                'name' => $over ? 'SkeekS AI: дневной предел расхода клиентов исчерпан, ' . $money . '. Новые поручения клиентов не принимаются до завтра.'
                    : 'SkeekS AI: клиенты сегодня израсходовали ' . $money . '. На пределе новые поручения перестанут приниматься до завтра.',
                'eventKey' => self::KIND . ':' . UnitAccount::format('Y-m-d', $now) . ':' . ($over ? 'over' : 'near')]);
        } catch (\Throwable $e) {
            Yii::error($e, self::class);
        }
    }
}
