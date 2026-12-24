<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsUser;
use skeeks\cms\rbac\CmsManager;
use Yii;
use yii\db\Connection;
use yii\db\Query;
use yii\web\TooManyRequestsHttpException;

/**
 * Limits of the engines' connections (platform-plan crm/ai-client.md, «Остаток лимита подписок в CRM»). While engines work on subscriptions the
 * provider counts a common limit for employees, clients and pictures; it has nothing to do with units: units may be left and the chat silent.
 *
 * The executor tells what the programs themselves recorded, with the end of a run (agentFinish):
 *
 *     limits: [{window: minutes, usedPercent: 0–100, resetsAt: unix|null, at: unix, engine?: another connection of this installation}]
 *     limitReached: {resetsAt: unix|null}   // the run was refused because the limit is spent
 *
 * Nothing of it is taken on trust (window()). The last state of a period is kept, an older report never replaces a newer one. A period whose
 * time has come is «обновился», not the former per cent. No report — no figures; nothing is guessed.
 *
 * Only a refusal closes the connection (spent()): 100 % in a report may still be served. While it is in force new orders are refused before
 * they are sent, as with the other limits, and orders waiting in the queue are closed with the same words, so nothing knocks at the executor in vain.
 * It ends by the time the provider named, HOLD seconds after a refusal without one, with the first run that worked after it, with a newer
 * report below 100 %, or by an administrator (forget()): a new account has a limit of its own.
 *
 *     'cmsAi' => ['engineLimits' => ['warnPercent' => 80]]   // 0 — no warning
 */
final class EngineLimits
{
    public const TABLE = '{{%cms_ai_engine_limit}}';
    public const KIND_LOW = 'cms-ai.engine.low';
    public const KIND_SPENT = 'cms-ai.engine.spent';
    public const WARN_PERCENT = 80;
    /** A refusal without a time: long enough not to knock at every message, short enough not to keep people out for nothing. */
    public const HOLD = 1800;

    private const ONE_TROUBLE = 18000;
    private const REFUSAL = 0;
    private const YEAR = 527040;
    private const MAX_WINDOWS = 12;
    /** A report about the past (a session journal) and clocks that differ. */
    private const OLDEST = 172800;
    private const AHEAD = 300;

    public static function warnPercent(): float
    {
        $value = ((array)(Yii::$app->params['cmsAi']['engineLimits'] ?? []))['warnPercent'] ?? null;
        return is_numeric($value) && (float)$value >= 0 && (float)$value <= 100 ? (float)$value : (float)self::WARN_PERCENT;
    }

    // ---------- what the executor tells ----------

    /** From agentFinish of the run. Never in the way of its answer: whatever happens here, the run is closed. */
    public static function accept(array $run, array $data): void
    {
        if (empty($data['limits']) && empty($data['limitReached']) && !empty($data['failed'])) {
            return;
        }
        $db = Yii::$app->db;
        $keep = static function () use ($db, $run, $data) {
            try {
                $db->transaction(static fn() => self::record((string)$run['engine'], $data['limits'] ?? null, $data['limitReached'] ?? null,
                    empty($data['failed']) && empty($data['canceled']) && empty($data['expired']) ? (int)($run['delivered_at'] ?? 0) : null));
            } catch (\Throwable $e) {
                Yii::error('SkeekS AI: limits of run ' . $run['id'] . ' were not kept: ' . $e->getMessage(), self::class);
            }
        };
        if ($db->getTransaction() === null) {
            $keep();
            return;
        }
        // After the commit: a deadlock here would take the answer of the run with it. A rollback keeps nothing — the executor repeats.
        $after = static function ($event) use ($db, &$after, $keep) {
            $db->off(Connection::EVENT_COMMIT_TRANSACTION, $after);
            $db->off(Connection::EVENT_ROLLBACK_TRANSACTION, $after);
            $event->name === Connection::EVENT_COMMIT_TRANSACTION && $keep();
        };
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, $after);
        $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, $after);
    }

    /** $worked — when the run that has worked was handed over, null — it did not. */
    public static function record(string $engine, $limits, $reached, ?int $worked = null, ?int $now = null): void
    {
        $now ??= time();
        $known = AiAccess::engineKeys();
        $fresh = [];
        foreach (is_array($limits) ? array_slice(array_values($limits), 0, self::MAX_WINDOWS) : [] as $raw) {
            $window = self::window($raw, $now);
            $of = is_array($raw) && isset($raw['engine']) ? $raw['engine'] : $engine;
            if ($window === null || !is_string($of) || !in_array($of, $known, true)) {
                Yii::warning('SkeekS AI: a limit reported by the executor is not usable and was left out.', self::class);
                continue;
            }
            // One period twice in a report: the later one.
            if (!isset($fresh[$of][$window['period']]) || $fresh[$of][$window['period']]['received_at'] <= $window['received_at']) {
                $fresh[$of][$window['period']] = $window;
            }
        }
        ksort($fresh);
        foreach ($fresh as $of => $windows) {
            ksort($windows);
            foreach ($windows as $window) {
                self::keep($of, $window, $now);
            }
            // A period the provider does not count any more and whose time is over would stand here for ever.
            foreach (self::rows($of) as $row) {
                if ((int)$row['period'] !== self::REFUSAL && !isset($windows[(int)$row['period']]) && self::over($row, $now)) {
                    Yii::$app->db->createCommand()->delete(self::TABLE, ['id' => $row['id']])->execute();
                }
            }
        }
        if (!in_array($engine, $known, true)) {
            return;
        }
        if (is_array($reached)) {
            self::keep($engine, ['period' => self::REFUSAL, 'used_percent' => 100, 'resets_at' => self::renewed($reached, $now), 'received_at' => $now], $now);
            return;
        }
        foreach (self::rows($engine) as $row) {
            if ((int)$row['period'] !== self::REFUSAL) {
                continue;
            }
            $after = (int)$row['received_at'];
            $newer = array_filter($fresh[$engine] ?? [], static fn(array $w): bool => $w['received_at'] > $after);
            if (($worked !== null && $worked > $after) || ($newer && !array_filter($newer, static fn(array $w): bool => $w['used_percent'] >= 100))) {
                self::forget($engine);
            }
        }
    }

    /** When a refused connection works again by the report; null — not said or not to be believed. */
    private static function renewed(array $reached, int $now): ?int
    {
        $resets = self::time($reached['resetsAt'] ?? null);
        return $resets !== null && $resets > $now && $resets <= $now + self::YEAR * 60 ? $resets : null;
    }

    /** The same for people: HOLD seconds when it is not known. */
    public static function until(array $reached, ?int $now = null): int
    {
        $now ??= time();
        return self::renewed($reached, $now) ?? $now + self::HOLD;
    }

    /** One window as it is kept, null — not to be believed. */
    private static function window($raw, int $now): ?array
    {
        if (!is_array($raw) || !is_int($raw['window'] ?? null) || $raw['window'] < 1 || $raw['window'] > self::YEAR) {
            return null;
        }
        $used = $raw['usedPercent'] ?? null;
        if ((!is_int($used) && !is_float($used)) || !($used >= 0 && $used <= 100)) {
            return null;
        }
        $at = self::time($raw['at'] ?? null);
        if ($at === null || $at < $now - self::OLDEST || $at > $now + self::AHEAD) {
            return null;
        }
        $resets = self::time($raw['resetsAt'] ?? null);
        // The end of a period lies within it; anything else is not known.
        if ($resets !== null && ($resets < $at - self::AHEAD || $resets > $at + $raw['window'] * 60 + 3600)) {
            $resets = null;
        }
        return ['period' => $raw['window'], 'used_percent' => round((float)$used, 1), 'resets_at' => $resets, 'received_at' => min($at, $now)];
    }

    private static function time($value): ?int
    {
        return is_int($value) && $value > 1000000000 && $value < 100000000000 ? $value : null;
    }

    /** Keeps a state unless a newer one is there, and tells the administrators once in a period. */
    private static function keep(string $engine, array $window, int $now): void
    {
        $db = Yii::$app->db;
        $db->createCommand('INSERT IGNORE INTO ' . self::TABLE . ' (engine, period, used_percent, resets_at, received_at) VALUES (:e, :p, 0, NULL, 0)', [':e' => $engine, ':p' => $window['period']])->execute();
        $row = $db->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE engine = :e AND period = :p FOR UPDATE', [':e' => $engine, ':p' => $window['period']])->queryOne();
        if ((int)$row['received_at'] > $window['received_at']) {
            return;
        }
        $marks = self::samePeriod($row, $window) ? ['warned_at' => $row['warned_at'], 'spent_at' => $row['spent_at']] : ['warned_at' => null, 'spent_at' => null];
        $active = $window['resets_at'] === null || $window['resets_at'] > $now;
        $spent = $window['used_percent'] >= 100;
        $tell = null;
        if ($active && $spent && $marks['spent_at'] === null) {
            // The full period and the refusal are one event for people.
            $told = array_filter(self::rows($engine), static fn(array $r): bool => $r['spent_at'] !== null && (int)$r['id'] !== (int)$row['id'] && !self::over($r, $now));
            $marks['spent_at'] = $now;
            $tell = $told ? null : self::KIND_SPENT;
        } elseif ($active && !$spent && self::warnPercent() > 0 && $window['used_percent'] >= self::warnPercent() && $marks['warned_at'] === null) {
            $marks['warned_at'] = $now;
            $tell = self::KIND_LOW;
        }
        $db->createCommand()->update(self::TABLE, array_diff_key($window, ['period' => 1]) + $marks, ['id' => $row['id']])->execute();
        $tell !== null && self::tell($tell, $engine, $window, $now);
    }

    /** Is the new state of the period the former one still belongs to: its end moves by seconds, a new one is about a period later. */
    private static function samePeriod(array $row, array $window): bool
    {
        if ((int)$row['received_at'] === 0) {
            return true;
        }
        if ((int)$window['period'] === self::REFUSAL) {
            // Refused every half an hour without a time: one trouble, told once.
            return $row['resets_at'] === null ? $window['received_at'] - (int)$row['received_at'] < self::ONE_TROUBLE : !self::over($row, $window['received_at']);
        }
        if ($row['resets_at'] !== null && $window['resets_at'] !== null) {
            return abs($window['resets_at'] - (int)$row['resets_at']) < $window['period'] * 30;
        }
        return !self::over($row, $window['received_at']) && $window['used_percent'] + 20 >= (float)$row['used_percent'];
    }

    /** The time of the period has come; without a known time — a whole period since the report. */
    private static function over(array $row, int $now): bool
    {
        return $now >= ($row['resets_at'] !== null ? (int)$row['resets_at']
            : (int)$row['received_at'] + ((int)$row['period'] === self::REFUSAL ? self::HOLD : (int)$row['period'] * 60));
    }

    private static function rows(?string $engine = null): array
    {
        return (new Query())->from(self::TABLE)->filterWhere(['engine' => $engine])->orderBy(['engine' => SORT_ASC, 'period' => SORT_ASC])->all();
    }

    // ---------- a spent limit ----------

    /** Until when the connection is closed by a refusal, null — it is not. */
    public static function spent(string $engine, ?int $now = null): ?int
    {
        $row = (new Query())->from(self::TABLE)->where(['engine' => $engine, 'period' => self::REFUSAL])->one();
        return $row && !self::over($row, $now ?? time()) ? ($row['resets_at'] !== null ? (int)$row['resets_at'] : (int)$row['received_at'] + self::HOLD) : null;
    }

    /** Refuses an order while the connection is closed; the text stays in the field of the window. */
    public static function ensure(string $engine): void
    {
        if (($text = self::refusal($engine, Space::isClient())) !== null) {
            throw new TooManyRequestsHttpException($text);
        }
    }

    public static function refusal(string $engine, bool $client, ?int $now = null): ?string
    {
        $now ??= time();
        $until = self::spent($engine, $now);
        return $until === null ? null : self::text($engine, $until, $client, $now);
    }

    /** A client reads of the assistant only: no supplier, no connection. */
    public static function text(string $engine, int $until, bool $client, ?int $now = null): string
    {
        $when = self::when($until, $now ?? time());
        return $client ? 'Помощник временно недоступен: его лимит на это время исчерпан, ваши юниты тут ни при чём. Попробуйте снова ' . $when . '.'
            : 'Лимит подключения «' . self::title($engine) . '» исчерпан. Попробуйте снова ' . $when . (count(AiAccess::engineKeys()) > 1 ? ' или выберите в новом чате другой движок.' : '.');
    }

    /** For the window: [key => [text, left — seconds it is true for]]. $engines — [key of the window => engine]. */
    public static function forWindow(array $engines, bool $client): array
    {
        $now = time();
        $result = [];
        foreach ($engines as $key => $engine) {
            if (($until = self::spent($engine, $now)) !== null) {
                $result[$key] = ['text' => self::text($engine, $until, $client, $now), 'left' => $until - $now];
            }
        }
        return $result;
    }

    /** The administrator knows better (another account, a paid extension): the refusal is forgotten, the next order tries. */
    public static function forget(string $engine): void
    {
        Yii::$app->db->createCommand()->delete(self::TABLE, ['engine' => $engine, 'period' => self::REFUSAL])->execute();
    }

    // ---------- for administrators ----------

    /**
     * Connections of the installation: [engine, title, spent — until when, windows — [title, used (null — renewed, nothing newer yet), resetsAt, receivedAt]].
     * No windows — nothing has been reported.
     */
    public static function overview(?int $now = null): array
    {
        $now ??= time();
        $rows = self::rows();
        return array_map(static fn(string $engine): array => ['engine' => $engine, 'title' => self::title($engine), 'spent' => self::spent($engine, $now),
            'windows' => array_values(array_map(static fn(array $row): array => ['title' => self::periodTitle((int)$row['period']), 'used' => self::over($row, $now) ? null : (float)$row['used_percent'],
                'resetsAt' => $row['resets_at'] === null ? null : (int)$row['resets_at'], 'receivedAt' => (int)$row['received_at']],
                array_filter($rows, static fn(array $row): bool => $row['engine'] === $engine && (int)$row['period'] !== self::REFUSAL)))], AiAccess::engineKeys());
    }

    public static function title(string $engine): string
    {
        return ModelCatalog::engineTitles([$engine])[$engine] ?? ['codex' => 'Codex', 'claude' => 'Claude', 'opencode' => 'OpenCode'][$engine] ?? $engine;
    }

    /** «5 часов», «неделя», «30 дней». */
    public static function periodTitle(int $minutes): string
    {
        if ($minutes === 10080) {
            return 'Неделя';
        }
        foreach ([[1440, 'день', 'дня', 'дней'], [60, 'час', 'часа', 'часов'], [1, 'минута', 'минуты', 'минут']] as [$size, $one, $few, $many]) {
            if ($minutes % $size === 0) {
                return $minutes / $size . ' ' . UnitCrm::plural((int)($minutes / $size), $one, $few, $many);
            }
        }
        return $minutes . ' мин';
    }

    /** «после 18:40», «после 25 декабря, 03:10» in the time of the CRM, rounded up to a minute. */
    public static function when(int $time, ?int $now = null): string
    {
        $time = (int)ceil($time / 60) * 60;
        $now ??= time();
        return 'после ' . (UnitAccount::format('Y-m-d', $time) === UnitAccount::format('Y-m-d', $now) ? '' : UnitGate::date($time, $now) . ', ') . UnitAccount::format('H:i', $time)
            . (UnitAccount::dayZone()->getName() === 'Europe/Moscow' ? ' по московскому времени' : '');
    }

    /** Active people with the right of an administrator, whatever role gives it (the owner is `root`, not `admin`). */
    public static function administrators(): array
    {
        $auth = Yii::$app->authManager;
        $ids = CmsUser::find()->andWhere(['is_active' => 1, 'id' => (new Query())->from('{{%auth_assignment}}')->where(['<>', 'item_name', CmsManager::ROLE_USER])->select('cms_user_id')])->select('id')->column();
        return array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => $auth->checkAccess($id, CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)));
    }

    private static function tell(string $kind, string $engine, array $window, int $now): void
    {
        if (!Yii::$app->has('notifications')) {
            return;
        }
        $period = $window['period'] === self::REFUSAL ? '' : ' (' . mb_strtolower(self::periodTitle($window['period'])) . ')';
        $renewed = $window['resets_at'] === null ? '' : ' Обновится ' . self::when($window['resets_at'], $now) . '.';
        $name = $kind === self::KIND_SPENT
            ? 'SkeekS AI: лимит подключения «' . self::title($engine) . '»' . $period . ' исчерпан.' . $renewed . ' Поручения на нём сейчас не выполняются.'
            : 'SkeekS AI: лимит подключения «' . self::title($engine) . '»' . $period . ' израсходован на ' . str_replace('.', ',', (string)$window['used_percent']) . ' %.' . $renewed;
        try {
            $ids = self::administrators();
            $ids && Yii::$app->notifications->notify($ids, $kind, ['name' => $name, 'eventKey' => $kind . ':' . $engine . ':' . $window['period'] . ':' . $now]);
        } catch (\Throwable $e) {
            // The figures are kept all the same.
            Yii::error($e, self::class);
        }
    }
}
