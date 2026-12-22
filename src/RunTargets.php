<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;

/**
 * Keys of the project's site for one run (platform-plan crm/ai-quick-sites.md, sections 2 and 3; step З7-1).
 *
 * A key is asked for when the run is handed to the executor (RunJobHandler), never when the message is sent: the right is
 * checked at every hand-over, the key lives for the rest of the run with a reserve and not longer than its kind allows. It is
 * kept encrypted and withdrawn whatever way the run ends (ChatApi::finish → withdraw): the request to the site goes from a
 * job of its own (TargetKeysJobHandler), repeated until the site answers or the key's time is over.
 *
 * A row is written before the site is asked, with `ref` — our name of the key: a key made by a request whose answer was lost
 * is withdrawn by that name, the next attempt asks for another one. One live key for a run: a repeated delivery takes it again.
 */
final class RunTargets
{
    public const TABLE = '{{%cms_ai_run_target}}';
    public const JOB_TYPE = 'cms-ai.target-keys';
    /** Hand-overs of one run in which the site gave no answer; then the run is closed. */
    public const ATTEMPTS = 3;
    public const PAUSE = 15;
    /** The run may wait for a free executor with its key already issued. */
    private const RESERVE = 900;
    /** A key asked for and never received may still be on its way: withdrawn once more after this time. */
    private const LATE = 180;
    public const CHANGED = 'Сайт проекта сменился, пока действие ждало подтверждения. Ничего не изменено — дайте поручение заново.';
    public const TAKEN_AWAY = 'У проекта больше нет сайта, для которого предлагалось действие. Ничего не изменено.';

    /**
     * What site the run works with now. `state`:
     *   none    the project has no site
     *   ready   `row` holds the key (`key` — in the open)
     *   closed  the site is closed to the employee, `reason`: the run goes on without it
     *   wait    the site did not answer: ask again after PAUSE
     *   failed  the run cannot start, `reason`: the site does not answer, or a confirmed action has lost its site
     *
     * @param int $seconds the rest of the run's time
     */
    public static function prepare(array $run, array $chat, int $seconds): array
    {
        $db = Yii::$app->db;
        $target = ProjectTargets::state((int)$chat['ai_project_id'], (int)$run['created_by']);
        $confirmed = self::confirmedOf($run);
        $live = self::rows((int)$run['id'], ['issued', 'issuing']);
        if ($confirmed !== null && ($refusal = self::mismatch($target, $confirmed)) !== null) {
            return ['state' => 'failed', 'reason' => $refusal];
        }
        if ($target === null || $target['closed'] !== null) {
            $live && self::withdraw((int)$run['id']);
            return $target === null ? ['state' => 'none'] : ['state' => 'closed', 'reason' => $target['closed']];
        }
        $kind = ProjectTargets::kinds()[$target['kind']];
        $info = $target['info'];
        foreach ($live as $row) {
            $key = $row['state'] === 'issued' && $row['kind'] === $target['kind'] && (int)$row['record_id'] === $target['record_id'] && $row['url'] === $info['address']
                && (int)$row['expires_at'] - time() >= min($seconds, 600) ? RunCredentials::decrypt($row['credential']) : null;
            if ($key !== null) {
                return ['state' => 'ready', 'row' => $row, 'key' => $key];
            }
        }
        // Whatever is left is another site's, runs out, or belongs to a hand-over that broke off in the middle.
        $live && self::withdraw((int)$run['id']);
        $silent = static fn(): ?array => (int)(new Query())->from(self::TABLE)->where(['run_id' => $run['id'], 'issued_at' => null])->count() < self::ATTEMPTS ? null
            : ['state' => 'failed', 'reason' => 'Сайт проекта «' . $info['name'] . '» не отвечает, поручение остановлено, на сайте ничего не изменено. Повторите его позже.'];
        if ($refusal = $silent()) {
            return $refusal;
        }
        $life = max(60, min($seconds + self::RESERVE, $kind->maxSeconds));
        $ref = 'skai-' . $run['id'] . '-' . bin2hex(random_bytes(8));
        $db->createCommand()->insert(self::TABLE, ['run_id' => $run['id'], 'kind' => $target['kind'], 'record_id' => $target['record_id'], 'name' => mb_substr((string)$info['name'], 0, 255),
            'url' => $info['address'], 'public_url' => mb_substr((string)$info['url'], 0, 255), 'ref' => $ref, 'state' => 'issuing', 'expires_at' => time() + $life,
            'created_at' => time(), 'updated_at' => time()])->execute();
        $id = (int)$db->lastInsertID;
        try {
            $answer = $kind->issue($target['record_id'], $life, $ref);
            $key = $answer['key'] ?? null;
            $expires = (int)($answer['expires_at'] ?? 0);
            if (!is_string($key) || !preg_match('/^[\x21-\x7e]{16,512}$/D', $key) || $expires <= time()) {
                throw new \UnexpectedValueException('no key in the answer');
            }
        } catch (TargetClosed $e) {
            $db->createCommand()->update(self::TABLE, ['state' => 'revoked', 'issued_at' => time(), 'error' => 'closed', 'updated_at' => time()], ['id' => $id])->execute();
            return ['state' => $confirmed !== null ? 'failed' : 'closed', 'reason' => $e->getMessage() . ($confirmed !== null ? ' Действие не выполнено, ничего не изменено.' : '')];
        } catch (\Throwable $e) {
            // The text of a foreign failure stays in the log: it may quote what was sent.
            Yii::error('SkeekS AI: no key of ' . $target['kind'] . ':' . $target['record_id'] . ' for run ' . $run['id'] . ': ' . get_class($e) . ': ' . $e->getMessage(), self::class);
            $db->createCommand()->update(self::TABLE, ['error' => mb_substr(get_class($e), 0, 255)], ['id' => $id])->execute();
            self::withdraw((int)$run['id']);
            return $silent() ?? ['state' => 'wait'];
        }
        $kept = $db->createCommand()->update(self::TABLE, ['state' => 'issued', 'credential' => RunCredentials::encrypt($key), 'issued_at' => time(), 'expires_at' => $expires, 'updated_at' => time()],
            ['id' => $id, 'state' => 'issuing'])->execute();
        if (!$kept) {
            // The run ended while the site was answering, and the key may have been made after its withdrawal.
            $db->createCommand()->update(self::TABLE, ['state' => 'issuing', 'issued_at' => time(), 'expires_at' => $expires, 'updated_at' => time()], ['id' => $id])->execute();
            self::withdraw((int)$run['id']);
            return ['state' => 'none'];
        }
        return ['state' => 'ready', 'row' => self::find($id), 'key' => $key];
    }

    /** The site of a run handed over with one, for the bridge: the row of its live key; null — the run works without a site. */
    public static function issued(int $run): ?array
    {
        return self::rows($run, ['issued'])[0] ?? null;
    }

    /**
     * An action on the site waiting for the employee's button remembers where: the record, the address and the name.
     * @return array{kind:string,record:string,url:string,name:string}
     */
    public static function remember(array $row): array
    {
        return ['kind' => 'site', 'record' => $row['kind'] . ':' . $row['record_id'], 'url' => $row['url'], 'name' => $row['name']];
    }

    /**
     * Why a confirmed action may not be done in this project by this employee, or null: the site must be the project's own now,
     * at the same address and open to him. An action in the CRM is none of this class's business.
     */
    public static function refusal(?array $pending, int $project, int $user): ?string
    {
        $target = $pending['target'] ?? null;
        return is_array($target) && ($target['kind'] ?? '') === 'site' ? self::mismatch(ProjectTargets::state($project, $user), $target) : null;
    }

    private static function mismatch(?array $now, array $confirmed): ?string
    {
        if ($now === null) {
            return self::TAKEN_AWAY;
        }
        if ($now['kind'] . ':' . $now['record_id'] !== ($confirmed['record'] ?? '')) {
            return self::CHANGED;
        }
        if ($now['closed'] !== null) {
            return $now['closed'] . ' Действие не выполнено, ничего не изменено.';
        }
        return $now['info']['address'] === ($confirmed['url'] ?? '') ? null : self::CHANGED;
    }

    private static function confirmedOf(array $run): ?array
    {
        $target = (json_decode((string)($run['confirmation'] ?? ''), true) ?: [])['target'] ?? null;
        return is_array($target) && ($target['kind'] ?? '') === 'site' ? $target : null;
    }

    // ---------- withdrawal ----------

    /** Keys of the run are not needed any more; the caller may be in a transaction: the site is asked later, by a job. */
    public static function withdraw(int $run): void
    {
        if (Yii::$app->db->createCommand()->update(self::TABLE, ['state' => 'revoking', 'updated_at' => time()], ['run_id' => $run, 'state' => ['issuing', 'issued']])->execute()) {
            self::push($run);
        }
    }

    /** The project has no site from now on: neither have the runs going in it. */
    public static function withdrawProject(int $project): void
    {
        $runs = (new Query())->from(['t' => self::TABLE])->innerJoin(['r' => ChatApi::RUN], 'r.id = t.run_id')->innerJoin(['c' => ChatApi::CHAT], 'c.id = r.chat_id')
            ->where(['c.ai_project_id' => $project, 't.state' => ['issuing', 'issued']])->select('t.run_id')->distinct()->column();
        array_map(static fn($run) => self::withdraw((int)$run), $runs);
    }

    /**
     * Asks the sites to withdraw the run's keys, for at most about 40 seconds of new requests. Seconds until the next try, null
     * — nothing is left. A key whose time is over needs no withdrawal.
     */
    public static function revoke(int $run): ?int
    {
        $db = Yii::$app->db;
        $started = time();
        $next = null;
        $soon = static function (int $seconds) use (&$next): void {
            $next = $next === null ? $seconds : min($next, $seconds);
        };
        foreach (self::rows($run, ['revoking']) as $row) {
            if (time() - $started > 40) {
                $soon(1);
                break;
            }
            $done = static fn(string $state) => $db->createCommand()->update(self::TABLE, ['state' => $state, 'credential' => null, 'updated_at' => time()], ['id' => $row['id'], 'state' => 'revoking'])->execute();
            // A key asked for and never seen lives by the site's clock: a minute is left for the difference.
            if ((int)$row['expires_at'] + 60 < time()) {
                $done('expired');
                continue;
            }
            try {
                $kind = ProjectTargets::kinds()[$row['kind']] ?? null;
                if (!$kind) {
                    throw new \RuntimeException('the kind of the target is not there');
                }
                $kind->revoke((int)$row['record_id'], $row['ref']);
            } catch (\Throwable $e) {
                $attempts = (int)$row['attempts'] + 1;
                Yii::warning('SkeekS AI: the key ' . $row['ref'] . ' of ' . $row['kind'] . ':' . $row['record_id'] . ' was not withdrawn (' . $attempts . '): ' . get_class($e) . ': ' . $e->getMessage(), self::class);
                $db->createCommand()->update(self::TABLE, ['attempts' => $attempts, 'error' => mb_substr(get_class($e), 0, 255), 'updated_at' => time()], ['id' => $row['id']])->execute();
                $soon(min(600, 15 * 2 ** min(6, $attempts - 1)));
                continue;
            }
            $late = $row['issued_at'] === null ? (int)$row['created_at'] + self::LATE - time() : 0;
            $late > 0 ? $soon($late) : $done('revoked');
        }
        return $next;
    }

    /** The daily check: keys of runs that are over and rows whose job was lost get a new job. @return int runs */
    public static function sweep(): int
    {
        $runs = (new Query())->from(['t' => self::TABLE])->leftJoin(['r' => ChatApi::RUN], 'r.id = t.run_id')
            ->where(['or', ['and', ['t.state' => ['issuing', 'issued']], ['or', ['r.id' => null], ['not in', 'r.status', ChatApi::ACTIVE]]],
                ['and', ['t.state' => 'revoking'], ['<', 't.updated_at', time() - 1200]]])->select('t.run_id')->distinct()->column();
        foreach ($runs as $run) {
            Yii::$app->db->createCommand()->update(self::TABLE, ['state' => 'revoking', 'updated_at' => time()], ['run_id' => $run, 'state' => ['issuing', 'issued', 'revoking']])->execute();
            self::push((int)$run);
        }
        return count($runs);
    }

    private static function push(int $run): void
    {
        try {
            Yii::$app->jobs->push(self::JOB_TYPE, ['run' => $run], ['triggerRef' => (string)$run]);
        } catch (\Throwable $e) {
            // The end of a run never fails for this: the daily check finds the row, the key's own time ends anyway.
            Yii::error($e, __METHOD__);
        }
    }

    private static function find(int $id): array
    {
        return (new Query())->from(self::TABLE)->where(['id' => $id])->one();
    }

    /** The newest first. */
    private static function rows(int $run, array $states): array
    {
        return (new Query())->from(self::TABLE)->where(['run_id' => $run, 'state' => $states])->orderBy(['id' => SORT_DESC])->all();
    }
}
