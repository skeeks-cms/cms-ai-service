<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\TooManyRequestsHttpException;

/**
 * Runs and the unit account (platform-plan crm/ai-units.md, sections 4.3–4.5, 5.2, 5.3, 6.1; step У2-3).
 *
 * Accounting is switched on by the project: params cmsAi.units.enabled. Off (the default) — everything works as before
 * the account existed: no account is looked up, nothing is refused by the balance, nothing is debited (units of runs
 * are still counted, RunUnits). On:
 *
 * - a run spends from the account chosen for the chat's project (cms_ai_project.account_id), else from the chat's own, else
 *   from the installation's — the one bound to the site (cms_ai_account_project). The chat gets the account when it is created
 *   or when its next run is accepted (the payer of a project is not remembered there), and anew after a move; a run copies
 *   the account it was accepted with (ChatApi::createRun). A run accepted with accounting
 *   on is debited when it closes even if accounting was switched off meanwhile; a run accepted with it off never is;
 * - before a new order (ChatApi::send, after the repeat check and UsageLimits) the order is accepted only if the
 *   service is active, its term is not over, the model has a rate, and the balance minus the estimate of every run of
 *   the account still working is above zero. The check runs under the account row lock inside the transaction that
 *   writes the run (READ COMMITTED, so it sees the runs other requests committed while it waited for the lock): two
 *   messages at once never both pass where the balance covers one. A confirmation of an action and the follow-up of a
 *   message added during a run continue an accepted order: never refused;
 * - ChatApi::finish debits the run's account in the transaction that closes it, after RunUnits::settle
 *   (`run:<run>`, UnitAccount::debit; locks: chat, then account).
 *
 *     'cmsAi' => ['units' => [
 *         'enabled' => true,
 *         'runEstimate' => 250000,              // estimate of one run in units, or by profile/engine: ['codex' => 300000]
 *     ]]
 */
final class UnitGate
{
    /** The estimate of one run when the project gives none (a guess until the measurements of У3). */
    public const RUN_ESTIMATE = 250000;

    public const REASONS = ['not_connected', 'suspended', 'expired', 'unpriced', 'exhausted', 'reserved'];

    public const MONTHS = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
    private const DEAL = '{{%cms_deal}}';

    public static function enabled(): bool
    {
        return !empty(Yii::$app->params['cmsAi']['units']['enabled']);
    }

    /** Units one run of the profile is expected to spend: by the profile, then the engine key, else RUN_ESTIMATE. */
    public static function estimate(string $engine): int
    {
        $value = Yii::$app->params['cmsAi']['units']['runEstimate'] ?? null;
        if (is_array($value)) {
            $found = null;
            foreach ([$engine, ModelCatalog::family($engine)] as $key) {
                if (isset($value[$key])) {
                    $found = $value[$key];
                    break;
                }
            }
            $value = $found;
        }
        return is_numeric($value) && (int)$value > 0 ? (int)$value : self::RUN_ESTIMATE;
    }

    /** The account of the installation: the one bound to the site; null when no service spends for it. */
    public static function projectAccount(int $siteId): ?int
    {
        $id = (new Query())->from(UnitAccount::PROJECT)->where(['site_id' => $siteId])->select('account_id')->scalar();
        return $id ? (int)$id : null;
    }

    /** The account chosen for a project of SkeekS AI itself, null — the installation pays. */
    public static function payer(int $project): ?int
    {
        $id = $project ? (new Query())->from(Projects::TABLE)->where(['id' => $project])->select('account_id')->scalar() : null;
        return $id ? (int)$id : null;
    }

    /**
     * What a chat remembers as its account: the installation's one it began with. The payer of its project is never written
     * there — it is asked anew for every run, so a change of the payer touches no chat.
     */
    public static function remembered(?int $account, int $project): ?int
    {
        return $account !== null && self::payer($project) === null ? $account : null;
    }

    /**
     * The account a new run of the chat spends from: the payer of its project, else the chat's own, else the
     * installation's. $project — the project of a chat not written yet; a chat brings its own.
     *
     * A client's chat is paid by the service it belongs to and by nothing else: no account of it — nobody pays (`not_connected`).
     */
    public static function accountFor(int $siteId, ?array $chat, ?int $project = null): ?int
    {
        $space = $chat !== null ? Space::of($chat) : Space::current();
        if ($space !== null) {
            $id = (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $space])->select('id')->scalar();
            return $id ? (int)$id : null;
        }
        $own = self::payer((int)($chat['ai_project_id'] ?? $project ?? 0));
        if ($own !== null) {
            return $own;
        }
        if ($chat !== null && !empty($chat['account_id'])) {
            return (int)$chat['account_id'];
        }
        return self::projectAccount($siteId);
    }

    /**
     * Before a new order: the account it will spend from, or null with accounting off. Refuses with 429 and the text
     * of the first reason (UnitGate::refusal). With $lock the account row is locked until the caller's transaction ends.
     */
    public static function accept(int $siteId, ?array $chat, string $engine, string $model, bool $lock, ?int $project = null): ?int
    {
        if (!self::enabled()) {
            return null;
        }
        $refusal = self::refusal($siteId, $chat, $engine, $model, $lock, null, $project);
        if ($refusal['text'] !== null) {
            throw new TooManyRequestsHttpException($refusal['text']);
        }
        return $refusal['account'];
    }

    /** For an order somebody else pays for: the model still must have a rate. */
    public static function ensurePriced(string $engine, string $model): void
    {
        if (RunUnits::rates(ModelCatalog::resolve($engine, $model)) === null) {
            throw new TooManyRequestsHttpException(self::text('unpriced', [], Space::isClient()));
        }
    }

    /**
     * Why a new order of the chat (null — a new chat of the project) with this engine and model would be refused:
     * [reason, text, account]; reason and text are null when it would be accepted (and always with accounting off).
     * The model is the one chosen in the chat; empty — the profile's default (ModelCatalog::resolve).
     */
    public static function refusal(int $siteId, ?array $chat, string $engine, string $model, bool $lock = false, ?int $now = null, ?int $project = null): array
    {
        $now ??= time();
        $result = ['reason' => null, 'text' => null, 'account' => null];
        if (!self::enabled()) {
            return $result;
        }
        $accountId = self::accountFor($siteId, $chat, $project);
        $account = $accountId === null ? null : self::row($accountId, $lock);
        $deal = $account ? (new Query())->from(self::DEAL)->where(['id' => $account['cms_deal_id']])->select(['is_active', 'end_at'])->one() : null;
        if (!$account || !$deal) {
            return self::refused('not_connected', null);
        }
        $result['account'] = (int)$account['id'];
        if (!(int)$deal['is_active']) {
            return self::refused('suspended', $result['account']);
        }
        if ($deal['end_at'] !== null && (int)$deal['end_at'] <= $now) {
            return self::refused('expired', $result['account'], ['end' => (int)$deal['end_at'], 'now' => $now]);
        }
        $resolved = ModelCatalog::resolve($engine, $model);
        if (RunUnits::rates($resolved) === null) {
            return self::refused('unpriced', $result['account']);
        }
        $balance = (int)$account['balance'];
        $active = self::activeEngines($result['account']);
        $reserved = 0;
        foreach ($active as $runEngine) {
            $reserved += self::estimate((string)$runEngine);
        }
        if ($balance <= 0) {
            return self::refused('exhausted', $result['account']);
        }
        if ($balance - $reserved <= 0) {
            return self::refused('reserved', $result['account'], ['active' => count($active)]);
        }
        return $result;
    }

    /** The state of the account for the window (next to limitNotice); null with accounting off. */
    public static function state(int $siteId, ?array $chat, string $engine, string $model, ?int $project = null): ?array
    {
        if (!self::enabled()) {
            return null;
        }
        $refusal = self::refusal($siteId, $chat, $engine, $model, false, null, $project);
        $state = ['connected' => $refusal['account'] !== null, 'balance' => null, 'granted' => null, 'spent' => null,
            'termEnd' => null, 'termEndText' => null, 'refusal' => $refusal['text'], 'reason' => $refusal['reason']];
        if ($refusal['account'] === null) {
            return $state;
        }
        return array_merge($state, self::summary($refusal['account']));
    }

    /** Balance, granted and spent in the current term, the term end of an account. */
    public static function summary(int $accountId): array
    {
        $account = UnitAccount::find($accountId);
        $end = UnitAccount::termEnd($account);
        $spent = (new Query())->from(UnitAccount::ENTRY)->where(['account_id' => $accountId, 'kind' => ['debit', 'refund']])
            ->andFilterWhere(['>=', 'created_at', $account['term_started_at']])->sum('amount');
        return ['balance' => (int)$account['balance'], 'granted' => (int)$account['granted'], 'spent' => -(int)$spent,
            'termEnd' => $end, 'termEndText' => $end === null ? null : self::date($end)];
    }

    /**
     * The debit of a closed run (ChatApi::finish, after RunUnits::settle, the chat locked by the caller): on the run's
     * account, nothing without one. A run whose account is gone is logged, never refused (the answer must be saved).
     */
    public static function debit(array $run, array $units): ?array
    {
        $accountId = (int)($run['account_id'] ?? 0);
        if ($accountId <= 0) {
            return null;
        }
        if (!(new Query())->from(UnitAccount::ACCOUNT)->where(['id' => $accountId])->exists()) {
            Yii::warning('SkeekS AI: run ' . $run['id'] . ' spends from account ' . $accountId . ' that does not exist; not debited.', self::class);
            return null;
        }
        $chat = (new Query())->from(ChatApi::CHAT)->where(['id' => $run['chat_id']])->select(['site_id', 'ai_project_id'])->one() ?: [];
        return UnitAccount::debit($accountId, $chat + $run + ['comment' => RunWork::get()->comment($run)], $units);
    }

    /** Engines of the runs of an account still working (the acceptance reserves an estimate for each). */
    private static function activeEngines(int $accountId): array
    {
        return (new Query())->from(ChatApi::RUN)->where(['account_id' => $accountId, 'status' => ChatApi::ACTIVE])->select('engine')->column();
    }

    private static function row(int $accountId, bool $lock): ?array
    {
        if ($lock) {
            return Yii::$app->db->createCommand('SELECT * FROM ' . UnitAccount::ACCOUNT . ' WHERE id = :id FOR UPDATE', [':id' => $accountId])->queryOne() ?: null;
        }
        return (new Query())->from(UnitAccount::ACCOUNT)->where(['id' => $accountId])->one() ?: null;
    }

    private static function refused(string $reason, ?int $account, array $facts = []): array
    {
        return ['reason' => $reason, 'text' => self::text($reason, $facts, Space::isClient()), 'account' => $account];
    }

    /** Texts of refusals (section 6.1; «suspended» is not in the project: the service is switched off by an employee). */
    public static function text(string $reason, array $facts = [], bool $client = false): string
    {
        if ($client) {
            return self::clientText($reason, $facts);
        }
        switch ($reason) {
            case 'not_connected':
                return 'Для этого проекта не подключена услуга SkeekS AI. Обратитесь к администратору.';
            case 'suspended':
                return 'Услуга SkeekS AI для этого проекта приостановлена. Обратитесь к администратору.';
            case 'expired':
                return 'Срок услуги SkeekS AI закончился ' . self::date((int)$facts['end'], $facts['now'] ?? null)
                    . ', неизрасходованные юниты сгорели. Чтобы продолжить, продлите услугу.';
            case 'unpriced':
                return 'Для этой модели не задан расход в юнитах. Выберите другую модель или обратитесь к администратору.';
            case 'exhausted':
                return 'Юниты услуги SkeekS AI закончились. Новые поручения не принимаются, уже начатые доработают. '
                    . 'Чтобы продолжить, пополните баланс услуги.';
            case 'reserved':
                return 'Остатка юнитов хватает только на поручения, которые уже выполняются (' . (int)$facts['active'] . '). '
                    . 'Дождитесь окончания одного из них или пополните баланс услуги.';
        }
        throw new \InvalidArgumentException("Unknown reason $reason.");
    }

    /** The same for a client: what has happened and what he can do himself. */
    private static function clientText(string $reason, array $facts): string
    {
        return match ($reason) {
            'not_connected' => 'Для этого профиля SkeekS AI ещё не подключён. Напишите нам, и мы подключим.',
            'suspended' => 'Услуга SkeekS AI приостановлена. Прежние чаты можно читать, новые поручения не принимаются. Напишите нам, чтобы возобновить её.',
            'expired' => 'Срок услуги SkeekS AI закончился ' . self::date((int)$facts['end'], $facts['now'] ?? null) . ', неизрасходованные юниты сгорели. '
                . (empty($facts['until']) ? 'Прежние чаты можно читать. Чтобы продолжить работу, выберите тариф.'
                    : 'Чаты и файлы храним до ' . self::date((int)$facts['until'], $facts['now'] ?? null) . ' включительно, потом удалим. Их можно открыть и скачать. Чтобы всё сохранить, выберите тариф.'),
            'unpriced' => 'Эта модель сейчас недоступна. Выберите другую.',
            'exhausted' => 'Юниты закончились. Новые поручения не принимаются, уже начатые доработают. Чтобы продолжить, выберите тариф.',
            'reserved' => 'Юнитов хватает только на поручения, которые уже выполняются (' . (int)$facts['active'] . '). Дождитесь их окончания или выберите тариф больше.',
        };
    }

    /** «20 декабря», with the year when it is not the current one: «20 декабря 2025» (days of the CRM, UnitAccount::dayZone). */
    public static function date(int $time, ?int $now = null): string
    {
        $now ??= time();
        $f = static fn(string $format, int $t) => UnitAccount::format($format, $t);
        return (int)$f('j', $time) . ' ' . self::MONTHS[(int)$f('n', $time)] . ($f('Y', $time) !== $f('Y', $now) ? ' ' . $f('Y', $time) : '');
    }
}
