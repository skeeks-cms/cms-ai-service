<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;

/**
 * «Вернуть как было» (platform-plan crm/ai-approval.md, section 5; step З8-2): the changes of the project's site made for one message
 * are taken back, from the last to the first, whatever mode they were made in.
 *
 * One answer for the employee is one of his messages: the order itself and every confirmed continuation of it carry its number.
 * The window sends that number and nothing else; what is taken back, where and to what is this journal's (RunActions) and the
 * former states' in the executor's store.
 *
 * It is a run of its own (cms_ai_run.kind = `revert`): the same queue, lease, key of the site, stop and «one run of a chat at a
 * time», but no engine, no CRM, no message in the chat, no units and no limits. The executor asks before every record (begin) and
 * tells after it (end); what is not told stays open, and the next press goes on from there: a former value written twice is the
 * same value.
 */
final class Reverts
{
    public const KIND = 'revert';
    /** Seconds: hundreds of changes fit, and the key of the site stays a short one. */
    private const LIMIT = 1800;
    /** What a change can come to (RunActions `way`). */
    private const WAYS = ['back' => 'вернётся прежнее', 'hide' => 'страница будет снята с публикации, её содержимое останется', 'stay' => 'останется на сайте: удалять доступ помощника не позволяет, это можно сделать в админке сайта'];
    /** Finished: nothing more to do. The rest may be tried again: a later change taken back opens the way to an earlier one. */
    private const FINAL = ['done'];

    public static function is(array $run): bool
    {
        return ($run['kind'] ?? null) === self::KIND;
    }

    // ---------- the window ----------

    /**
     * What the button under an answer is, for ChatApi::chat(): `can` — it is there, `why` — no button and the reason, `state` —
     * null, `running`, `done`, `partial`, `failed`; `text` — how the last attempt ended, when it did not end by itself.
     * $rows — the changes of the message (RunActions::ofMessages), $run — its latest revert.
     */
    public static function button(array $rows, ?array $run, ?string $record): array
    {
        $going = $run !== null && in_array($run['status'], ChatApi::ACTIVE, true);
        $open = array_filter($rows, static fn(array $r): bool => self::why($r) === null);
        $tried = array_filter($rows, static fn(array $r): bool => $r['back_state'] !== null);
        $bad = array_filter($tried, static fn(array $r): bool => $r['back_state'] !== 'done');
        $here = $record !== null && !array_filter($rows, static fn(array $r): bool => $r['record'] !== $record);
        $why = null;
        if (!$open) {
            $why = $tried ? null : (array_filter($rows, static fn(array $r): bool => $r['way'] !== 'stay' && $r['state'] === 'done' && self::expired($r))
                ? 'Вернуть уже нельзя: прежнее хранится ' . RunActions::KEEP_DAYS . ' дней.' : 'Возвращать нечего: эти записи останутся на сайте, удалить их можно в админке сайта.');
        } elseif (!$here) {
            $why = 'Вернуть нельзя: этот сайт больше не подключён к проекту.';
        }
        return ['can' => $open && $here && !$going, 'why' => $why, 'state' => $going ? 'running' : ($tried ? ($bad ? (array_filter($tried, static fn(array $r): bool => in_array($r['back_state'], ['done', 'partial'], true)) ? 'partial' : 'failed') : 'done') : ($run ? 'failed' : null)),
            'text' => !$going && $run !== null && $run['status'] !== 'succeeded' ? ((json_decode((string)$run['state'], true) ?: [])['ended'] ?? null) : null];
    }

    /** The list shown before: [title, url, will, how] — the latest first, as it will be done. */
    public static function plan(int $chatId, int $message): array
    {
        $chat = ChatApi::find($chatId);
        Projects::ofChat($chat);
        $rows = RunActions::ofMessages($chatId, [$message])[$message] ?? [];
        $later = self::later($chatId, $message);
        return ['items' => array_map(static function (array $r) use ($later): array {
            $why = self::why($r);
            $again = $why === null && isset($later[$r['tool_family'] . ':' . $r['object_id']]);
            return ['title' => $r['title'], 'url' => $r['link'], 'will' => $why === null, 'how' => $why ?? self::WAYS[$r['way']] . ($r['back_note'] ? '; ' . $r['back_note'] : '')
                . ($again ? '; позже в этом чате запись меняли ещё раз — вернётся только то, что с тех пор не тронуто' : '')
                . ($why === null && $r['back_reason'] !== null && $r['back_state'] !== null ? '. В прошлый раз: ' . $r['back_reason'] : '')];
        }, array_reverse($rows)), 'refusal' => self::refusal($chat, $rows)];
    }

    /**
     * Starts it. A second press while it is going gets the same run; a press when everything is back — 409 with a sentence.
     */
    public static function start(int $chatId, int $message): array
    {
        ChatMove::settle(ChatApi::find($chatId));
        ChatApi::reconcile($chatId);
        $db = Yii::$app->db;
        [$id, $created] = $db->transaction(static function () use ($db, $chatId, $message): array {
            ChatApi::find($chatId);
            ChatApi::lock($chatId);
            $chat = ChatApi::find($chatId);
            ChatMove::ensureSettled($chat);
            Projects::ofChat($chat, Projects::EDIT, true);
            $going = (new Query())->from(ChatApi::RUN)->where(['chat_id' => $chatId, 'status' => ChatApi::ACTIVE])->one();
            if ($going && self::is($going) && (int)$going['message_id'] === $message) {
                return [(int)$going['id'], false];
            }
            if ($going) {
                throw new ConflictHttpException('В этом чате выполняется поручение. Вернуть прежнее можно, когда оно закончится.');
            }
            if (!empty($chat['pending'])) {
                throw new ConflictHttpException('В чате ждёт подтверждения действие. Подтвердите или отклоните его, потом возвращайте прежнее.');
            }
            $rows = RunActions::ofMessages($chatId, [$message])[$message] ?? [];
            if (($refusal = self::refusal($chat, $rows)) !== null) {
                throw new ConflictHttpException($refusal);
            }
            $before = (int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $chatId, 'message_id' => $message, 'kind' => self::KIND])->count();
            $server = Servers::ofProject((int)$chat['ai_project_id']);
            $db->createCommand()->insert(ChatApi::RUN, ($server !== Servers::MAIN ? ['server' => $server] : []) + ['chat_id' => $chatId, 'space_deal_id' => Space::of($chat), 'message_id' => $message, 'kind' => self::KIND, 'request_key' => hash('sha256', 'revert|' . $message . '|' . $before),
                'engine' => $chat['engine'], 'status' => 'queued', 'state' => '{}', 'time_limit' => self::LIMIT, 'units' => 0,
                'created_by' => (int)Yii::$app->user->id, 'created_at' => time(), 'updated_at' => time()])->execute();
            $id = (int)$db->lastInsertID;
            ChatApi::event(ChatApi::findRun($id), 'queued', 'Возвращаю на сайт прежнее.');
            return [$id, true];
        });
        if ($created) {
            ChatApi::queue($id);
        }
        $run = ChatApi::findRun($id);
        return ['id' => $id, 'status' => $run['status'], 'cancelRequested' => (bool)$run['cancel_requested_at']];
    }

    /** Why nothing of these changes can be taken back now, null — something can. */
    private static function refusal(array $chat, array $rows): ?string
    {
        if (!$rows) {
            return 'Изменений сайта, которые можно вернуть, у этого ответа нет.';
        }
        if (!array_filter($rows, static fn(array $r): bool => self::why($r) === null)) {
            return array_filter($rows, static fn(array $r): bool => $r['back_state'] === 'done') ? 'Прежнее уже возвращено.' : self::button($rows, null, $rows[0]['record'])['why'];
        }
        return self::siteRefusal($chat, $rows);
    }

    /** The site of these changes must be the project's own now, at the same address when $url is given, and open to the employee. */
    private static function siteRefusal(array $chat, array $rows, ?string $url = null): ?string
    {
        $site = ProjectTargets::state((int)$chat['ai_project_id'], (int)$chat['owner_id']);
        if ($site === null || array_filter($rows, static fn(array $r): bool => $r['record'] !== $site['kind'] . ':' . $site['record_id'])) {
            return 'Вернуть нельзя: этот сайт больше не подключён к проекту.';
        }
        if ($site['closed'] !== null) {
            return 'Вернуть сейчас нельзя: ' . $site['closed'];
        }
        return $url === null || $site['info']['address'] === $url ? null : 'Адрес сайта сменился, пока шёл возврат. Повторите его.';
    }

    /** Why this change is not taken back; null — it is. */
    private static function why(array $r): ?string
    {
        return match (true) {
            $r['state'] === 'unknown', $r['state'] === 'doing' => 'неясно, было ли это изменение выполнено: проверьте на сайте сами',
            in_array($r['back_state'], self::FINAL, true) => 'прежнее уже возвращено',
            ($r['way'] ?? 'stay') === 'stay' => self::WAYS['stay'],
            self::expired($r) => 'прежнее хранится ' . RunActions::KEEP_DAYS . ' дней, этот срок прошёл',
            $r['object_id'] === null => 'номер записи на сайте неизвестен',
            default => null,
        };
    }

    private static function expired(array $r): bool
    {
        return $r['before_key'] === null || (int)$r['expires_at'] <= time();
    }

    /** Records of the site changed for later messages of the chat and not taken back since: cms_tree:5 => true. */
    private static function later(int $chat, int $message): array
    {
        $rows = (new Query())->from(['a' => RunActions::TABLE])->innerJoin(['r' => ChatApi::RUN], 'r.id = a.run_id')->where(['a.chat_id' => $chat, 'a.state' => 'done'])
            ->andWhere(['>', 'r.message_id', $message])->andWhere(['or', ['a.back_state' => null], ['<>', 'a.back_state', 'done']])->select(['a.tool', 'a.object_id'])->distinct()->all();
        return array_fill_keys(array_map(static fn(array $r): string => RunActions::family($r['tool']) . ':' . $r['object_id'], $rows), true);
    }

    // ---------- the executor ----------

    /** What is still to be taken back by this run, the latest first (agentStart). */
    public static function items(array $run): array
    {
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'tool' => $r['tool'], 'object' => (int)$r['object_id'], 'beforeKey' => $r['before_key'],
            'result' => json_decode((string)$r['result'], true) ?: null, 'wanted' => (object)(json_decode((string)$r['wanted'], true) ?: [])], array_values(array_reverse(self::left($run))));
    }

    /** Changes of the answer this run has not told of yet. A failure told by this very run is not tried again by it. */
    private static function left(array $run): array
    {
        return array_filter(RunActions::ofMessages((int)$run['chat_id'], [(int)$run['message_id']])[(int)$run['message_id']] ?? [],
            static fn(array $r): bool => self::why($r) === null && ((int)$r['back_run_id'] !== (int)$run['id'] || $r['back_state'] === 'doing'));
    }

    /** agentBack: may these changes — of one record — be taken back now? The stop, the site and the employee's right are looked at anew. */
    public static function begin(array $run, array $chat, array $data): array
    {
        if ($run['cancel_requested_at']) {
            return ['decision' => 'no', 'cancel' => true];
        }
        $rows = self::told($run, $data['items'] ?? null);
        $site = RunTargets::issued((int)$run['id']);
        if (($refusal = self::siteRefusal($chat, $rows, (string)($site['url'] ?? ''))) !== null) {
            return ['decision' => 'no', 'reason' => $refusal];
        }
        Yii::$app->db->createCommand()->update(RunActions::TABLE, ['back_state' => 'doing', 'back_run_id' => $run['id']], ['id' => array_column($rows, 'id')])->execute();
        ChatApi::event($run, 'step', 'Возвращаю: ' . $rows[0]['title'] . (count($rows) > 1 ? ' и ещё ' . (count($rows) - 1) : ''));
        return ['decision' => 'do'];
    }

    /** agentBacked: items [{id, state done|partial|changed|failed, reason}], path — where the page is now. The first word on each stays. */
    public static function end(array $run, array $data): array
    {
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $path = is_string($data['path'] ?? null) && RunActions::path($data['path']) ? $data['path'] : null;
        foreach ($items as $item) {
            $state = is_array($item) ? ($item['state'] ?? null) : null;
            if (!in_array($state, ['done', 'partial', 'changed', 'failed'], true) || !is_int($item['id'] ?? null)) {
                throw new BadRequestHttpException();
            }
            $reason = is_string($item['reason'] ?? null) && trim($item['reason']) !== '' ? mb_substr(trim($item['reason']), 0, 1000) : null;
            Yii::$app->db->createCommand()->update(RunActions::TABLE, ['back_state' => $state, 'back_reason' => $state === 'done' ? null : $reason] + ($path !== null ? ['path' => $path] : []),
                ['id' => $item['id'], 'chat_id' => $run['chat_id'], 'back_run_id' => $run['id'], 'back_state' => 'doing'])->execute();
        }
        return ['saved' => true];
    }

    /** The changes named by the executor: only those left to this very run. */
    private static function told(array $run, $ids): array
    {
        $left = array_column(self::left($run), null, 'id');
        if (!is_array($ids) || !$ids || count($ids) > RunActions::LIMIT) {
            throw new BadRequestHttpException();
        }
        return array_map(static fn($id): array => (is_int($id) ? $left[$id] ?? null : null) ?? throw new BadRequestHttpException(), array_values($ids));
    }

    /**
     * The end of the run, whatever way it ended (ChatApi::finish): no message, no units. A record begun and not told of is open again,
     * $text is kept for the window: why the whole thing broke off.
     */
    public static function finish(array $run, string $status, string $text): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->update(RunActions::TABLE, ['back_state' => 'failed', 'back_reason' => 'Возврат прервался, повторите его.'], ['back_run_id' => $run['id'], 'back_state' => 'doing'])->execute();
        RunTargets::withdraw((int)$run['id']);
        if ($status === 'succeeded' && (new Query())->from(RunActions::TABLE)->where(['back_run_id' => $run['id'], 'back_state' => 'done'])->exists()
            && ($project = (int)(new Query())->from(ChatApi::CHAT)->where(['id' => $run['chat_id']])->select('ai_project_id')->scalar())) {
            RunWork::get()->reverted($project, (int)$run['message_id']);
        }
        $state = json_decode((string)$run['state'], true) ?: [];
        // Words of the ordinary runs («поручение не выполнено…») are not about this one.
        $text = str_contains($text, 'оручени') ? ($status === 'canceled' ? '' : 'Возврат не закончен: SkeekS AI сейчас недоступен или занят. Повторите позже.') : $text;
        $ended = trim($text) !== '' ? mb_substr(trim($text), 0, 500) : ['canceled' => 'Возврат остановлен.', 'failed' => 'Возврат не закончен, повторите его.'][$status] ?? null;
        $db->createCommand()->update(ChatApi::RUN, ['status' => $status, 'state' => json_encode((object)($state + ['ended' => $ended]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'units' => 0,
            'updated_at' => time(), 'finished_at' => time()], ['id' => $run['id']])->execute();
        $db->createCommand()->update(ChatApi::CHAT, ['updated_at' => time()], ['id' => $run['chat_id']])->execute();
        ChatApi::event($run, $status, ['succeeded' => 'Готово.', 'failed' => 'Ошибка.', 'canceled' => 'Остановлено.'][$status] ?? $status);
    }

    // ---------- the engine ----------

    /** What has been taken back in the chat, for every session of its engine: the last hundred (agentStart, `siteReverted`). */
    public static function toldEngine(int $chat): array
    {
        $rows = (new Query())->from(RunActions::TABLE)->where(['chat_id' => $chat, 'back_state' => ['done', 'partial']])->orderBy(['back_run_id' => SORT_DESC, 'id' => SORT_DESC])->limit(100)->all();
        return array_map(static fn(array $r): array => array_filter(['run' => (int)$r['back_run_id'], 'title' => $r['title'], 'path' => $r['path'], 'number' => (int)$r['object_id'] ?: null, 'state' => $r['back_state'],
            'hidden' => $r['way'] === 'hide', 'reason' => $r['back_reason']], static fn($v): bool => $v !== null), array_reverse($rows));
    }
}
