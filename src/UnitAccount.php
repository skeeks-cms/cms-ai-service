<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\base\InvalidArgumentException;
use yii\base\UserException;
use yii\db\Query;

/**
 * The unit account of a CRM service and its journal (platform-plan crm/ai-units.md, section 4; step У2-2).
 *
 * One service (cms_deal) — one account (cms_ai_account). The balance is a package for the term of the service, not
 * money: a grant by a tariff sets the end of the service (cms_deal.end_at, the only term end), what is left when the
 * term ends burns as its own journal entry; the balance may go below zero (a run already started is never cut off), the
 * debt stays and the next grant pays it off.
 *
 * Every change of a balance is one call of this class:
 *
 * - the account row is locked (SELECT … FOR UPDATE) for the whole operation; the order of locks is one for all code:
 *   the chat first (ChatApi::lock, when the caller holds it), then the account, then the service row (a grant only);
 * - the journal (cms_ai_unit_entry) is only appended: the entry keeps `balance_after`, the account gets the same balance
 *   in the same transaction, so the sum of the journal equals the balance (`reconcile()`, `cms-ai-units/check`);
 * - every entry has an idempotency key `source`, unique per account: `run:<run>` a run's debit, `refund:<run>` its
 *   refund, `form:<key>` a grant, top-up or correction from a form (the key is issued when the form opens —
 *   `formKey()`), `burn:<Y-m-d of the term end>` the burn of a term, `renew:<grant key>` the part of the remainder
 *   burnt by a renewal, `bill:<payment event>` an automatic grant later. An operation repeated with a key already in
 *   the journal changes nothing and returns the entry written the first time (`repeated` = true).
 *
 * Wired to runs by UnitGate (step У2-3): with params cmsAi.units.enabled a run copies its chat's account and
 * ChatApi::finish debits it; the acceptance check of a new order reads the balance under the account lock.
 */
final class UnitAccount
{
    public const ACCOUNT = '{{%cms_ai_account}}';
    public const ENTRY = '{{%cms_ai_unit_entry}}';
    public const PROJECT = '{{%cms_ai_account_project}}';
    private const DEAL = '{{%cms_deal}}';
    /** Where all the units an account was ever given come from (origin()). */
    public const GIFT = 'gift';
    public const LET_IN = 'letin';
    public const GIVEN = 'given';

    public const KINDS = ['grant', 'topup', 'debit', 'burn', 'adjust', 'refund'];
    /** What a renewal before the end of the term does with a positive remainder (owner decision 2: cap). */
    public const REMAINDER = ['cap', 'carry', 'burn'];

    /**
     * The account of a service; created empty when missing. $key — the key of the form that creates the service with its
     * account (UnitServiceForm): one key opens one account, another service with the same key is refused, so a form sent
     * twice, even at the same moment, leaves one service (UnitAccount::byOpenKey finds it).
     */
    public static function open(int $dealId, ?int $userId = null, ?string $key = null): int
    {
        $db = Yii::$app->db;
        return $db->transaction(static function () use ($db, $dealId, $userId, $key) {
            if (!(new Query())->from(self::DEAL)->where(['id' => $dealId])->exists()) {
                throw new InvalidArgumentException("No service $dealId.");
            }
            $id = (new Query())->from(self::ACCOUNT)->where(['cms_deal_id' => $dealId])->select('id')->scalar();
            if ($id) {
                return (int)$id;
            }
            $db->createCommand('INSERT IGNORE INTO ' . self::ACCOUNT . ' (cms_deal_id, balance, granted, created_at, updated_at'
                . ($key !== null ? ', open_key' : '') . ') VALUES (:d, 0, 0, :t, :t' . ($key !== null ? ', :k' : '') . ')',
                [':d' => $dealId, ':t' => time()] + ($key !== null ? [':k' => $key] : []))->execute();
            $id = (int)(new Query())->from(self::ACCOUNT)->where(['cms_deal_id' => $dealId])->select('id')->scalar();
            if (!$id) {
                // The insert was ignored: the key already opened the account of another service.
                throw new UnitAccountOpenedException('The key has already opened an account.');
            }
            return $id;
        });
    }

    /** The account opened with the key of a form, null without one. */
    public static function byOpenKey(string $key): ?array
    {
        return $key !== '' ? ((new Query())->from(self::ACCOUNT)->where(['open_key' => $key])->one() ?: null) : null;
    }

    public static function find(int $accountId): array
    {
        $account = (new Query())->from(self::ACCOUNT)->where(['id' => $accountId])->one();
        if (!$account) {
            throw new InvalidArgumentException("No unit account $accountId.");
        }
        return $account;
    }

    /** The account row locked until the end of the caller's transaction. */
    public static function lock(int $accountId): array
    {
        $account = Yii::$app->db->createCommand('SELECT * FROM ' . self::ACCOUNT . ' WHERE id = :id FOR UPDATE', [':id' => $accountId])->queryOne();
        if (!$account) {
            throw new InvalidArgumentException("No unit account $accountId.");
        }
        return $account;
    }

    /** The end of the account's term — the end of its service (cms_deal.end_at), null without one. */
    public static function termEnd(array $account): ?int
    {
        $end = (new Query())->from(self::DEAL)->where(['id' => $account['cms_deal_id']])->select('end_at')->scalar();
        return $end ? (int)$end : null;
    }

    /**
     * Where the units of the account come from, by its journal and not by what is left: GIFT — only the free units of a new person, LET_IN —
     * nothing but those and what an employee gave when he let the person in (Gifts::letIn), GIVEN — anything else was ever added: a
     * tariff, a top-up, a correction upwards. Null — nothing has been given yet.
     */
    public static function origin(int $accountId): ?string
    {
        $kinds = [];
        foreach ((new Query())->from(self::ENTRY)->where(['account_id' => $accountId, 'kind' => ['grant', 'topup', 'adjust']])->andWhere(['>', 'amount', 0])->select(['source', 'comment'])->all() as $row) {
            // «Впустить» of 1.7.0 and 1.8.0 kept the key of its form and is told by its words.
            $kinds[] = str_starts_with((string)$row['source'], self::GIFT . ':') ? self::GIFT
                : (str_starts_with((string)$row['source'], self::LET_IN . ':') || $row['comment'] === Gifts::LET_IN_COMMENT ? self::LET_IN : self::GIVEN);
        }
        foreach ([self::GIVEN, self::LET_IN, self::GIFT] as $kind) {
            if (in_array($kind, $kinds, true)) {
                return $kind;
            }
        }
        return null;
    }

    /** A new key for a form: issued when the form opens, a repeated submit of the same form writes nothing twice. */
    public static function formKey(): string
    {
        return 'form:' . bin2hex(random_bytes(16));
    }

    /**
     * The last second of the day of $time in the time zone of days of the CRM: a term ends at the end of the chosen day.
     * The application may run in UTC while the CRM shows dates in the formatter's zone (Europe/Moscow on skeeks.com);
     * the end of «20 January» must be 23:59:59 of that day as the CRM shows it, not 02:59 of the next one.
     */
    public static function endOfDay(int $time): int
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone(self::dayZone())->setTime(23, 59, 59)->getTimestamp();
    }

    /** The time zone of days of the CRM: that of contracts (CmsContract::dayTimeZone), else the formatter's. */
    public static function dayZone(): \DateTimeZone
    {
        if (method_exists(\skeeks\cms\models\CmsContract::class, 'dayTimeZone')) {
            return \skeeks\cms\models\CmsContract::dayTimeZone();
        }
        $zone = Yii::$app->has('formatter') ? (string)Yii::$app->formatter->timeZone : '';
        return new \DateTimeZone($zone !== '' ? $zone : date_default_timezone_get());
    }

    /** $time as $format (PHP date) in the time zone of days of the CRM. */
    public static function format(string $format, int $time): string
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone(self::dayZone())->format($format);
    }

    /** The start of a day «Y-m-d» in the time zone of days of the CRM; null for anything else. */
    public static function parseDay(string $day): ?int
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, self::dayZone());
        return $date && $date->format('Y-m-d') === $day ? $date->getTimestamp() : null;
    }

    /**
     * The term end a grant of $days sets: from the current end while the term is running and the remainder is kept
     * (cap, carry), from the day of the grant otherwise.
     */
    public static function renewalEnd(int $accountId, int $days, string $remainder = 'cap', ?int $now = null): int
    {
        $now ??= time();
        $end = self::termEnd(self::find($accountId));
        $base = $end !== null && $end > $now && $remainder !== 'burn' ? $end : $now;
        return self::endOfDay($base + $days * 86400);
    }

    /** The account pays for the installation of the site: for every chat whose project has no payer of its own. */
    public static function bindProject(int $accountId, int $siteId, ?int $userId = null): void
    {
        Yii::$app->db->transaction(static function () use ($accountId, $siteId, $userId) {
            self::lock($accountId);
            $bound = (new Query())->from(self::PROJECT)->where(['site_id' => $siteId])->select('account_id')->scalar();
            if ($bound !== false && (int)$bound !== $accountId) {
                throw new UserException('Этот проект уже тратит юниты другой услуги SkeekS AI.');
            }
            if ($bound === false) {
                Yii::$app->db->createCommand()->insert(self::PROJECT, ['account_id' => $accountId, 'site_id' => $siteId,
                    'created_by' => $userId, 'created_at' => time()])->execute();
            }
        });
    }

    public static function unbindProject(int $accountId, int $siteId): void
    {
        Yii::$app->db->createCommand()->delete(self::PROJECT, ['account_id' => $accountId, 'site_id' => $siteId])->execute();
    }

    /** @return int[] sites of the account */
    public static function projects(int $accountId): array
    {
        return array_map('intval', (new Query())->from(self::PROJECT)->where(['account_id' => $accountId])->select('site_id')->column());
    }

    /**
     * A grant by a tariff: the package of $amount units for the term ending $termEnd (the end of that day; written to
     * the service with its activity). Options: tariff, remainder (cap — default, carry, burn), billId, comment,
     * userId, now.
     *
     * Before the new package: a positive remainder of a term already over burns (`burn:<its end>`, the same key as the
     * scheduled burn); of a running term — by `remainder`: carry keeps it all, cap keeps no more than the new package
     * and burns the rest, burn burns it all (`renew:<key>`). A debt is never burnt: the grant pays it off.
     */
    public static function grant(int $accountId, int $amount, string $source, array $options = []): array
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('A grant is positive.');
        }
        $remainder = $options['remainder'] ?? 'cap';
        if (!in_array($remainder, self::REMAINDER, true)) {
            throw new InvalidArgumentException("Unknown remainder rule $remainder.");
        }
        if (!isset($options['termEnd']) || !is_int($options['termEnd'])) {
            throw new InvalidArgumentException('A grant sets the end of the term.');
        }
        $termEnd = self::endOfDay($options['termEnd']);
        $now = $options['now'] ?? time();
        return self::write($accountId, $source, static function (array $account) use ($amount, $source, $options, $remainder, $termEnd, $now) {
            $db = Yii::$app->db;
            $oldEnd = $db->createCommand('SELECT end_at FROM ' . self::DEAL . ' WHERE id = :id FOR UPDATE', [':id' => $account['cms_deal_id']])->queryScalar();
            $oldEnd = $oldEnd ? (int)$oldEnd : null;
            $balance = (int)$account['balance'];
            $userId = $options['userId'] ?? null;
            if ($balance > 0 && $oldEnd !== null && $oldEnd <= $now) {
                $key = self::burnKey($oldEnd);
                if (self::entry((int)$account['id'], $key) === null) {
                    self::append($account, 'burn', -$balance, $key, ['term_end' => $oldEnd, 'created_by' => $userId,
                        'comment' => 'Срок услуги закончился, остаток сгорел перед новым начислением'], $now);
                }
            } elseif ($balance > 0 && $remainder !== 'carry') {
                $burn = $remainder === 'burn' ? $balance : max(0, $balance - $amount);
                if ($burn > 0) {
                    self::append($account, 'burn', -$burn, 'renew:' . substr($source, 0, 90), ['term_end' => $oldEnd, 'created_by' => $userId,
                        'comment' => $remainder === 'burn' ? 'Остаток сгорел при продлении' : 'Остаток сверх объёма нового пакета сгорел при продлении'], $now);
                }
            }
            $carried = max(0, (int)$account['balance']);
            $entry = self::append($account, 'grant', $amount, $source, [
                'tariff' => self::tariff($options['tariff'] ?? null), 'term_end' => $termEnd, 'bill_id' => $options['billId'] ?? null,
                'comment' => self::comment($options['comment'] ?? null), 'created_by' => $userId,
            ], $now);
            $db->createCommand()->update(self::ACCOUNT, [
                'granted' => $carried + $amount, 'term_started_at' => $now, 'tariff' => self::tariff($options['tariff'] ?? null),
                'warned_at' => null, 'expiry_warned_at' => null,
            ], ['id' => $account['id']])->execute();
            self::setTerm((int)$account['cms_deal_id'], $termEnd);
            return $entry;
        });
    }

    /** A top-up within the running term: the balance grows, the term stays, the units burn with the package. */
    public static function topup(int $accountId, int $amount, string $source, array $options = []): array
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('A top-up is positive.');
        }
        $now = $options['now'] ?? time();
        return self::write($accountId, $source, static function (array $account) use ($amount, $source, $options, $now) {
            $end = self::termEnd($account);
            if ($end === null || $end <= $now) {
                throw new UserException('Срок услуги SkeekS AI закончился: докупка возможна только в действующем сроке. Начислите юниты по тарифу.');
            }
            $entry = self::append($account, 'topup', $amount, $source, ['bill_id' => $options['billId'] ?? null,
                'comment' => self::comment($options['comment'] ?? null), 'created_by' => $options['userId'] ?? null], $now);
            Yii::$app->db->createCommand()->update(self::ACCOUNT, ['granted' => (int)$account['granted'] + $amount, 'warned_at' => null],
                ['id' => $account['id']])->execute();
            return $entry;
        });
    }

    /** A correction by an employee, plus or minus, always with a comment. */
    public static function adjust(int $accountId, int $amount, string $source, string $comment, ?int $userId = null): array
    {
        if ($amount === 0 || trim($comment) === '') {
            throw new InvalidArgumentException('A correction has an amount and a comment.');
        }
        return self::write($accountId, $source, static fn(array $account) => self::append($account, 'adjust', $amount, $source,
            ['comment' => self::comment($comment), 'created_by' => $userId]));
    }

    /**
     * The debit of a closed run by its units (RunUnits::calculate / settle): one entry per run, `run:<run>`. A run
     * without units (not started, unsaved answer, no rate, 0) writes nothing and returns null. The balance may go below
     * zero. The caller holds the chat lock (ChatApi::finish), this takes the account's.
     *
     * @param array $run cms_ai_run row (id, engine, created_by, tokens_*) with site_id and ai_project_id of its chat
     */
    public static function debit(int $accountId, array $run, array $units): ?array
    {
        if (($units['units'] ?? null) === null || (int)$units['units'] <= 0) {
            return null;
        }
        $source = 'run:' . (int)$run['id'];
        $rates = $units['rates'] ?? null;
        return self::write($accountId, $source, static fn(array $account) => self::append($account, 'debit', -(int)$units['units'], $source, [
            'run_id' => (int)$run['id'], 'site_id' => isset($run['site_id']) ? (int)$run['site_id'] : null,
            'ai_project_id' => isset($run['ai_project_id']) ? (int)$run['ai_project_id'] : null,
            'user_id' => (int)$run['created_by'], 'engine' => (string)$run['engine'], 'model' => ($units['model'] ?? '') !== '' ? $units['model'] : null,
            'tokens_input' => (int)$run['tokens_input'], 'tokens_cached' => (int)$run['tokens_cached'], 'tokens_output' => (int)$run['tokens_output'],
            'images' => (int)($units['images'] ?? 0),
            'rate_input' => $rates ? RunUnits::decimal($rates['input']) : null, 'rate_cached' => $rates ? RunUnits::decimal($rates['cached']) : null,
            'rate_output' => $rates ? RunUnits::decimal($rates['output']) : null, 'rate_factor' => RunUnits::decimal((int)($units['factor'] ?? 1000000)),
            'basis' => $units['basis'] ?? 'tokens', 'created_by' => (int)$run['created_by'],
        ]));
    }

    /** A refund for a run debited from this account: all of it by default, never more than debited; `refund:<run>`. */
    public static function refund(int $accountId, int $runId, ?int $amount, string $comment, ?int $userId = null): array
    {
        if (trim($comment) === '') {
            throw new InvalidArgumentException('A refund has a comment.');
        }
        $source = 'refund:' . $runId;
        return self::write($accountId, $source, static function (array $account) use ($runId, $amount, $comment, $userId, $source) {
            $debit = self::entry((int)$account['id'], 'run:' . $runId);
            if ($debit === null) {
                throw new UserException('За это поручение юниты с этой услуги не списывались.');
            }
            $amount ??= -(int)$debit['amount'];
            if ($amount <= 0 || $amount > -(int)$debit['amount']) {
                throw new UserException('Вернуть можно не больше списанного за поручение: ' . -(int)$debit['amount'] . '.');
            }
            return self::append($account, 'refund', $amount, $source, ['run_id' => $runId, 'site_id' => $debit['site_id'], 'ai_project_id' => $debit['ai_project_id'],
                'user_id' => $debit['user_id'], 'engine' => $debit['engine'], 'model' => $debit['model'],
                'comment' => self::comment($comment), 'created_by' => $userId]);
        });
    }

    /**
     * The burn of a term that is over: one entry `burn:<Y-m-d of the end>` for the whole positive balance. Skips an
     * account with a run of it still working (it finishes and is debited from this term; the next call burns),
     * a debt (never burnt) and a term not over.
     *
     * @return array{status:string, entry:?array} status: burned, repeated, not_due, nothing, active
     */
    public static function burn(int $accountId, ?int $now = null): array
    {
        $now ??= time();
        return Yii::$app->db->transaction(static function () use ($accountId, $now) {
            $account = self::lock($accountId);
            $end = self::termEnd($account);
            if ($end === null || $end > $now) {
                return ['status' => 'not_due', 'entry' => null];
            }
            $key = self::burnKey($end);
            if (($entry = self::entry($accountId, $key)) !== null) {
                return ['status' => 'repeated', 'entry' => $entry];
            }
            if ((int)$account['balance'] <= 0) {
                return ['status' => 'nothing', 'entry' => null];
            }
            if (self::activeRuns($accountId) > 0) {
                return ['status' => 'active', 'entry' => null];
            }
            return ['status' => 'burned', 'entry' => self::append($account, 'burn', -(int)$account['balance'], $key,
                ['term_end' => $end, 'comment' => 'Срок услуги закончился, остаток сгорел'], $now)];
        });
    }

    /**
     * Runs spending from the account that are working now (cms_ai_run.account_id, step У2-3): a run is debited from the
     * account it was accepted with, whatever project the account serves later.
     */
    public static function activeRuns(int $accountId): int
    {
        return (int)(new Query())->from(ChatApi::RUN)->where(['account_id' => $accountId, 'status' => ChatApi::ACTIVE])->count();
    }

    /**
     * Accounts whose journal does not add up: the sum of amounts differs from the balance, or the last entry's
     * balance_after does. [[id, balance, sum, last]] — empty when everything adds up.
     */
    public static function reconcile(?int $accountId = null): array
    {
        $query = (new Query())->from(['a' => self::ACCOUNT])
            ->select(['id' => 'a.id', 'balance' => 'a.balance',
                'sum' => '(SELECT COALESCE(SUM(e.amount), 0) FROM ' . self::ENTRY . ' e WHERE e.account_id = a.id)',
                'last' => '(SELECT e.balance_after FROM ' . self::ENTRY . ' e WHERE e.account_id = a.id ORDER BY e.id DESC LIMIT 1)']);
        if ($accountId !== null) {
            $query->where(['a.id' => $accountId]);
        }
        $bad = [];
        foreach ($query->all() as $row) {
            $balance = (int)$row['balance'];
            $last = $row['last'] === null ? 0 : (int)$row['last'];
            if ((int)$row['sum'] !== $balance || $last !== $balance) {
                $bad[] = ['id' => (int)$row['id'], 'balance' => $balance, 'sum' => (int)$row['sum'], 'last' => $last];
            }
        }
        return $bad;
    }

    public static function entry(int $accountId, string $source): ?array
    {
        return (new Query())->from(self::ENTRY)->where(['account_id' => $accountId, 'source' => $source])->one() ?: null;
    }

    /**
     * The end and the activity of the service a grant sets — through the model, so the change is an ordinary change
     * of the service: its journal (CmsLogBehavior) and the subscribers of CmsDeal updates see it. The service row is
     * already locked by the grant (account, then service); the model's own transaction becomes a savepoint of the
     * grant's, so the entry and the term are written together or not at all.
     */
    private static function setTerm(int $dealId, int $termEnd): void
    {
        $deal = \skeeks\cms\models\CmsDeal::findOne($dealId);
        if ($deal === null) {
            throw new InvalidArgumentException("No service $dealId.");
        }
        $deal->end_at = $termEnd;
        $deal->is_active = 1;
        if ($deal->getDirtyAttributes(['end_at', 'is_active']) && $deal->save(false, ['end_at', 'is_active']) === false) {
            throw new \RuntimeException("The term of service $dealId was not saved.");
        }
    }

    private static function burnKey(int $end): string
    {
        return 'burn:' . date('Y-m-d', $end);
    }

    /** Under the account lock: the entry already written with this key, else the operation's own entries. */
    private static function write(int $accountId, string $source, callable $operation): array
    {
        if (!preg_match('/^[a-z]+:[A-Za-z0-9._:-]{1,90}$/D', $source)) {
            throw new InvalidArgumentException('Bad idempotency key.');
        }
        return Yii::$app->db->transaction(static function () use ($accountId, $source, $operation) {
            $account = self::lock($accountId);
            $existing = self::entry($accountId, $source);
            if ($existing !== null) {
                return $existing + ['repeated' => true];
            }
            return $operation($account) + ['repeated' => false];
        });
    }

    /** Appends an entry with the balance after it and moves the account's balance; $account follows the change. */
    private static function append(array &$account, string $kind, int $amount, string $source, array $fields, ?int $now = null): array
    {
        $db = Yii::$app->db;
        $balance = (int)$account['balance'] + $amount;
        $row = ['account_id' => (int)$account['id'], 'kind' => $kind, 'amount' => $amount, 'balance_after' => $balance,
            'source' => $source, 'created_at' => $now ?? time()] + $fields;
        $db->createCommand()->insert(self::ENTRY, $row)->execute();
        $row['id'] = (int)$db->lastInsertID;
        $db->createCommand()->update(self::ACCOUNT, ['balance' => $balance, 'updated_at' => time()], ['id' => $account['id']])->execute();
        $account['balance'] = $balance;
        return $row;
    }

    private static function tariff($tariff): ?string
    {
        return is_string($tariff) && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $tariff) ? $tariff : null;
    }

    private static function comment($comment): ?string
    {
        $comment = is_string($comment) ? trim($comment) : '';
        return $comment === '' ? null : mb_substr($comment, 0, 1000);
    }
}
