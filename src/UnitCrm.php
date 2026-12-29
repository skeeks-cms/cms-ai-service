<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsDealType;
use skeeks\cms\rbac\CmsManager;
use Yii;
use yii\db\Query;

/**
 * The CRM side of the SkeekS AI service (platform-plan crm/ai-units.md, sections 4.6, 5.1, 5.4, 6.2, 6.3; step У2-4):
 * the service type, who may act on the unit account of a service, tariffs, the summary and breakdowns the card shows,
 * the words a grant form shows before it saves.
 *
 * Rights are the rights of the CRM service (owner decision 21.12.2026): an employee acts on the account of a service
 * when the service itself is his — the administration, the right of the services section (`cms/admin-company`, the
 * permission of AdminCmsDealController) and the service among those he sees (`CmsDeal::find()->forManager()`), exactly
 * what the card and its own windows («Что открыто клиенту», «Перенести в другую услугу») check. The package adds no
 * permission of its own.
 *
 *     'cmsAi' => ['units' => [
 *         'dealType' => 'SkeekS AI',            // the name a new service type gets; the type is found by DEAL_TYPE_CODE
 *         'tariffs' => [                         // the grant form's list; units — the package of the tariff
 *             ['code' => 'start', 'name' => 'Старт', 'price' => 350, 'days' => 7, 'units' => 1750000],
 *             ['code' => 'pro20', 'name' => 'Pro 20', 'price' => 2000, 'days' => 30, 'units' => 10000000],
 *         ],
 *         'warnShare' => 0.2,                    // share of granted in the term: the low balance warning (as UnitNotice of the window)
 *         'warnDays' => 3,                       // days before the end of the term: the expiry warning
 *     ]]
 */
final class UnitCrm
{
    /** The code of the service type (CmsDealType::$code): people may rename the type, the code stays. */
    public const DEAL_TYPE_CODE = 'skeeks-ai';
    public const DEAL_TYPE = 'SkeekS AI';
    /** The resource type of the account in dealAccess.resourceProviders. */
    public const RESOURCE = 'skeeks_ai_units';
    /** The service section: actions of the account are its hidden actions (UnitCrmActions). */
    public const DEAL_ROUTE = '/cms/admin-cms-deal';
    public const SERVICES_PERMISSION = 'cms/admin-company';
    /** The share of granted in the term below which the balance is low (cmsAi.units.warnShare, a fraction like 0.2). */
    public const WARN_SHARE = 0.2;
    public const WARN_DAYS = 3;

    /** Spending of chats without a project (and of hidden ones, Projects). */
    public const NO_PROJECT = 'Чаты без проекта';
    public const KIND_NAMES = ['grant' => 'Начисление', 'topup' => 'Докупка', 'debit' => 'Расход', 'burn' => 'Сгорание',
        'adjust' => 'Корректировка', 'refund' => 'Возврат'];
    public const REMAINDER_NAMES = [
        'cap' => 'Перенести, но не больше нового пакета',
        'carry' => 'Перенести весь',
        'burn' => 'Сжечь',
    ];

    private const MONTHS = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

    public static function params(): array
    {
        $units = Yii::$app->params['cmsAi']['units'] ?? [];
        return is_array($units) ? $units : [];
    }

    /** The project set up units: without it the section «SkeekS AI» and its menu item do not exist. */
    public static function configured(): bool
    {
        return self::params() !== [];
    }

    public static function dealTypeName(): string
    {
        $name = trim((string)(self::params()['dealType'] ?? ''));
        return $name !== '' ? $name : self::DEAL_TYPE;
    }

    /** skeeks/cms keeps codes of service types (an older core has none: the type is then found by its name). */
    public static function hasTypeCodes(): bool
    {
        return method_exists(CmsDealType::class, 'hasCodeColumn') && CmsDealType::hasCodeColumn();
    }

    /**
     * The service type «SkeekS AI»: by its code, whatever its name is now. While no type has the code — by the name among
     * the types without a code (an older core, or the code not set yet: the migration m261222_120000, `cms-ai-units/deal-type`).
     * $create — give the code to the type found by the name, or make the type.
     */
    public static function dealTypeId(bool $create = false): ?int
    {
        $codes = self::hasTypeCodes();
        if ($codes && ($id = CmsDealType::find()->andWhere(['code' => self::DEAL_TYPE_CODE])->select('id')->scalar())) {
            return (int)$id;
        }
        $id = CmsDealType::find()->andWhere(['name' => self::dealTypeName()] + ($codes ? ['code' => null] : []))
            ->orderBy(['id' => SORT_ASC])->select('id')->scalar();
        if ($id) {
            if ($create && $codes) {
                CmsDealType::updateAll(['code' => self::DEAL_TYPE_CODE], ['id' => (int)$id, 'code' => null]);
            }
            return (int)$id;
        }
        if (!$create) {
            return null;
        }
        // A regular service; the term is set by every grant (a 7-day tariff exists), the period only hints the bill.
        $type = new CmsDealType(['name' => self::dealTypeName(), 'is_periodic' => 1, 'period' => CmsDealType::PERIOD_MONTH,
            'description' => 'Помощник SkeekS AI: юниты по тарифу на срок услуги.'] + ($codes ? ['code' => self::DEAL_TYPE_CODE] : []));
        if (!$type->save()) {
            throw new \RuntimeException('Тип услуги не создан: ' . implode('; ', $type->getFirstErrors()));
        }
        return (int)$type->id;
    }

    public static function isAiDeal(CmsDeal $deal): bool
    {
        $type = self::dealTypeId();
        return $type !== null && (int)$deal->cms_deal_type_id === $type;
    }

    public static function ready(): bool
    {
        return Yii::$app->db->getTableSchema(UnitAccount::ACCOUNT) !== null;
    }

    /** The account of a service, null without one. */
    public static function account(int $dealId): ?array
    {
        if (!self::ready()) {
            return null;
        }
        return (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $dealId])->one() ?: null;
    }

    /**
     * May the user act on the account of this service: the administration, the services section and the service among
     * those he sees. $user null — the signed-in user.
     */
    public static function canManage(CmsDeal $deal, $user = null): bool
    {
        if ($user === null) {
            if (!Yii::$app->has('user') || Yii::$app->user->isGuest) {
                return false;
            }
            $user = Yii::$app->user->identity;
        }
        if (!$user || !$deal->id) {
            return false;
        }
        $auth = Yii::$app->authManager;
        if (!$auth->checkAccess($user->id, CmsManager::PERMISSION_ADMIN_ACCESS) || !$auth->checkAccess($user->id, self::SERVICES_PERMISSION)) {
            return false;
        }
        return CmsDeal::find()->forManager($user)->andWhere([CmsDeal::tableName() . '.id' => (int)$deal->id])->exists();
    }

    /**
     * Tariffs of the grant form from params cmsAi.units.tariffs: code => [code, name, price, days, units, and, when given, parallel, pictures and storage in megabytes (ClientTariff)]. A list or a
     * map by code; a row without a code, a positive number of days or units is skipped.
     */
    public static function tariffs(): array
    {
        $result = [];
        foreach ((array)(self::params()['tariffs'] ?? []) as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = (string)($row['code'] ?? (is_string($key) ? $key : ''));
            $days = (int)($row['days'] ?? 0);
            $units = (int)($row['units'] ?? 0);
            if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $code) || $days <= 0 || $units <= 0) {
                continue;
            }
            $result[$code] = ['code' => $code, 'name' => trim((string)($row['name'] ?? '')) ?: $code,
                'price' => isset($row['price']) ? (float)$row['price'] : null, 'days' => $days, 'units' => $units]
                + array_filter(['parallel' => (int)($row['parallel'] ?? 0), 'pictures' => (int)($row['pictures'] ?? 0), 'storage' => (int)($row['storage'] ?? 0)], static fn(int $n): bool => $n > 0);
        }
        return $result;
    }

    /** The name of a tariff by its code (the code itself for a tariff no longer in params), null without one. */
    public static function tariffName(?string $code): ?string
    {
        return $code === null || $code === '' ? null : (self::tariffs()[$code]['name'] ?? $code);
    }

    public static function warnShare(): float
    {
        $share = self::params()['warnShare'] ?? self::WARN_SHARE;
        return is_numeric($share) && (float)$share > 0 && (float)$share < 1 ? (float)$share : self::WARN_SHARE;
    }

    /** The warning share in whole per mille (integer arithmetic of the low balance check and its SQL). */
    public static function warnPermille(): int
    {
        return (int)round(self::warnShare() * 1000);
    }

    public static function warnDays(): int
    {
        $days = (int)(self::params()['warnDays'] ?? self::WARN_DAYS);
        return $days > 0 ? $days : self::WARN_DAYS;
    }

    /**
     * What the card shows: balance, debt, term, tariff, granted and spent in the term, warnings that are due or were
     * sent, the projects of the account.
     */
    public static function summary(array $account, ?int $now = null): array
    {
        $now ??= time();
        $id = (int)$account['id'];
        $end = UnitAccount::termEnd($account);
        $since = $account['term_started_at'] !== null ? (int)$account['term_started_at'] : null;
        $spent = -(int)(new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $id, 'kind' => ['debit', 'refund']])
            ->andFilterWhere(['>=', 'created_at', $since])->sum('amount');
        $balance = (int)$account['balance'];
        $granted = (int)$account['granted'];
        $tariff = self::tariffName($account['tariff']);
        return [
            'balance' => $balance, 'debt' => $balance < 0 ? -$balance : 0, 'granted' => $granted, 'spent' => max(0, $spent),
            'termStart' => $since, 'termEnd' => $end, 'expired' => $end !== null && $end <= $now, 'tariff' => $tariff,
            'low' => self::isLow($balance, $granted), 'expiring' => self::isExpiring($end, $now),
            'warnedAt' => $account['warned_at'] !== null ? (int)$account['warned_at'] : null,
            'expiryWarnedAt' => $account['expiry_warned_at'] !== null ? (int)$account['expiry_warned_at'] : null,
            'projects' => UnitAccount::projects($id),
        ];
    }

    /** The balance is below the warning share of what was granted in the term (or is a debt). */
    public static function isLow(int $balance, int $granted): bool
    {
        return $granted > 0 && $balance * 1000 < $granted * self::warnPermille();
    }

    /** The term ends within the warning days. */
    public static function isExpiring(?int $end, int $now): bool
    {
        return $end !== null && $end > $now && $end - $now <= self::warnDays() * 86400;
    }

    /**
     * The tone of an account in lists, as in the other service lists: danger — a debt or the term is over, warning — low or
     * ending soon, '' — neither. In SQL — AiUnitAccountQuery::toneOrder.
     */
    public static function tone(int $balance, int $granted, ?int $end, int $now): string
    {
        if ($balance < 0 || ($end !== null && $end <= $now)) {
            return 'danger';
        }
        return self::isLow($balance, $granted) || self::isExpiring($end, $now) ? 'warning' : '';
    }

    /**
     * Facts of the accounts of one page of the list, a query each: account id => [spent in the term, sites, last run
     * [id, created_at, created_by, site_id]].
     *
     * @param int[] $accountIds
     */
    public static function listFacts(array $accountIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $accountIds)));
        $facts = array_fill_keys($ids, ['spent' => 0, 'sites' => [], 'run' => null]);
        if (!$ids) {
            return [];
        }
        $spent = (new Query())->from(['e' => UnitAccount::ENTRY])->innerJoin(['a' => UnitAccount::ACCOUNT], 'a.id = e.account_id')
            ->select(['id' => 'e.account_id', 'spent' => 'SUM(-e.amount)'])->where(['e.account_id' => $ids, 'e.kind' => ['debit', 'refund']])
            ->andWhere(['or', ['a.term_started_at' => null], 'e.created_at >= a.term_started_at'])->groupBy('e.account_id')->all();
        foreach ($spent as $row) {
            $facts[(int)$row['id']]['spent'] = max(0, (int)$row['spent']);
        }
        foreach ((new Query())->from(UnitAccount::PROJECT)->where(['account_id' => $ids])->orderBy(['site_id' => SORT_ASC])->all() as $row) {
            $facts[(int)$row['account_id']]['sites'][] = (int)$row['site_id'];
        }
        $last = (new Query())->from(ChatApi::RUN)->select(['id' => 'MAX(id)'])->where(['account_id' => $ids])->groupBy('account_id');
        $runs = (new Query())->from(['r' => ChatApi::RUN])->leftJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')
            ->select(['r.id', 'r.account_id', 'r.created_at', 'r.created_by', 'c.site_id'])->where(['r.id' => $last])->all();
        foreach ($runs as $run) {
            $facts[(int)$run['account_id']]['run'] = $run;
        }
        return $facts;
    }

    /**
     * Spending of the account between $from and $to by projects (ai_project_id), people (user_id) and connections with
     * models (engine, model): debits minus refunds, the largest first. [projects => [[key, label, units]], …].
     */
    public static function breakdown(int $accountId, ?int $from, ?int $to = null): array
    {
        $base = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $accountId, 'kind' => ['debit', 'refund']])
            ->andFilterWhere(['>=', 'created_at', $from])->andFilterWhere(['<', 'created_at', $to]);
        $group = static function (array $columns) use ($base): array {
            return (clone $base)->select(array_merge($columns, ['units' => 'SUM(-amount)']))->groupBy($columns)
                ->orderBy(['units' => SORT_DESC])->all();
        };
        // Projects of SkeekS AI; chats without one (no project or a hidden one) are one line.
        $rows = $group(['ai_project_id']);
        $labels = Projects::labels(array_column($rows, 'ai_project_id'));
        $projects = [];
        foreach ($rows as $row) {
            $project = isset($labels[(int)$row['ai_project_id']]) ? (int)$row['ai_project_id'] : null;
            $projects[(int)$project] ??= ['key' => $project, 'label' => $project === null ? self::NO_PROJECT : $labels[$project], 'units' => 0];
            $projects[(int)$project]['units'] += (int)$row['units'];
        }
        usort($projects, static fn(array $a, array $b) => $b['units'] <=> $a['units']);
        $rows = $group(['user_id']);
        $names = self::userNames(array_filter(array_column($rows, 'user_id')));
        $people = [];
        foreach ($rows as $row) {
            $user = $row['user_id'] === null ? null : (int)$row['user_id'];
            $people[] = ['key' => $user, 'label' => $user === null ? 'Не указан' : ($names[$user] ?? 'Сотрудник №' . $user), 'units' => (int)$row['units']];
        }
        $models = [];
        foreach ($group(['engine', 'model']) as $row) {
            $label = trim((string)$row['engine'] . ($row['model'] ? ' · ' . $row['model'] : ''));
            $models[] = ['key' => $label, 'label' => $label !== '' ? $label : 'Не указано', 'units' => (int)$row['units']];
        }
        return ['projects' => $projects, 'people' => $people, 'models' => $models];
    }

    /**
     * Terms of the account for a choice of the period: each grant starts one, the next grant (or now) ends it.
     * [[from, to (null — running), end of the service set by the grant, tariff]], the latest first.
     */
    public static function terms(int $accountId): array
    {
        $grants = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $accountId, 'kind' => 'grant'])
            ->select(['created_at', 'term_end', 'tariff'])->orderBy(['id' => SORT_ASC])->all();
        $terms = [];
        foreach ($grants as $i => $grant) {
            $terms[] = ['from' => (int)$grant['created_at'], 'to' => isset($grants[$i + 1]) ? (int)$grants[$i + 1]['created_at'] : null,
                'end' => $grant['term_end'] !== null ? (int)$grant['term_end'] : null, 'tariff' => $grant['tariff']];
        }
        return array_reverse($terms);
    }

    /**
     * The words a grant form shows before it saves: what is granted, what happens to the remainder, until when the
     * service runs. The same rules as UnitAccount::grant.
     */
    public static function grantSummary(array $account, int $amount, int $termEnd, string $remainder, ?int $now = null): string
    {
        $now ??= time();
        $balance = (int)$account['balance'];
        $oldEnd = UnitAccount::termEnd($account);
        $words = ['Будет начислено ' . self::units($amount) . ' юнитов.'];
        if ($balance < 0) {
            $words[] = 'Сначала будет погашен долг ' . self::units(-$balance) . ', останется ' . self::units($amount + $balance) . '.';
        } elseif ($balance > 0 && $oldEnd !== null && $oldEnd <= $now) {
            $words[] = 'Остаток прошлого срока ' . self::units($balance) . ' сгорит.';
        } elseif ($balance > 0) {
            if ($remainder === 'carry' || ($remainder === 'cap' && $balance <= $amount)) {
                $words[] = 'Остаток ' . self::units($balance) . ' переносится.';
            } elseif ($remainder === 'cap') {
                $words[] = 'Из остатка ' . self::units($balance) . ' переносится ' . self::units($amount) . ' (объём нового пакета), '
                    . self::units($balance - $amount) . ' сгорит.';
            } else {
                $words[] = 'Остаток ' . self::units($balance) . ' сгорит.';
            }
        }
        $words[] = 'Услуга действует до ' . self::date(UnitAccount::endOfDay($termEnd), $now) . '.';
        return implode(' ', $words);
    }

    /** «10 млн», «1,75 млн», «33 тыс.», «850»; a sign only for negatives. */
    public static function units(int $units): string
    {
        $sign = $units < 0 ? '−' : '';
        $abs = abs($units);
        if ($abs >= 1000000) {
            $value = $abs / 1000000;
            $text = self::number($value, $value < 10 ? 2 : 1) . ' млн';
        } elseif ($abs >= 1000) {
            $value = $abs / 1000;
            $text = self::number($value, $value < 10 ? 1 : 0) . ' тыс.';
        } else {
            $text = (string)$abs;
        }
        return $sign . $text;
    }

    /** «20 января», with the year when it is not the current one. */
    public static function date(int $time, ?int $now = null): string
    {
        $now ??= time();
        $f = static fn(string $format, int $t) => UnitAccount::format($format, $t);
        return (int)$f('j', $time) . ' ' . self::MONTHS[(int)$f('n', $time)] . ($f('Y', $time) !== $f('Y', $now) ? ' ' . $f('Y', $time) : '');
    }

    /** «до 20 января, осталось 12 дней» / «закончился 20 декабря» / «без срока». */
    public static function termText(?int $end, ?int $now = null): string
    {
        $now ??= time();
        if ($end === null) {
            return 'без срока';
        }
        if ($end <= $now) {
            return 'закончился ' . self::date($end, $now);
        }
        $days = (int)ceil(($end - $now) / 86400);
        return 'до ' . self::date($end, $now) . ', ' . self::plural($days, 'остался', 'осталось', 'осталось') . ' ' . $days . ' '
            . self::plural($days, 'день', 'дня', 'дней');
    }

    public static function plural(int $n, string $one, string $few, string $many): string
    {
        $n = abs($n) % 100;
        if ($n >= 11 && $n <= 19) {
            return $many;
        }
        $n %= 10;
        return $n === 1 ? $one : ($n >= 2 && $n <= 4 ? $few : $many);
    }

    /** @return array site id => name */
    public static function siteNames(): array
    {
        $rows = (new Query())->from('{{%cms_site}}')->select(['id', 'name'])->orderBy(['id' => SORT_ASC])->all();
        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['id']] = trim((string)$row['name']) !== '' ? (string)$row['name'] : 'Сайт №' . $row['id'];
        }
        return $result;
    }

    /** @return array user id => short name */
    public static function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $result = [];
        foreach (\skeeks\cms\models\CmsUser::find()->andWhere(['id' => $ids])->all() as $user) {
            $result[(int)$user->id] = (string)$user->shortDisplayName;
        }
        return $result;
    }

    private static function number(float $value, int $decimals): string
    {
        $text = number_format($value, $decimals, ',', ' ');
        if ($decimals > 0) {
            $text = rtrim(rtrim($text, '0'), ',');
        }
        return $text;
    }
}
