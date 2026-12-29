<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\TooManyRequestsHttpException;

/**
 * Simple limits of SkeekS AI usage (step З4): while engines work on subscriptions the price is unknown, so a limit is
 * counted in units the studio understands — runs and tokens (input without the cache plus output) — per day and per
 * month, for an employee and for the project (the site), plus the number of runs working at once.
 *
 * Project params, all optional; a missing, zero or empty value means "no limit" (the default: everything off):
 *
 *     'cmsAi' => ['limits' => [
 *         'user'    => ['runsPerDay' => 100, 'tokensPerDay' => 5000000, 'runsPerMonth' => 1500, 'tokensPerMonth' => 60000000, 'parallel' => 2],
 *         'project' => ['runsPerDay' => 250, 'tokensPerDay' => 12000000, 'runsPerMonth' => 4000, 'tokensPerMonth' => 150000000, 'parallel' => 3],
 *     ]]
 *
 * The check runs only before a new order (ChatApi::send). A confirmation of an action shown in the chat and the
 * follow-up of a message added during a run continue an accepted order and are not refused; a run already working is
 * never cut off. Tokens of a run are known when it ends, so a working run counts as one run and no tokens yet — the
 * limit may be overstepped by what the runs already working spend ("parallel" bounds that). Day and month follow the
 * time zone of the application. Every run counts (an order, a confirmation, a follow-up), whatever its result.
 *
 * These limits are the studio's: runs of clients never count here. In a client's space the limits are those of his service
 * (scope `service`), `parallel` by its tariff (ClientQueue::allowed), and params cmsAi.client.limits: `runsPerDay`, `runsPerMonth`; units are the
 * measure of the work, so there are none in tokens. How many runs of all clients the executor takes at once and in what order — ClientQueue.
 */
final class UsageLimits
{
    public const SCOPES = ['user', 'project'];
    public const KEYS = ['runsPerDay', 'tokensPerDay', 'runsPerMonth', 'tokensPerMonth', 'parallel'];

    private const MONTHS = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

    /** Limits from params cmsAi.limits: [scope => [key => positive int]] without the switched-off ones. */
    public static function config(?array $params = null): array
    {
        $limits = $params === null ? (Yii::$app->params['cmsAi']['limits'] ?? []) : ($params['cmsAi']['limits'] ?? []);
        $result = [];
        foreach (self::SCOPES as $scope) {
            foreach (self::KEYS as $key) {
                $value = $limits[$scope][$key] ?? null;
                if (is_numeric($value) && (int)$value > 0) {
                    $result[$scope][$key] = (int)$value;
                }
            }
        }
        return $result;
    }

    /** Start of the current day and month, and when each period resets (application time zone). */
    public static function periods(?int $now = null): array
    {
        $now ??= time();
        $day = (int)strtotime('today', $now);
        $month = (int)strtotime(date('Y-m-01 00:00:00', $now));
        return [
            'day' => ['since' => $day, 'reset' => (int)strtotime('tomorrow', $now)],
            'month' => ['since' => $month, 'reset' => (int)strtotime('first day of next month 00:00:00', $now)],
        ];
    }

    /**
     * Before a new order: refuses with 429 and a text for the employee when a limit is spent.
     * The caller is ChatApi::send after its repeat check (a repeated message returns its run, never a refusal).
     */
    public static function ensure(int $siteId, int $userId): void
    {
        $refusal = self::refusal($siteId, $userId);
        if ($refusal !== null) {
            throw new TooManyRequestsHttpException($refusal);
        }
    }

    /** The text of the first spent limit, or null when a new order may start. */
    public static function refusal(int $siteId, int $userId, ?int $now = null): ?string
    {
        if (!Space::isClient() && !self::config()) {
            return null;
        }
        // The day of all clients together, in money, and an account without it (ClientSpend).
        if (Space::isClient() && ($stop = ClientSpend::refusal($now)) !== null) {
            return $stop;
        }
        if (Space::isClient() && ($stop = ClientStorage::refusal(Space::current())) !== null) {
            return $stop;
        }
        foreach (self::state($siteId, $userId, $now) as $item) {
            if ($item['spent']) {
                return self::message($item);
            }
        }
        return null;
    }

    /**
     * Every configured limit with its use, in the order of the check: at once, the day, the month; the employee
     * before the project. [scope, key, period, metric, used, limit, spent, reset, resetText, title]
     */
    public static function state(int $siteId, int $userId, ?int $now = null): array
    {
        $config = Space::isClient() ? self::clientConfig() : self::config();
        if (!$config) {
            return [];
        }
        $periods = self::periods($now);
        $items = [];
        foreach ([['parallel', null, 'active'], ['runsPerDay', 'day', 'runs'], ['tokensPerDay', 'day', 'tokens'],
                     ['runsPerMonth', 'month', 'runs'], ['tokensPerMonth', 'month', 'tokens']] as [$key, $period, $metric]) {
            foreach (Space::isClient() ? ['service'] : self::SCOPES as $scope) {
                $limit = $config[$scope][$key] ?? null;
                if ($limit === null) {
                    continue;
                }
                $user = $scope === 'user' ? $userId : null;
                $used = $period === null ? self::active($siteId, $user) : self::used($siteId, $user, $periods[$period]['since'])[$metric];
                $items[] = [
                    'scope' => $scope, 'key' => $key, 'period' => $period, 'metric' => $metric, 'used' => $used, 'limit' => $limit,
                    'spent' => $used >= $limit, 'reset' => $period === null ? null : $periods[$period]['reset'],
                    'resetText' => $period === null ? null : self::resetText($periods[$period]['reset'], $now),
                    'title' => self::title($scope, $period, $metric),
                ];
            }
        }
        return $items;
    }

    /**
     * For an administrator: employees of the site with runs this month and their use against the employee limits.
     * [userId => [key => used]]
     */
    public static function byUser(int $siteId, ?int $now = null): array
    {
        $periods = self::periods($now);
        $rows = [];
        foreach (['day', 'month'] as $period) {
            foreach (self::base($siteId)->andWhere(['>=', 'r.created_at', $periods[$period]['since']])
                ->select(['user' => 'r.created_by', 'runs' => 'COUNT(*)', 'tokens' => self::TOKENS])->groupBy('r.created_by')->all() as $row) {
                $key = $period === 'day' ? 'PerDay' : 'PerMonth';
                $rows[(int)$row['user']]['runs' . $key] = (int)$row['runs'];
                $rows[(int)$row['user']]['tokens' . $key] = (int)$row['tokens'];
            }
        }
        foreach (self::base($siteId)->andWhere(['r.status' => ChatApi::ACTIVE])->select(['user' => 'r.created_by', 'n' => 'COUNT(*)'])
            ->groupBy('r.created_by')->all() as $row) {
            $rows[(int)$row['user']]['parallel'] = (int)$row['n'];
        }
        return $rows;
    }

    /** Limits of one client's service. */
    private static function clientConfig(): array
    {
        $limits = (array)['parallel' => ClientQueue::allowedOf(Space::current())] + (array)(Clients::params()['limits'] ?? []);
        return ['service' => array_filter(array_map('intval', array_intersect_key($limits, ['parallel' => 1, 'runsPerDay' => 1, 'runsPerMonth' => 1])), static fn(int $v): bool => $v > 0)];
    }

    /** Tokens that count: input without the cache plus output (cached is a part of input, RunBridge::saveUsage). */
    private const TOKENS = 'COALESCE(SUM(GREATEST(0, r.tokens_input - r.tokens_cached) + r.tokens_output), 0)';

    /** Runs of the studio on the site or, in a client's space, of his service. */
    private static function base(int $siteId): Query
    {
        return (new Query())->from(['r' => ChatApi::RUN])->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')->where(['c.site_id' => $siteId, 'c.space_deal_id' => Space::current(), 'r.kind' => null]);
    }

    /** Runs and tokens of the period: of the employee or, without one, of the whole project. */
    private static function used(int $siteId, ?int $userId, int $since): array
    {
        $query = self::base($siteId)->andWhere(['>=', 'r.created_at', $since]);
        if ($userId !== null) {
            $query->andWhere(['r.created_by' => $userId]);
        }
        $row = $query->select(['runs' => 'COUNT(*)', 'tokens' => self::TOKENS])->one();
        return ['runs' => (int)($row['runs'] ?? 0), 'tokens' => (int)($row['tokens'] ?? 0)];
    }

    private static function active(int $siteId, ?int $userId): int
    {
        $query = self::base($siteId)->andWhere(['r.status' => ChatApi::ACTIVE]);
        if ($userId !== null) {
            $query->andWhere(['r.created_by' => $userId]);
        }
        return (int)$query->count();
    }

    private static function title(string $scope, ?string $period, string $metric): string
    {
        $who = ['user' => 'Мои', 'project' => 'Проект:', 'service' => 'Услуга:'][$scope];
        if ($period === null) {
            return $who . ' одновременно';
        }
        return $who . ' ' . ($metric === 'runs' ? 'поручения' : 'токены') . ' ' . ($period === 'day' ? 'за сегодня' : 'за месяц');
    }

    /** The refusal for the employee: which limit, how much is used and when it resets. */
    private static function message(array $item): string
    {
        if ($item['scope'] === 'service') {
            return $item['period'] === null ? 'По этой услуге уже выполняется ' . ($item['limit'] > 1 ? 'предельное число поручений (' . $item['limit'] . ')' : 'поручение') . ', ваше или коллеги. Отправьте сообщение, когда оно закончится.'
                : 'Поручения ' . ($item['period'] === 'day' ? 'на сегодня' : 'на этот месяц') . ' закончились: ' . $item['used'] . ' из ' . $item['limit'] . '. Продолжить можно ' . $item['resetText'] . '.';
        }
        $own = $item['scope'] === 'user';
        if ($item['period'] === null) {
            return ($own ? 'Сейчас уже выполняется ваших поручений: ' : 'Сейчас уже выполняется поручений по этому сайту: ')
                . $item['used'] . ' — это предел одновременных (' . $item['limit'] . '). Дождитесь окончания одного из них или остановите его.';
        }
        $what = $item['metric'] === 'runs'
            ? 'поручений ' . $item['used'] . ' из ' . $item['limit']
            : 'токенов ' . self::tokens($item['used']) . ' из ' . self::tokens($item['limit']);
        return ($own ? 'Ваш лимит SkeekS AI ' : 'Лимит SkeekS AI для этого сайта ')
            . ($item['period'] === 'day' ? 'на сегодня' : 'на этот месяц') . ' исчерпан: ' . $what . '. '
            . 'Сброс ' . $item['resetText'] . '. Поручения, которые уже выполняются, доработают; поднять лимит может администратор.';
    }

    /** "завтра в 00:00" or "1 января в 00:00". */
    public static function resetText(int $reset, ?int $now = null): string
    {
        $now ??= time();
        if ($reset === (int)strtotime('tomorrow', $now)) {
            return 'завтра в ' . date('H:i', $reset);
        }
        return (int)date('j', $reset) . ' ' . self::MONTHS[(int)date('n', $reset)] . ' в ' . date('H:i', $reset);
    }

    /** 950, 12 тыс., 1,2 млн. */
    public static function tokens(int $n): string
    {
        if ($n >= 1000000) {
            return str_replace('.', ',', rtrim(rtrim(number_format($n / 1000000, 1, '.', ''), '0'), '.')) . ' млн';
        }
        if ($n >= 1000) {
            return (int)round($n / 1000) . ' тыс.';
        }
        return (string)$n;
    }
}
