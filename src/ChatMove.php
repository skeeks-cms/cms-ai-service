<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\ConflictHttpException;
use yii\web\HttpException;

/**
 * A chat goes to another project (platform-plan crm/ai-projects.md, 5.3 and 7.4; step П1): its draft, the sessions of its
 * engines and its attachments are moved by the executor (`POST /workspaces/{from}/chats/{chat}/move`), then the records
 * follow in one transaction.
 *
 * Until the executor has done it the chat stays in its former project (`ai_project_id`), with that project's rights, and
 * `move_project_id` says where it is going: such a chat takes no new runs and no changes of its draft. The executor's
 * operation is repeatable, so an answer lost on the way or a crash is finished by the same call again — at the chat's
 * next use (settle in ChatApi and Workspace) or by the daily reconciliation. A clear refusal (no room, a busy chat)
 * leaves everything as it was. The migration of the former CRM projects only sets `move_project_id`.
 */
final class ChatMove
{
    private const LATER = 'Перенос чата в проект ещё не закончен: исполнитель SkeekS AI сейчас недоступен. Перенос завершится сам, как только он ответит; пока файлы и новые поручения этого чата недоступны.';

    /**
     * «Перенести в проект…»: $projectId null — out of the project, to the chats without one. The employee's own chat, both
     * projects open to him. Returns ['state' => moved|same|moving, 'replaced' => files that replaced, in the draft only, a
     * file of the same name of the new project, 'aside' => [path => where it lies now], 'notDeleted' => deletions not repeated].
     */
    public static function start(int $chatId, ?int $projectId): array
    {
        $chat = ChatApi::find($chatId);
        $to = $projectId !== null ? (int)Projects::require($projectId, Projects::EDIT)['id'] : Projects::personal((int)$chat['site_id'], (int)$chat['owner_id'], Space::of($chat));
        $from = Projects::ofChat($chat);
        if ($from['state'] === Projects::DELETED) {
            throw new ConflictHttpException('Проект этого чата в корзине. Верните проект, потом переносите чат.');
        }
        ChatApi::reconcile($chatId);
        $db = Yii::$app->db;
        $state = $db->transaction(static function () use ($db, $chatId, $to, $projectId): string {
            ChatApi::lock($chatId);
            $chat = ChatApi::find($chatId);
            if ((int)($chat['move_project_id'] ?? 0)) {
                if ((int)$chat['move_project_id'] === $to) {
                    return 'moving';
                }
                throw new ConflictHttpException('Этот чат уже переносится в другой проект — дождитесь окончания.');
            }
            if ((int)$chat['ai_project_id'] === $to) {
                return 'same';
            }
            if (ChatApi::working($chatId)) {
                throw new ConflictHttpException('В этом чате выполняется поручение — перенести его можно после окончания.');
            }
            if (($chat['workspace_state'] ?? null) === 'removed') {
                throw new ConflictHttpException('Файлы этого чата удалены вместе с файлами проекта, перенести его нельзя. Начните новый чат.');
            }
            if ($projectId !== null) {
                Projects::require($to, Projects::EDIT, true);
            }
            $db->createCommand()->update(ChatApi::CHAT, ['move_project_id' => $to], ['id' => $chatId])->execute();
            return 'moving';
        });
        if ($state === 'same') {
            return ['state' => 'same'];
        }
        $report = [];
        try {
            self::settle(ChatApi::find($chatId), true, $report);
        } catch (HttpException $e) {
            if ($e->statusCode === 503 && $e->getMessage() === self::LATER) {
                return ['state' => 'moving', 'message' => self::LATER];
            }
            throw $e;
        }
        return ['state' => 'moved'] + $report;
    }

    /**
     * Finishes a move that has begun; returns the chat as it is now. Nothing to finish — the same chat. $cancel — a busy
     * chat gives the move up (the employee has just asked and sees why); otherwise it is tried again later.
     */
    public static function settle(array $chat, bool $cancel = false, array &$report = []): array
    {
        $id = (int)$chat['id'];
        if (!(int)($chat['move_project_id'] ?? 0)) {
            return $chat;
        }
        $db = Yii::$app->db;
        $name = 'cms-ai-chat-move-' . $id;
        // One mover at a time: the executor's «busy» for a second one must not be taken for a refusal of the first.
        if (!(int)$db->createCommand('SELECT GET_LOCK(:n, 0)', [':n' => $name])->queryScalar()) {
            throw new ConflictHttpException('Чат сейчас переносится в другой проект — повторите через минуту.');
        }
        try {
            $chat = self::fresh($id);
            $to = $chat ? (int)$chat['move_project_id'] : 0;
            if (!$to || ChatApi::working($id)) {
                return $chat ?: [];
            }
            $from = (int)$chat['ai_project_id'];
            $target = Projects::row($to);
            // A chat never leaves its space: start() finds both projects in it, this is the last look before the files go.
            if ($to === $from || ($chat['workspace_state'] ?? null) === 'removed' || !$target || $target['state'] === Projects::DELETED || Space::of($target) !== Space::of($chat)) {
                self::forget($id);
                return self::fresh($id);
            }
            $shas = array_values(array_unique(array_merge(self::objects($id, $from), RunActions::chatObjects($id, $from))));
            $draft = null;
            if ($shas || Workspace::delivered($id)) {
                [$status, $data] = ExecutorClient::json('POST', '/workspaces/' . $from . '/chats/' . $id . '/move',
                    ['project' => $to, 'user' => (int)$chat['owner_id'], 'attachments' => $shas], [], 120, Servers::ofProject($from));
                if ($status !== 200) {
                    if ($status === 0 || in_array($status, [500, 502, 504], true)) {
                        throw new HttpException(503, self::LATER);
                    }
                    if ($cancel || !in_array($status, [409, 503], true) || ($data['reason'] ?? '') === 'project') {
                        self::forget($id);
                    }
                    Workspace::answer($status, $data, 'Перенос чата');
                }
                $draft = is_array($data['draft'] ?? null) ? $data['draft'] : null;
                $list = static fn($value) => array_values(array_filter((array)$value, 'is_string'));
                $report = ['replaced' => $list($data['replaced'] ?? []), 'aside' => (object)array_filter((array)($data['aside'] ?? []), 'is_string'),
                    'notDeleted' => $list($data['notDeleted'] ?? [])];
            }
            $db->transaction(static function () use ($db, $id, $from, $to, $draft) {
                ChatApi::lock($id);
                $db->createCommand('UPDATE ' . ChatApi::ATTACHMENT . ' a INNER JOIN ' . ChatApi::MESSAGE . " m ON m.id = a.message_id
                    SET a.store_key = CONCAT(:to, '/', SUBSTRING_INDEX(a.store_key, '/', -1)) WHERE m.chat_id = :c AND a.store_key LIKE :from",
                    [':to' => $to, ':c' => $id, ':from' => $from . '/%'])->execute();
                RunActions::moved($id, $from, $to);
                // Both proposals were for the former project; the account is taken anew with the next run; another project asks
                // before every change, whatever site it has (Approval).
                $db->createCommand()->update(ChatApi::CHAT, ['ai_project_id' => $to, 'move_project_id' => null, 'transfer_proposal' => null, 'memory_proposal' => null, 'account_id' => null, 'approval' => null, 'approval_record' => null, 'approval_run' => null]
                    + Workspace::draftFields($draft), ['id' => $id])->execute();
            });
            return self::fresh($id);
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => $name])->execute();
        }
    }

    /** A chat on its way takes no runs and no changes: the refusal inside a transaction that settled it before. */
    public static function ensureSettled(array $chat): void
    {
        if ((int)($chat['move_project_id'] ?? 0)) {
            throw new ConflictHttpException('Чат переносится в другой проект — повторите через минуту.');
        }
    }

    /** Moves left unfinished, for the daily reconciliation: how many were finished. */
    public static function finishAll(callable $say): int
    {
        $done = 0;
        $silent = [];
        foreach ((new Query())->from(ChatApi::CHAT)->where(['not', ['move_project_id' => null]])->orderBy(['id' => SORT_ASC])->all() as $chat) {
            $server = Servers::ofProject((int)$chat['ai_project_id']);
            if (isset($silent[$server])) {
                continue;
            }
            try {
                $done += (int)(self::settle($chat)['ai_project_id'] ?? 0) === (int)$chat['move_project_id'] ? 1 : 0;
            } catch (HttpException $e) {
                $say('warning', 'Чат не перенесён в другой проект', ['chat' => (int)$chat['id'], 'error' => $e->getMessage()]);
                if ($e->getMessage() === self::LATER) {
                    // The rest of this server waits with it, another one is asked.
                    $silent[$server] = true;
                }
            }
        }
        return $done;
    }

    private static function forget(int $id): void
    {
        Yii::$app->db->createCommand()->update(ChatApi::CHAT, ['move_project_id' => null], ['id' => $id])->execute();
    }

    private static function fresh(int $id): ?array
    {
        return (new Query())->from(ChatApi::CHAT)->where(['id' => $id])->one() ?: null;
    }

    /** sha256 of everything the chat has in the store of its project. */
    public static function objects(int $chatId, int $project): array
    {
        $keys = (new Query())->from(['a' => ChatApi::ATTACHMENT])->innerJoin(['m' => ChatApi::MESSAGE], 'm.id = a.message_id')
            ->where(['m.chat_id' => $chatId])->andWhere(['not', ['a.store_key' => null]])->select('a.store_key')->distinct()->column();
        return array_values(array_map(static fn(string $key) => substr($key, strpos($key, '/') + 1),
            array_filter($keys, static fn($key) => Workspace::validKey($project, (string)$key))));
    }
}
