<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;

/**
 * Changes of the project's site and their journal (platform-plan crm/ai-approval.md, section 4; steps З8-1 and З8-2): those done
 * inside a run of the mode «Подтверждать за меня» and those the employee has confirmed with the button, in any mode. What is taken
 * back later — Reverts.
 *
 * The executor reads the former state, keeps it in its store and says what it is going to do (agentAct → begin). The service
 * alone decides: the mode of the chat, a stop, the site of the project and the employee's right are looked at anew before every
 * change, then the kind of the site judges the action (TargetKind::judge). `do` is given once for a `ref`, one action at a
 * time; `ask` becomes an ordinary confirmation; `no` changes nothing. The result comes with agentActed → end. An ordinary run does
 * its confirmed action and nothing else, exactly as it was confirmed.
 *
 * An action begun and never reported (`doing`) is nobody's guess: the executor that takes the chat next reads the site and
 * reports what it found. The caller of begin() and end() has taken the lock of the chat as the first statement of its
 * transaction (ChatStoreController): read before it, the journal is a snapshot in which a simultaneous action is not seen.
 */
final class RunActions
{
    public const TABLE = '{{%cms_ai_action}}';
    /** Changes of one run: a safeguard against a runaway engine, not a limit of work. */
    public const LIMIT = 300;
    /** Former states are kept this long for the way back. */
    public const KEEP_DAYS = 30;
    /** Actions shown in a chat, the latest ones. */
    private const SHOWN = 1000;

    /** What was done, or may have been: these count against LIMIT and are shown under the answer. */
    private const MADE = ['doing', 'done', 'unknown'];

    // ---------- the executor ----------

    /**
     * An intention: ref, tool, args — exactly what would be sent to the site (bytes of a file apart: `file`), now — the record
     * read a moment ago, beforeKey, wanted — fingerprints of the values by field, confirm — the number of the confirmed action.
     * Answers decision do|ask|no, reason, title, patch — what to change in the arguments, notice for the engine.
     */
    public static function begin(array $run, array $chat, array $data): array
    {
        $ref = $data['ref'] ?? null;
        $tool = $data['tool'] ?? null;
        $args = $data['args'] ?? null;
        $key = $data['beforeKey'] ?? null;
        if ((!Approval::ofRun($run) && !isset($data['confirm'])) || !is_string($ref) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $ref) || !is_string($tool) || !preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $tool)
            || !is_array($args) || ($key !== null && (!is_string($key) || !Workspace::validKey((int)$chat['ai_project_id'], $key)))) {
            throw new BadRequestHttpException();
        }
        $no = static fn(string $reason, array $more = []): array => $more + ['decision' => 'no', 'reason' => $reason];
        if ($run['cancel_requested_at'] && !(($data['closing'] ?? false) === true && RunWork::get()->closing($run, $chat, $tool, $args))) {
            return $no('Поручение остановлено, ничего не изменено.', ['cancel' => true]);
        }
        if (isset($data['confirm']) && !empty((json_decode((string)$run['state'], true) ?: [])['claimed'])) {
            // An older executor had taken it (agentClaimWrite) before the run came to this one.
            return $no('Действие уже передавалось. Проверьте результат на сайте.', ['repeat' => 'unknown']);
        }
        $before = (new Query())->from(self::TABLE)->where(['run_id' => $run['id'], 'ref' => $ref])->select('state')->scalar();
        if ($before) {
            return $no('Это действие уже передавалось. Проверь на сайте, выполнено ли оно.', ['repeat' => $before]);
        }
        $made = (new Query())->from(self::TABLE)->where(['run_id' => $run['id'], 'state' => self::MADE]);
        if ((clone $made)->andWhere(['state' => 'doing'])->exists()) {
            return $no('Предыдущее изменение ещё не закончено. Подожди его результата.');
        }
        if ((int)$made->count() >= self::LIMIT) {
            return $no('За это поручение сделано уже ' . self::LIMIT . ' изменений — это предел. Закончи ответ: скажи, что сделано и что осталось. Сотрудник продолжит новым сообщением.');
        }
        $site = RunTargets::issued((int)$run['id']);
        $refusal = $site ? RunTargets::refusal(['target' => RunTargets::remember($site)], (int)$chat['ai_project_id'], (int)$run['created_by']) : RunTargets::TAKEN_AWAY;
        if ($refusal !== null) {
            return $no($refusal);
        }

        $all = Approval::everything($run, $chat);
        $verdict = self::judge($site, $chat, $data, $all);
        if ($all && $verdict['decision'] === 'ask') {
            // A site being made: nobody is asked. Its kind has answered nothing certain — the change is not made.
            $verdict = ['decision' => 'no', 'reason' => $verdict['reason'] ?? 'Сервис не смог проверить это изменение, оно не сделано. Продолжай остальное, а его повтори позже.'] + $verdict;
        }
        $confirmed = json_decode((string)($run['confirmation'] ?? ''), true) ?: [];
        if (isset($data['confirm'])) {
            // The employee pressed the button for this very action; its place was checked above and at the hand-over.
            if (!is_string($data['confirm']) || ($confirmed['id'] ?? null) !== $data['confirm'] || ($confirmed['target']['record'] ?? '') !== $site['kind'] . ':' . $site['record_id']) {
                return $no('Подтверждение не относится к этому действию, ничего не изменено.');
            }
            $verdict = ['decision' => 'do'] + $verdict;
            if (!Approval::ofRun($run)) {
                // «Спрашивать разрешение»: what was confirmed is done to the letter.
                $verdict = ['patch' => [], 'notice' => null, 'reason' => null] + $verdict;
            }
        } elseif ($verdict['decision'] === 'do' && !Approval::of($chat)) {
            $verdict = ['decision' => 'ask', 'reason' => 'Режим «Подтверждать за меня» в чате уже выключен.'] + $verdict;
        }
        if (!empty($data['check']) && $verdict['decision'] === 'ask' && !isset($data['confirm'])) {
            // A script the engine has written: what is wrong with it is told to the one who can correct it, the person is not asked.
            return $no((string)($verdict['reason'] ?? 'Сервис не разрешил это изменение.'));
        }
        $state = ['do' => 'doing', 'ask' => 'asked', 'no' => 'refused'][$verdict['decision']];
        Yii::$app->db->createCommand()->insert(self::TABLE, [
            'run_id' => $run['id'], 'chat_id' => $chat['id'], 'ref' => $ref, 'record' => $site['kind'] . ':' . $site['record_id'], 'url' => $site['public_url'] ?: $site['url'],
            'tool' => $tool, 'object_type' => $verdict['object'], 'object_id' => self::number($args['id'] ?? null), 'title' => $verdict['title'], 'state' => $state,
            'reason' => $verdict['reason'], 'before_key' => $state === 'doing' ? $key : null, 'wanted' => self::prints($data['wanted'] ?? null),
            'created_at' => time(), 'finished_at' => $state === 'doing' ? null : time(), 'expires_at' => time() + self::KEEP_DAYS * 86400,
        ])->execute();
        if ($state === 'asked') {
            ChatApi::event($run, 'step', 'Нужно ваше подтверждение: ' . $verdict['title'] . ($verdict['reason'] !== null ? '. ' . $verdict['reason'] : ''));
        }
        return array_filter(['decision' => $verdict['decision'], 'reason' => $verdict['reason'], 'title' => $verdict['title'], 'notice' => $verdict['notice'],
            'patch' => $verdict['patch'] ?: null], static fn($v) => $v !== null);
    }

    /**
     * The result of an action given out by begin(): ref, state done|failed|missed|undone|unknown (failed — the site refused, missed —
     * never reached it, undone — the page stopped opening and the executor has put the former state back), way — back|hide|stay, note —
     * what of it will not come back, object and path — the number and the page of the record, result — fingerprints of the fields as they are now. Also of an earlier run
     * of the chat, found by reading the site. The first result stays.
     */
    public static function end(array $run, array $data): array
    {
        $state = $data['state'] ?? null;
        if (!is_string($data['ref'] ?? null) || !in_array($state, ['done', 'failed', 'missed', 'undone', 'unknown'], true)) {
            throw new BadRequestHttpException();
        }
        $row = (new Query())->from(self::TABLE)->where(['chat_id' => $run['chat_id'], 'ref' => $data['ref'], 'state' => ['doing', 'unknown']])
            ->andWhere(['<=', 'run_id', $run['id']])->orderBy(['run_id' => SORT_DESC])->one();
        if (!$row) {
            return ['saved' => false];
        }
        $path = is_string($data['path'] ?? null) && self::path($data['path']) ? $data['path'] : null;
        $reason = is_string($data['reason'] ?? null) && $data['reason'] !== '' ? mb_substr($data['reason'], 0, 1000) : null;
        Yii::$app->db->createCommand()->update(self::TABLE, ['state' => $state, 'object_id' => self::number($data['object'] ?? null) ?? $row['object_id'], 'path' => $path,
            'way' => in_array($data['way'] ?? null, ['back', 'hide', 'stay'], true) ? $data['way'] : null,
            'back_note' => is_string($data['note'] ?? null) && $data['note'] !== '' ? mb_substr($data['note'], 0, 500) : null,
            'reason' => $reason, 'result' => self::prints($data['result'] ?? null), 'finished_at' => time()]
            // Nothing was changed: there is nothing to go back to.
            + (in_array($state, ['failed', 'missed', 'undone'], true) ? ['before_key' => null] : []), ['id' => $row['id']])->execute();
        $say = ['done' => 'Сделано на сайте: ' . $row['title'] . ($reason !== null ? '. ' . $reason : ''), 'undone' => 'Не получилось: ' . $row['title'] . '. ' . $reason, 'failed' => 'Сайт не выполнил: ' . $row['title'] . ($reason !== null ? '. ' . $reason : ''),
            'unknown' => 'Не удалось проверить на сайте: ' . $row['title']];
        if (isset($say[$state]) && in_array($run['status'], ChatApi::ACTIVE, true)) {
            ChatApi::event($run, 'step', $say[$state]);
        }
        return ['saved' => true];
    }

    /** What the kind of the site says, brought to one form. A kind that breaks or says something else — ask. */
    private static function judge(array $site, array $chat, array $data, bool $all): array
    {
        $say = [];
        try {
            $kind = ProjectTargets::kinds()[$site['kind']] ?? null;
            $now = is_array($data['now'] ?? null) ? $data['now'] : null;
            $say = $kind ? $kind->judge(['tool' => $data['tool'], 'args' => $data['args'], 'now' => $now, 'parent' => is_array($data['parent'] ?? null) ? $data['parent'] : null,
                'file' => is_array($data['file'] ?? null) ? $data['file'] : null, 'scripts' => is_array($data['scripts'] ?? null) ? array_slice(array_values($data['scripts']), 0, 10) : []], ['url' => $site['public_url'], 'address' => $site['url'], 'made' => self::made((int)$chat['id'], $site)] + ($all ? ['development' => true] : [])) : [];
        } catch (\Throwable $e) {
            Yii::error('SkeekS AI: the action ' . $data['tool'] . ' was not judged: ' . get_class($e) . ': ' . $e->getMessage(), self::class);
        }
        $decision = in_array($say['decision'] ?? null, ['do', 'ask', 'no'], true) ? $say['decision'] : 'ask';
        $text = static fn($v, int $limit): ?string => is_string($v) && trim($v) !== '' ? mb_substr((string)preg_replace('/\s+/u', ' ', trim($v)), 0, $limit) : null;
        return ['decision' => $decision, 'reason' => $text($say['reason'] ?? null, 500), 'notice' => $text($say['notice'] ?? null, 500),
            'title' => $text($say['title'] ?? null, 500) ?? 'Действие «' . $data['tool'] . '»', 'patch' => is_array($say['patch'] ?? null) ? $say['patch'] : [],
            'object' => is_string($say['object'] ?? null) && preg_match('/^[a-z_]{1,32}$/D', $say['object']) ? $say['object'] : null];
    }

    /** Records of this site made in this chat: `tree:12`. What was there before the chat is handled with more care. */
    private static function made(int $chat, array $site): array
    {
        return array_map(static fn(array $r): string => $r['object_type'] . ':' . $r['object_id'], (new Query())->from(self::TABLE)
            ->where(['chat_id' => $chat, 'record' => $site['kind'] . ':' . $site['record_id'], 'state' => 'done'])->andWhere(['like', 'tool', '%\_create', false])
            ->andWhere(['not', ['object_type' => null]])->andWhere(['not', ['object_id' => null]])->select(['object_type', 'object_id'])->all());
    }

    // ---------- what the next run is told ----------

    /** Actions of the chat on this site begun and never reported: the executor looks at the site and reports (end). */
    public static function open(int $chat, ?array $site): array
    {
        if (!$site) {
            return [];
        }
        $rows = (new Query())->from(self::TABLE)->where(['chat_id' => $chat, 'state' => ['doing', 'unknown'], 'record' => $site['kind'] . ':' . $site['record_id']])->orderBy('id')->limit(self::LIMIT)->all();
        return array_map(static fn(array $r): array => ['ref' => $r['ref'], 'tool' => $r['tool'], 'title' => $r['title'], 'id' => self::number($r['object_id']), 'beforeKey' => $r['before_key'],
            'wanted' => (object)(json_decode((string)$r['wanted'], true) ?: []), 'age' => max(0, time() - (int)$r['created_at'])], $rows);
    }

    /** What has been done on the site and is there still, with the mode it was done in: the last hundred. The executor tells each session what it has not seen. */
    public static function done(int $chat): array
    {
        $rows = (new Query())->from(['a' => self::TABLE])->innerJoin(['r' => ChatApi::RUN], 'r.id = a.run_id')->where(['a.chat_id' => $chat, 'a.state' => 'done'])
            ->andWhere(['or', ['a.back_state' => null], ['<>', 'a.back_state', 'done']])->select(['a.id', 'a.run_id', 'a.title', 'a.path', 'a.object_id', 'r.approval', 'r.message_id'])->orderBy(['a.id' => SORT_DESC])->limit(100)->all();
        // Made by an order of a special work: it has a session of its own, those of the chat are told of it (skeeks-ai-runner).
        $work = RunWork::get();
        $builds = array_filter(array_unique(array_column($rows, 'message_id')), static fn($id): bool => $work->engineOf((int)$id) !== null);
        return array_map(static fn(array $r): array => (in_array($r['message_id'], $builds) ? ['build' => true] : []) + ['mode' => $r['approval'] === Approval::AUTO ? Approval::AUTO : Approval::ASK, 'id' => (int)$r['id'], 'run' => (int)$r['run_id'], 'title' => $r['title'], 'path' => $r['path'], 'number' => self::number($r['object_id'])], array_reverse($rows));
    }

    // ---------- the window ----------

    /**
     * Under the answers: message id => [items — [title, state done|unknown, note, url, back — null|done|partial|changed|failed, why], back —
     * the button «Вернуть как было» (Reverts::button)], of runs that are over.
     */
    public static function shown(array $chat): array
    {
        $result = [];
        $all = self::ofMessages((int)$chat['id']);
        $reverts = $all ? array_column((new Query())->from(ChatApi::RUN)->where(['chat_id' => $chat['id'], 'kind' => Reverts::KIND])->select(['message_id', 'status', 'state'])->orderBy('id')->all(), null, 'message_id') : [];
        $site = $all ? ProjectTargets::row((int)$chat['ai_project_id']) : null;
        foreach ($all as $message => $rows) {
            $result[$message] = ['items' => array_map(static fn(array $r): array => ['title' => $r['title'], 'state' => $r['state'] === 'done' ? 'done' : 'unknown', 'note' => $r['reason'], 'url' => $r['link'],
                'back' => $r['back_state'] === 'doing' ? null : $r['back_state'],
                'why' => $r['back_state'] === 'done' ? ($r['way'] === 'hide' ? 'снята с публикации' : 'возвращено прежнее') : $r['back_reason']], $rows),
                'back' => Reverts::button($rows, $reverts[$message] ?? null, $site ? $site['kind'] . ':' . $site['record_id'] : null)];
        }
        return $result;
    }

    /**
     * Changes made, or maybe made, for the messages of the chat (null — for all): message id => rows of the journal in their order, with
     * `link` and `tool_family`. An order, its confirmations and what a restart has found belong to one message. Runs still going are left out.
     */
    public static function ofMessages(int $chat, ?array $messages = null): array
    {
        $result = [];
        $rows = (new Query())->from(['a' => self::TABLE])->innerJoin(['r' => ChatApi::RUN], 'r.id = a.run_id')->where(['a.chat_id' => $chat, 'a.state' => self::MADE])
            ->andWhere(['not in', 'r.status', ChatApi::ACTIVE])->andFilterWhere(['r.message_id' => $messages])->select(['a.*', 'r.message_id'])->orderBy(['a.id' => SORT_DESC])->limit(self::SHOWN)->all();
        foreach (array_reverse($rows) as $r) {
            $result[(int)$r['message_id']][] = ['id' => (int)$r['id'], 'tool_family' => self::family($r['tool']), 'link' => $r['path'] !== null && $r['url'] !== '' ? rtrim($r['url'], '/') . $r['path'] : null] + $r;
        }
        return $result;
    }

    /** cms_tree of cms_tree_update: records of one family with one number are one record. */
    public static function family(string $tool): string
    {
        return (string)preg_replace('/_(create|update|upload)$/D', '', $tool);
    }

    // ---------- storage ----------

    /** sha256 of the former states the store must keep (StorageSync::liveObjects). */
    public static function liveObjects(int $project): array
    {
        return self::hashes($project, (new Query())->from(self::TABLE)->where(['like', 'before_key', $project . '/%', false])->select('before_key')->distinct()->column());
    }

    /** The same of one chat: they go with it to another project (ChatMove). */
    public static function chatObjects(int $chat, int $project): array
    {
        return self::hashes($project, (new Query())->from(self::TABLE)->where(['chat_id' => $chat])->andWhere(['not', ['before_key' => null]])->select('before_key')->distinct()->column());
    }

    public static function moved(int $chat, int $from, int $to): void
    {
        Yii::$app->db->createCommand('UPDATE ' . self::TABLE . " SET before_key = CONCAT(:to, '/', SUBSTRING_INDEX(before_key, '/', -1)) WHERE chat_id = :c AND before_key LIKE :from",
            [':to' => $to, ':c' => $chat, ':from' => $from . '/%'])->execute();
    }

    /** Former states past their term lose the key; the bytes go at the next cleanups of the store. @return int actions */
    public static function expire(): int
    {
        return Yii::$app->db->createCommand()->update(self::TABLE, ['before_key' => null], ['and', ['not', ['before_key' => null]], ['<=', 'expires_at', time()]])->execute();
    }

    private static function hashes(int $project, array $keys): array
    {
        return array_values(array_map(static fn($key) => substr((string)$key, strpos((string)$key, '/') + 1), array_filter($keys, static fn($key) => Workspace::validKey($project, (string)$key))));
    }

    // ---------- values ----------

    /** A path on the site itself, as in RunBridge::recordLink(). */
    public static function path(string $path): bool
    {
        return strlen($path) <= 1000 && (bool)preg_match('~^/(?!/)[^\s\\\\<>"()\[\]]*$~D', $path);
    }

    /** Fingerprints by field: {description_full: 16–64 hex}. */
    private static function prints($value): ?string
    {
        $kept = [];
        foreach (is_array($value) ? array_slice($value, 0, 100, true) : [] as $field => $print) {
            if (is_string($print) && preg_match('/^[0-9a-f]{16,64}$/D', $print) && preg_match('/^[A-Za-z0-9_.]{1,100}$/D', (string)$field)) {
                $kept[(string)$field] = $print;
            }
        }
        return $kept ? json_encode($kept, JSON_THROW_ON_ERROR) : null;
    }

    private static function number($value): ?int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int)$value > 0 && (int)$value <= 2147483647 ? (int)$value : null;
    }
}
