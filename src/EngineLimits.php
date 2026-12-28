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
 *     limitReached: {resetsAt: unix|null, scope?: 'model'}   // the run was refused: the limit of its model only, without `scope` — of the connection
 *
 * Nothing of it is taken on trust (window()). The last state of a period is kept, an older report never replaces a newer one. A period whose
 * time has come is «обновился», not the former per cent. No report — no figures; nothing is guessed.
 *
 * Only a refusal closes (ban()), never 100 % in a report: the model of the run when the refusal is of it alone, otherwise the whole connection; other
 * connections go on. The model is the one chosen in the chat; without a choice — the one the engine has named (usage.model), and then chats
 * without a choice are closed with it, whatever the default one is called. Asked on the server when an order is taken (ensure) and before the first hand-over of a waiting one (RunJobHandler).
 * A run refused in the middle of its work keeps its draft and is counted as any other.
 *
 * It ends by the time the provider named (HOLD after the refusal when none can be believed); by a run that worked or a report newer than the
 * refusal, while no period is full; by an administrator (lift). A late refusal of a run begun before the administrator lifted it is not a
 * new one. The journal keeps refusals and who has lifted them.
 *
 * Why it is closed and the figures are for administrators only (text()).
 *
 *     'cmsAi' => ['engineLimits' => ['warnPercent' => 80]]   // 0 — no warning
 */
final class EngineLimits
{
    public const TABLE = '{{%cms_ai_engine_limit}}';
    public const LOG = '{{%cms_ai_engine_limit_log}}';
    public const KIND_LOW = 'cms-ai.engine.low';
    public const KIND_SPENT = 'cms-ai.engine.spent';
    public const WARN_PERCENT = 80;
    /** A refusal without a time: long enough not to knock at every message, short enough not to keep people out for nothing. */
    public const HOLD = 1800;

    private const ONE_TROUBLE = 18000;
    private const REFUSAL = 0;
    /** The default model of an engine that has not named it. */
    private const UNNAMED = '-';
    private const YEAR = 527040;
    /** The longest period of a subscription is a month: a later renewal is a mistake. */
    private const LONGEST = 32 * 86400;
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
                $db->transaction(static fn() => self::record((string)$run['engine'], $data['limits'] ?? null, $data['limitReached'] ?? null, self::withModel($run, $data),
                    empty($data['failed']) && empty($data['canceled']) && empty($data['expired'])));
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

    /** The run with the model its engine has named (usage.model). */
    private static function withModel(array $run, array $data): array
    {
        return ['used' => is_array($data['usage'] ?? null) ? $data['usage']['model'] ?? null : null] + $run;
    }

    /** $run — id, delivered_at, model and `used` (withModel) of the run that tells it; $worked — it has done its work. */
    public static function record(string $engine, $limits, $reached, array $run = [], bool $worked = false, ?int $now = null): void
    {
        $now ??= time();
        $known = AiAccess::engineKeys();
        $fresh = self::report($engine, $limits, $now, is_array($reached));
        if (!in_array($engine, $known, true)) {
            return;
        }
        $db = Yii::$app->db;
        $started = (int)($run['delivered_at'] ?? 0);
        $own = self::modelOf($run, $engine);
        $unchosen = (string)($run['model'] ?? '') === '';
        if (is_array($reached)) {
            if (self::late($engine, $started)) {
                return;
            }
            $model = self::ofModel($reached) ? $own : '';
            $former = self::row($engine, $model);
            $active = $former !== null && !self::over($former, $now);
            $resets = self::renewed($reached, $now);
            // A refusal that does not know the time does not take away the one known already.
            $resets ??= $active && $former['resets_at'] !== null ? (int)$former['resets_at'] : null;
            self::keep($engine, ['period' => self::REFUSAL, 'model' => $model, 'used_percent' => 100, 'resets_at' => $resets, 'received_at' => $now,
                'unchosen' => (int)($model !== '' && ($unchosen || ($active && $former['unchosen'])))], $now);
            $active || self::log($engine, $model, 'refused', $now, $run);
            return;
        }
        $rows = self::rows($engine);
        if (array_filter($rows, static fn(array $row): bool => (int)$row['period'] !== self::REFUSAL && (float)$row['used_percent'] >= 100 && !self::over($row, $now))) {
            return;
        }
        foreach ($rows as $row) {
            // What a run has done says something of its own model only, a report — of the connection.
            if ((int)$row['period'] !== self::REFUSAL || !in_array($row['model'], ['', $own], true)) {
                continue;
            }
            $after = (int)$row['received_at'];
            $newer = $row['model'] === '' && array_filter($fresh[$engine] ?? [], static fn(array $w): bool => $w['received_at'] > $after);
            // A run begun before the refusal proves less: it opens only what is closed by guess.
            if ($newer || ($worked && ($started > $after || $row['resets_at'] === null))) {
                $db->createCommand()->delete(self::TABLE, ['id' => $row['id']])->execute();
                self::over($row, $now) || self::log($engine, $row['model'], 'opened', $now, $run);
            }
        }
    }

    /**
     * Keeps the periods of a report and nothing else: closes nothing, opens nothing. A check without a run (EngineCheck) ends here.
     * Returns what was believed: [engine => [period => window]].
     */
    public static function report(string $engine, $limits, int $now, bool $quiet = false): array
    {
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
                self::keep($of, $window, $now, $quiet);
            }
            // A period the provider does not count any more and whose time is over would stand here for ever.
            foreach (self::rows($of) as $row) {
                if ((int)$row['period'] !== self::REFUSAL && !isset($windows[(int)$row['period']]) && self::over($row, $now)) {
                    Yii::$app->db->createCommand()->delete(self::TABLE, ['id' => $row['id']])->execute();
                }
            }
        }
        return $fresh;
    }

    /** The refusal of a run begun before an administrator lifted the last one: about the past. */
    private static function late(string $engine, int $started): bool
    {
        $lifted = (new Query())->from(self::LOG)->where(['engine' => $engine, 'event' => 'lifted'])->max('created_at');
        return $lifted !== null && $lifted !== false && $started <= (int)$lifted;
    }

    private static function ofModel(array $reached): bool
    {
        return ($reached['scope'] ?? null) === 'model';
    }

    /** The model of a run: chosen in the chat, named by the engine, the default one of the settings; UNNAMED — nobody has named it. */
    private static function modelOf(array $run, string $engine): string
    {
        $used = is_string($run['used'] ?? null) && preg_match('/^[\x21-\x7E]{1,100}$/D', trim($run['used'])) ? trim($run['used']) : '';
        return ModelCatalog::resolve($engine, (string)($run['model'] ?? '') ?: $used) ?: self::UNNAMED;
    }

    private static function modelTitle(string $model): string
    {
        return $model === self::UNNAMED ? 'по умолчанию' : ModelCatalog::title($model);
    }

    private static function row(string $engine, string $model): ?array
    {
        return (new Query())->from(self::TABLE)->where(['engine' => $engine, 'period' => self::REFUSAL, 'model' => $model])->one() ?: null;
    }

    private static function log(string $engine, string $model, string $event, int $now, array $run = [], ?int $user = null): void
    {
        Yii::$app->db->createCommand()->insert(self::LOG, ['engine' => $engine, 'model' => $model, 'event' => $event, 'user_id' => $user,
            'run_id' => isset($run['id']) ? (int)$run['id'] : null, 'created_at' => $now])->execute();
    }

    /** When a refused connection works again by the report; null — not said or not to be believed. */
    private static function renewed(array $reached, int $now): ?int
    {
        $resets = self::time($reached['resetsAt'] ?? null);
        return $resets !== null && $resets > $now && $resets <= $now + self::LONGEST ? $resets : null;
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

    /** Keeps a state unless a newer one is there, and tells the administrators once in a period; $quiet — a refusal comes with it and is told instead. */
    private static function keep(string $engine, array $window, int $now, bool $quiet = false): void
    {
        $db = Yii::$app->db;
        $window += ['model' => ''];
        $key = [':e' => $engine, ':p' => $window['period'], ':m' => $window['model']];
        $db->createCommand('INSERT IGNORE INTO ' . self::TABLE . ' (engine, period, model, used_percent, resets_at, received_at) VALUES (:e, :p, :m, 0, NULL, 0)', $key)->execute();
        $row = $db->createCommand('SELECT * FROM ' . self::TABLE . ' WHERE engine = :e AND period = :p AND model = :m FOR UPDATE', $key)->queryOne();
        if ((int)$row['received_at'] > $window['received_at']) {
            return;
        }
        $marks = self::samePeriod($row, $window) ? ['warned_at' => $row['warned_at'], 'spent_at' => $row['spent_at']] : ['warned_at' => null, 'spent_at' => null];
        $tell = null;
        if ($window['period'] === self::REFUSAL) {
            $tell = $marks['spent_at'] === null ? self::KIND_SPENT : null;
            $marks['spent_at'] ??= $now;
        } elseif (($window['resets_at'] === null || $window['resets_at'] > $now) && self::warnPercent() > 0 && $window['used_percent'] >= self::warnPercent() && $marks['warned_at'] === null) {
            $marks['warned_at'] = $now;
            $tell = $quiet ? null : self::KIND_LOW;
        }
        $db->createCommand()->update(self::TABLE, array_diff_key($window, ['period' => 1, 'model' => 1]) + $marks, ['id' => $row['id']])->execute();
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

    /** The largest share of a period of the connection spent now, per cent; 0 — nothing is known. */
    public static function spent(string $engine, ?int $now = null): float
    {
        $now ??= time();
        $shares = [0.0];
        foreach (self::rows($engine) as $row) {
            if ((int)$row['period'] !== self::REFUSAL && !self::over($row, $now)) {
                $shares[] = (float)$row['used_percent'];
            }
        }
        return max($shares);
    }

    /** What closes the connection for this model now: [until, model ('' — the whole connection)], null — nothing. */
    public static function ban(string $engine, string $model = '', ?int $now = null): ?array
    {
        $now ??= time();
        $which = ['or', ['model' => array_unique(['', ModelCatalog::resolve($engine, $model)])], $model === '' ? ['unchosen' => 1] : '0=1'];
        $result = null;
        foreach ((new Query())->from(self::TABLE)->where(['engine' => $engine, 'period' => self::REFUSAL])->andWhere($which)->orderBy('model')->all() as $row) {
            if ($result === null && !self::over($row, $now)) {
                $result = ['until' => $row['resets_at'] !== null ? (int)$row['resets_at'] : (int)$row['received_at'] + self::HOLD, 'model' => (string)$row['model']];
            }
        }
        return $result;
    }

    /** Refuses an order of the person signed in while its connection or model is closed; the text stays in the field of the window. */
    public static function ensure(string $engine, string $model): void
    {
        $ban = self::ban($engine, $model);
        if ($ban !== null) {
            throw new TooManyRequestsHttpException(self::text($engine, $ban, (int)Yii::$app->user->id, Space::isClient()));
        }
    }

    /** Why a run waiting in the queue is not handed over; null — it may be. */
    public static function refusal(array $run): ?string
    {
        $ban = self::ban((string)$run['engine'], (string)$run['model']);
        return $ban === null ? null : self::text((string)$run['engine'], $ban, (int)$run['created_by'], Space::of($run) !== null);
    }

    /** The words of a run the program refused: the executor names the reason, which is not for everybody. */
    public static function refused(array $run, array $data): string
    {
        $reached = $data['limitReached'];
        $engine = (string)$run['engine'];
        $client = Space::of($run) !== null;
        if (self::late($engine, (int)($run['delivered_at'] ?? 0))) {
            return 'Не получилось выполнить поручение. Отправьте его ещё раз.';
        }
        $now = time();
        $model = self::ofModel($reached) ? self::modelOf(self::withModel($run, $data), $engine) : '';
        $former = self::row($engine, $model);
        $until = self::renewed($reached, $now) ?? ($former !== null && $former['resets_at'] !== null && !self::over($former, $now) ? (int)$former['resets_at'] : $now + self::HOLD);
        return self::text($engine, ['until' => $until, 'model' => $model], (int)$run['created_by'], $client, $now);
    }

    /**
     * A client reads only that orders are not taken and when to come back; an employee — which engine or model and what he may take instead;
     * an administrator — the reason as well.
     */
    private static function text(string $engine, array $ban, int $user, bool $client, ?int $now = null): string
    {
        $when = self::when($ban['until'], $now ?? time());
        if ($client) {
            $other = array_filter(ClientModels::all(), static fn(array $m): bool => self::ban($m['engine'], $m['model']) === null && ($m['engine'] !== $engine
                || ($ban['model'] !== '' && ModelCatalog::resolve($engine, $m['model']) !== $ban['model'])));
            return $other ? 'Выбранная модель временно не принимает поручения. Попробуйте снова ' . $when . ' или выберите в новом чате другую.'
                : 'SkeekS AI временно не принимает поручения. Попробуйте снова ' . $when . '.';
        }
        $what = $ban['model'] !== '' ? 'Модель «' . self::modelTitle($ban['model']) . '»' : 'Движок «' . self::title($engine) . '»';
        $why = !Projects::isAdmin($user) ? $what . ' временно не принимает поручения.'
            : ($ban['model'] !== '' ? 'Лимит модели «' . self::modelTitle($ban['model']) . '» исчерпан.' : 'Лимит подключения «' . self::title($engine) . '» исчерпан.');
        $others = array_map(static fn(string $e): string => '«' . self::title($e) . '»', array_filter(AiAccess::engines($user), static fn(string $e): bool => $e !== $engine && self::ban($e) === null));
        return $why . ' Попробуйте снова ' . $when . ($ban['model'] !== '' && count(ModelCatalog::forEngine($engine)) > 1 ? ' или выберите другую модель'
            : ($others ? ' или начните новый чат с другим движком: ' . implode(', ', $others) : '')) . '.';
    }

    /**
     * For the window of the person signed in: [key => [text, left — seconds it is true for]]. The key: an engine, `engine|model` when only that
     * model is closed; for a client — the code of a model.
     */
    public static function forWindow(array $engines): array
    {
        $now = time();
        $user = (int)Yii::$app->user->id;
        $client = Space::isClient();
        $asked = [];
        foreach ($client ? ClientModels::all() : [] as $code => $m) {
            $asked[$code] = [$m['engine'], $m['model']];
        }
        foreach ($client ? [] : $engines as $engine) {
            foreach (array_merge([''], array_column(ModelCatalog::forEngine($engine), 'id')) as $id) {
                $asked[$engine . '|' . $id] = [$engine, $id];
            }
        }
        $result = [];
        foreach ($asked as $key => [$engine, $model]) {
            if (($ban = self::ban($engine, $model, $now)) !== null) {
                $result[$client || $ban['model'] !== '' ? $key : $engine] ??= ['text' => self::text($engine, $ban, $user, $client, $now), 'left' => $ban['until'] - $now];
            }
        }
        return $result;
    }

    /** The administrator knows better (another account, a paid extension): the connection takes orders again. False — nothing was closed. */
    public static function lift(string $engine, int $user): bool
    {
        return Yii::$app->db->transaction(static function () use ($engine, $user): bool {
            $now = time();
            $closed = array_filter(self::rows($engine), static fn(array $row): bool => (int)$row['period'] === self::REFUSAL && !self::over($row, $now));
            foreach ($closed as $row) {
                self::log($engine, $row['model'], 'lifted', $now, [], $user);
            }
            Yii::$app->db->createCommand()->delete(self::TABLE, ['engine' => $engine, 'period' => self::REFUSAL])->execute();
            return (bool)$closed;
        });
    }

    // ---------- for administrators ----------

    /**
     * Connections of the installation: [engine, title, spent — [[model (null — the whole connection), until]], lifted — [user, at] of the last time,
     * windows — [title, used (null — renewed, nothing newer yet), resetsAt, receivedAt]]. No windows — nothing has been reported.
     */
    public static function overview(?int $now = null): array
    {
        $now ??= time();
        $rows = self::rows();
        $result = [];
        foreach (AiAccess::engineKeys() as $engine) {
            $item = ['engine' => $engine, 'title' => self::title($engine), 'spent' => [], 'windows' => []];
            foreach ($rows as $row) {
                if ($row['engine'] !== $engine) {
                    continue;
                }
                if ((int)$row['period'] !== self::REFUSAL) {
                    $item['windows'][] = ['title' => self::periodTitle((int)$row['period']), 'used' => self::over($row, $now) ? null : (float)$row['used_percent'],
                        'resetsAt' => $row['resets_at'] === null ? null : (int)$row['resets_at'], 'receivedAt' => (int)$row['received_at']];
                } elseif (!self::over($row, $now)) {
                    $item['spent'][] = ['model' => $row['model'] === '' ? null : self::modelTitle($row['model']), 'until' => $row['resets_at'] !== null ? (int)$row['resets_at'] : (int)$row['received_at'] + self::HOLD];
                }
            }
            $last = (new Query())->from(self::LOG)->where(['engine' => $engine, 'event' => 'lifted'])->orderBy(['id' => SORT_DESC])->one();
            $item['lifted'] = $last ? ['user' => (int)$last['user_id'], 'at' => (int)$last['created_at']] : null;
            $result[] = $item;
        }
        return $result;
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
        $model = (string)($window['model'] ?? '');
        $of = $model !== '' ? 'модели «' . self::modelTitle($model) . '» (подключение «' . self::title($engine) . '»)' : 'подключения «' . self::title($engine) . '»';
        $name = $kind === self::KIND_SPENT
            ? 'SkeekS AI: лимит ' . $of . ' исчерпан.' . ($renewed ?: ' Когда обновится, неизвестно.') . ' Новые поручения ' . ($model !== '' ? 'на ней' : 'на нём') . ' сейчас не принимаются.'
            : 'SkeekS AI: лимит ' . $of . $period . ' израсходован на ' . str_replace('.', ',', (string)$window['used_percent']) . ' %.' . $renewed;
        try {
            $ids = array_values(array_filter(self::administrators(), static fn(int $id): bool => AiAccess::seesEngine($engine, $id)));
            $ids && Yii::$app->notifications->notify($ids, $kind, ['name' => $name, 'eventKey' => $kind . ':' . $engine . ':' . $window['period'] . ':' . ($model === '' ? '' : substr(sha1($model), 0, 8) . ':') . $now]);
        } catch (\Throwable $e) {
            // The figures are kept all the same.
            Yii::error($e, self::class);
        }
    }
}
