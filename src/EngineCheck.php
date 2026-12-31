<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;

/**
 * Fresh figures of the connections without a run: the gateway (GET /v1/limits) or legacy executor (POST /limits) is asked by the job cms-ai.limits every
 * quarter of an hour and by the button «Обновить». It asks the suppliers only what they offer for this and never a model.
 *
 * A check closes nothing and opens nothing: only a run does (EngineLimits). A failed one leaves the former figures with their time; `busy` —
 * runs take every place of the machine and the programs were not started — is no failure: Codex tells its figures with the end of a run.
 * Kept are a state, a reason of our own list, per cents and amounts of money; no words of a supplier, no key and no name of an account.
 *
 * What is our own — runs, tokens, the cost by the catalog — is told apart from what is left at the supplier (own(), money()).
 *
 *     'cmsAi' => ['engineLimits' => ['warnBalance' => ['USD' => 5, 'CNY' => 35]]]   // 0 — only when there is no money at all
 */
final class EngineCheck
{
    public const TABLE = '{{%cms_ai_engine_check}}';
    public const JOB_TYPE = 'cms-ai.limits';
    public const KIND_BALANCE = 'cms-ai.engine.balance';
    public const INTERVAL = 900;
    /** Figures are old when three checks in a row have brought nothing. */
    public const STALE = 3 * self::INTERVAL;
    /** The button asks not more often; the executor keeps the same time by itself. */
    public const AGAIN = 60;

    private const WARN_BALANCE = ['USD' => 5.0, 'CNY' => 35.0];
    /** The executor's whole check is not longer than 34 s (limits-check.mjs, TOTAL). */
    private const WAIT = 40;
    private const AHEAD = 300;
    private const OLDEST = 3600;
    /** `old` — an executor that does not know the question, `offline` — no answer of it, `absent` — it has no such connection. */
    private const REASONS = ['login', 'key', 'rate', 'network', 'timeout', 'answer', 'program', 'old', 'offline', 'absent'];

    public static function installed(): bool
    {
        static $is = null;
        return $is ??= Yii::$app->db->getTableSchema(self::TABLE) !== null;
    }

    /** Asks the executor and keeps what it tells: [engine => state or reason]. $fresh — a person has asked. */
    public static function run(bool $fresh = false, ?int $now = null): array
    {
        if (!self::installed() || !AiAccess::configured()) {
            return [];
        }
        if (self::viaGateway()) {
            $reports = Gateway::limits();
            return self::storeReports($reports, $now ?? time());
        }
        [$status, $all] = self::ask($fresh, Yii::$app->params['cmsAi']['engineLimits']['server'] ?? Servers::MAIN);
        $now ??= time();
        $known = $all !== null;
        // A connection of the same name is one account on every server. Another server is asked only for what the first one does not have.
        foreach (Servers::many() && $known ? array_diff(array_keys(Servers::all()), [Servers::MAIN]) : [] as $server) {
            if (array_filter(AiAccess::engineKeys(), static fn(string $engine): bool => !isset($all[$engine]) && Servers::has($server, $engine))) {
                $all += self::ask($fresh, $server)[1] ?? [];
            }
        }
        $result = [];
        foreach (AiAccess::engineKeys() as $engine) {
            $item = $known ? ($all[$engine] ?? ['status' => 'failed', 'reason' => 'absent', 'at' => $now]) : ['status' => 'failed', 'reason' => $status === 404 ? 'old' : 'offline', 'at' => $now];
            try {
                $result[$engine] = self::accept($engine, $item, $now);
            } catch (\Throwable $e) {
                Yii::error('SkeekS AI: the check of a connection was not kept: ' . $e->getMessage(), self::class);
                $result[$engine] = 'not kept';
            }
        }
        return $result;
    }

    /** @return array{0:int,1:?array} the status and the connections by engines, null — no answer that can be read */
    private static function ask(bool $fresh, string $server): array
    {
        [$status, $answer] = ExecutorClient::json('POST', '/limits', ['version' => 1, 'fresh' => $fresh], [], self::WAIT, $server);
        return [$status, $status === 200 && ($answer['version'] ?? null) === 1 && is_array($answer['connections'] ?? null) ? $answer['connections'] : null];
    }

    public static function viaGateway(): bool
    {
        return (Yii::$app->params['cmsAi']['engineLimits']['gateway'] ?? false) === true;
    }

    /** Profiles are explicitly mapped in CRM. An additional account must never change the engine-wide limits. */
    public static function storeReports(array $reports, int $now): array
    {
        $result = [];
        foreach (AiAccess::engineKeys() as $engine) {
            $items = [];
            foreach (Gateway::params()['connections'][$engine] ?? [] as $gateway => $accounts) {
                foreach ($accounts as $id => $title) {
                    $item = $reports[$gateway][$id] ?? ['status' => 'failed', 'reason' => isset($reports[$gateway]) ? 'absent' : 'offline', 'at' => $now];
                    $key = $gateway . '/' . $id;
                    $items[$key] = self::snapshot($item, $now);
                    if (in_array($engine, ['codex', 'antigravity'], true) && is_array($item['models'] ?? null) && count($item['models']) <= 256) {
                        $models = array_filter($item['models'], static fn($m) => is_string($m) && preg_match('/^[a-zA-Z0-9._:-]{1,80}$/D', $m));
                        if (count($models) === count($item['models'])) {
                            $items[$key]['models'] = array_values(array_unique($models));
                        }
                    }
                }
            }
            $main = Yii::$app->params['cmsAi']['engineLimits']['primary'][$engine] ?? (count($items) === 1 ? array_key_first($items) : null);
            $primary = $items[$main] ?? ['status' => 'failed', 'reason' => 'absent', 'at' => $now];
            try {
                $result[$engine] = self::accept($engine, $primary, $now, $items);
                foreach ($items as $name => $item) {
                    if ($name !== $main) {
                        $result[$engine . ':' . $name] = $item['reason'] ?? $item['status'];
                    }
                }
            } catch (\Throwable $e) {
                Yii::error('SkeekS AI: could not store connection limits for ' . $engine, self::class);
                $result[$engine] = 'not kept';
            }
        }
        return $result;
    }

    private static function snapshot($raw, int $now): array
    {
        $failed = ['status' => 'failed', 'reason' => 'answer', 'at' => $now];
        if (!is_array($raw) || !is_int($raw['at'] ?? null) || $raw['at'] <= $now - self::OLDEST || $raw['at'] > $now + self::AHEAD) {
            return $failed;
        }
        $item = ['at' => min($now, $raw['at']), 'status' => $raw['status'] ?? null, 'talk' => ($raw['talk'] ?? null) === true];
        if ($item['status'] === 'unsupported') {
            return $item;
        }
        if ($item['status'] === 'failed' && in_array($raw['reason'] ?? null, self::REASONS, true)) {
            return $item + ['reason' => $raw['reason']];
        }
        if ($item['status'] !== 'ok') {
            return $failed;
        }
        if ($balance = self::balance($raw['balance'] ?? null)) {
            $item['balance'] = ['available' => $balance['available'], 'amounts' => []];
            foreach ($balance['amounts'] as $currency => $total) {
                $item['balance']['amounts'][] = compact('currency', 'total');
            }
        }
        $windows = [];
        foreach (array_slice((array)($raw['windows'] ?? []), 0, 12) as $rawWindow) {
            if ($w = EngineLimits::window($rawWindow, $now)) {
                $windows[$w['period']] = ['window' => $w['period'], 'usedPercent' => round((float)$rawWindow['usedPercent'], 2), 'resetsAt' => $w['resets_at'], 'at' => $w['received_at']];
                if (($rawWindow['period'] ?? null) === 'month' && $w['period'] === 44640 && $w['resets_at'] !== null) {
                    $windows[$w['period']]['period'] = 'month';
                    $code = $rawWindow['codePercent'] ?? null;
                    if ((is_float($code) || is_int($code)) && $code >= 0 && $code <= $rawWindow['usedPercent']) {
                        $windows[$w['period']]['codePercent'] = round($code, 2);
                    }
                }
            }
        }
        ksort($windows);
        return $windows || isset($item['balance']) ? $item + ['windows' => array_values($windows)] : $failed;
    }

    /** One connection of the answer; an older one never replaces a newer one. */
    public static function accept(string $engine, $item, ?int $now = null, ?array $connections = null): string
    {
        $now ??= time();
        $at = is_array($item) && is_int($item['at'] ?? null) && $item['at'] > $now - self::OLDEST && $item['at'] <= $now + self::AHEAD ? min($item['at'], $now) : null;
        $status = is_array($item) ? $item['status'] ?? null : null;
        $balance = $status === 'ok' && isset($item['balance']) ? self::balance($item['balance']) : null;
        $windows = in_array($status, ['ok', 'busy'], true) && is_array($item['windows'] ?? null) ? $item['windows'] : [];
        if ($at === null || !in_array($status, ['ok', 'unsupported', 'failed', 'busy'], true) || ($status === 'ok' && $balance === null && !$windows)) {
            [$balance, $windows] = [null, []];
            [$status, $item, $at] = ['failed', ['reason' => 'answer'] + (is_array($item) ? array_intersect_key($item, ['talk' => 1]) : []), $at ?? $now];
        }
        $reason = $status !== 'failed' ? null : (in_array($item['reason'] ?? null, self::REASONS, true) ? $item['reason'] : 'answer');
        $tell = Yii::$app->db->transaction(static function () use ($engine, $status, $reason, $item, $balance, $windows, $at, $now, $connections): ?array {
            $db = Yii::$app->db;
            $db->createCommand('INSERT IGNORE INTO ' . self::TABLE . " (engine, status, checked_at) VALUES (:e, 'failed', 0)", [':e' => $engine])->execute();
            $row = $db->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE engine = :e FOR UPDATE', [':e' => $engine])->queryOne();
            if ($connections !== null && array_key_exists('connections', $row)) {
                $previous = json_decode((string)$row['connections'], true) ?: [];
                foreach ($connections as $key => $snapshot) {
                    $old = $previous[$key] ?? [];
                    // The catalog and the usage windows may fail independently.
                    if (isset($old['models']) && !isset($snapshot['models'])) {
                        $connections[$key]['models'] = $old['models'];
                    }
                    if (($old['at'] ?? 0) > $snapshot['at']) {
                        $connections[$key] = $old;
                    } elseif ($snapshot['status'] === 'failed') {
                        $connections[$key] += array_intersect_key($old, ['balance' => true, 'balanceAt' => true, 'windows' => true]);
                    } elseif (isset($snapshot['balance'])) {
                        $connections[$key]['balanceAt'] = $snapshot['at'];
                    }
                }
                $db->createCommand()->update(self::TABLE, ['connections' => json_encode($connections, JSON_THROW_ON_ERROR)], ['engine' => $engine])->execute();
            }
            if ((int)$row['checked_at'] > $at) {
                return null;
            }
            $set = ['status' => $status, 'reason' => $reason, 'checked_at' => $at];
            // Who does not answer says nothing of whose account it is.
            in_array($reason, ['old', 'offline', 'absent'], true) || $set['is_talk'] = (int)(($item['talk'] ?? null) === true);
            $level = 0;
            if ($balance !== null) {
                $level = self::level($balance);
                // Told once until there is enough again: the money that comes and goes about nothing is one trouble.
                $set += ['balance' => json_encode($balance, JSON_THROW_ON_ERROR), 'balance_at' => $at, 'told_level' => $level === 0 ? 0 : max($level, (int)$row['told_level'])];
            } elseif (in_array($status, ['ok', 'unsupported'], true)) {
                $set += ['balance' => null, 'balance_at' => null, 'told_level' => 0];
            }
            $db->createCommand()->update(self::TABLE, $set, ['engine' => $engine])->execute();
            $windows && EngineLimits::report($engine, $windows, $now);
            return $balance !== null && $level > (int)$row['told_level'] ? [$level, $balance] : null;
        });
        $tell !== null && self::tell($engine, $tell[0], $tell[1], $now);
        return $reason ?? $status;
    }

    /** ['available' => bool, 'amounts' => ['USD' => '12.34']] or null — not to be believed. */
    public static function balance($raw): ?array
    {
        if (!is_array($raw) || !is_bool($raw['available'] ?? null) || !is_array($raw['amounts'] ?? null) || !$raw['amounts'] || count($raw['amounts']) > 5) {
            return null;
        }
        $amounts = [];
        foreach ($raw['amounts'] as $one) {
            if (!is_array($one) || !is_string($one['currency'] ?? null) || !preg_match('/^[A-Z]{3}$/D', $one['currency']) || !is_string($one['total'] ?? null) || !preg_match('/^-?\d{1,12}(\.\d{1,8})?$/D', $one['total'])) {
                return null;
            }
            $amounts[$one['currency']] = $one['total'];
        }
        return ['available' => $raw['available'], 'amounts' => $amounts];
    }

    private static function thresholds(): array
    {
        $set = ((array)(Yii::$app->params['cmsAi']['engineLimits'] ?? []))['warnBalance'] ?? [];
        return array_map('floatval', array_filter((is_array($set) ? $set : []) + self::WARN_BALANCE, 'is_numeric'));
    }

    /** 0 — enough or nothing to compare with, 1 — little, 2 — the supplier does not take requests for want of money. */
    public static function level(array $balance): int
    {
        if (!$balance['available']) {
            return 2;
        }
        $limits = self::thresholds();
        $low = false;
        foreach ($balance['amounts'] as $currency => $amount) {
            if ((float)$amount <= 0) {
                continue;
            }
            if (($limits[$currency] ?? 0.0) <= 0 || (float)$amount >= $limits[$currency]) {
                return 0;
            }
            $low = true;
        }
        // Nothing on any of them, and requests are still taken: the last cents.
        return $low || array_intersect_key($balance['amounts'], array_filter($limits)) ? 1 : 0;
    }

    private static function tell(string $engine, int $level, array $balance, int $now): void
    {
        if (!Yii::$app->has('notifications')) {
            return;
        }
        $title = EngineLimits::title($engine);
        $name = $level === 2 ? 'SkeekS AI: на счёте подключения «' . $title . '» нет денег (' . self::amounts($balance) . '), поставщик не принимает обращения. Пополните счёт.'
            : 'SkeekS AI: на счёте подключения «' . $title . '» осталось ' . self::amounts($balance) . '. Пополните счёт.';
        try {
            $ids = array_values(array_filter(EngineLimits::administrators(), static fn(int $id): bool => AiAccess::seesEngine($engine, $id)));
            $ids && Yii::$app->notifications->notify($ids, self::KIND_BALANCE, ['name' => $name, 'eventKey' => self::KIND_BALANCE . ':' . $engine . ':' . $level . ':' . $now]);
        } catch (\Throwable $e) {
            Yii::error($e, self::class);
        }
    }

    /** «12,34 $», «0,00 ¥ и 3,10 $». */
    public static function amounts(array $balance): string
    {
        return implode(' и ', array_map([self::class, 'amount'], array_keys($balance['amounts']), $balance['amounts']));
    }

    public static function amount(string $currency, $amount): string
    {
        $value = (float)$amount;
        // A cent and more — two digits; less — as many as show that there is something.
        $digits = $value != 0 && abs($value) < 0.01 ? 4 : 2;
        return str_replace('-', '−', number_format($value, $digits, ',', "\u{a0}")) . "\u{a0}" . (['USD' => '$', 'CNY' => '¥'][$currency] ?? $currency);
    }

    // ---------- for the block ----------

    /** Rows of the last checks by connections; [] — before the migration. */
    public static function states(): array
    {
        $result = [];
        foreach (self::installed() ? (new Query())->from(self::TABLE)->all() : [] as $row) {
            $balance = $row['balance'] === null ? null : json_decode((string)$row['balance'], true);
            $result[$row['engine']] = ['connections' => json_decode((string)($row['connections'] ?? ''), true) ?: [], 'status' => $row['status'], 'reason' => $row['reason'], 'checkedAt' => (int)$row['checked_at'], 'talk' => (bool)$row['is_talk'],
                'balance' => $balance, 'balanceAt' => $row['balance_at'] === null ? null : (int)$row['balance_at'], 'level' => $balance === null ? 0 : self::level($balance)];
        }
        return $result;
    }

    /** Seconds the button still waits for, 0 — it may ask. */
    public static function wait(?int $now = null): int
    {
        $last = self::installed() ? (int)(new Query())->from(self::TABLE)->where(['engine' => AiAccess::engineKeys()])->max('checked_at') : 0;
        return max(0, $last + self::AGAIN - ($now ?? time()));
    }

    /**
     * Our own work on every connection: [engine => [periods => [[title, runs, tokens]], last (the last run), refused (the last refusal for a limit)]].
     * Runs handed over to the executor and closed; tokens — all of them, the part read from the cache too.
     */
    public static function own(?int $now = null): array
    {
        $now ??= time();
        $since = ['5 часов' => $now - 18000, 'Сутки' => $now - 86400, 'Неделя' => $now - 604800];
        $select = ['engine'];
        foreach (array_values($since) as $i => $from) {
            $select["runs$i"] = "SUM([[finished_at]] >= $from)";
            $select["tokens$i"] = "SUM(IF([[finished_at]] >= $from, [[tokens_input]] + [[tokens_output]], 0))";
        }
        $engines = AiAccess::engineKeys();
        $rows = (new Query())->from(ChatApi::RUN)->select($select)->where(['engine' => $engines, 'kind' => null])->andWhere(['>=', 'finished_at', min($since)])->andWhere(['not', ['delivered_at' => null]])->groupBy('engine')->indexBy('engine')->all();
        $last = (new Query())->from(ChatApi::RUN)->select(['engine', 'at' => 'MAX([[finished_at]])'])->where(['engine' => $engines, 'kind' => null])->andWhere(['not', ['delivered_at' => null]])->groupBy('engine')->indexBy('engine')->all();
        $refused = (new Query())->from(EngineLimits::LOG)->select(['engine', 'at' => 'MAX([[created_at]])'])->where(['engine' => $engines, 'event' => 'refused'])->groupBy('engine')->indexBy('engine')->all();
        $result = [];
        foreach ($engines as $engine) {
            $periods = [];
            foreach (array_keys($since) as $i => $title) {
                $periods[] = ['title' => $title, 'runs' => (int)($rows[$engine]["runs$i"] ?? 0), 'tokens' => (int)($rows[$engine]["tokens$i"] ?? 0)];
            }
            $result[$engine] = ['periods' => $periods, 'last' => isset($last[$engine]['at']) ? (int)$last[$engine]['at'] : null, 'refused' => isset($refused[$engine]['at']) ? (int)$refused[$engine]['at'] : null];
        }
        return $result;
    }

    /**
     * What we have spent on a connection paid in advance, dollars by the prices of the catalog: [[title, total, talks (null — not of this account), unpriced runs]] for
     * today and this month, days of the CRM. Ours, not the supplier's bill.
     */
    public static function money(string $engine, bool $talk, ?int $now = null): array
    {
        $now ??= time();
        $result = [];
        foreach (['Сегодня' => UnitAccount::format('Y-m-d', $now), 'С начала месяца' => UnitAccount::format('Y-m-01', $now)] as $title => $day) {
            $runs = (new Query())->from(ChatApi::RUN)->select(['usd' => 'SUM([[cost_usd]])', 'unpriced' => 'SUM([[cost_usd]] IS NULL AND [[tokens_input]] + [[tokens_output]] > 0)'])
                ->where(['engine' => $engine, 'kind' => null])->andWhere(['>=', 'finished_at', (int)UnitAccount::parseDay($day)])->one();
            $talks = $talk ? Extension::first('spent', $day) : null;
            $result[] = ['title' => $title, 'total' => (float)$runs['usd'] + (float)$talks, 'talks' => $talks, 'unpriced' => (int)$runs['unpriced']];
        }
        return $result;
    }
}
