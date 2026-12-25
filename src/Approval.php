<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;

/**
 * How the changes of a chat are confirmed (platform-plan crm/ai-approval.md; step З8-1): «Спрашивать разрешение» — every change
 * waits for the button, as always; «Подтверждать за меня» (AUTO) — ordinary changes of the project's site are done inside the
 * run (RunActions decides on each), the CRM is closed to such a run.
 *
 * The mode belongs to one chat and one site. It is in force only while the project still has that very site (of()), whatever
 * way it was lost; where the site is taken away or the chat moves, the mark is removed too. A run keeps the mode it was made in,
 * and before every change the chat is asked again.
 *
 * The whole thing is behind params `cmsAi.siteApproval` (true), off by default.
 */
final class Approval
{
    public const ASK = 'ask';
    public const AUTO = 'auto';

    public static function enabled(): bool
    {
        return (Yii::$app->params['cmsAi']['siteApproval'] ?? false) === true;
    }

    /** Is «Подтверждать за меня» in force in the chat now; $chat — its row, fresh. */
    public static function of(array $chat): bool
    {
        if (($chat['approval'] ?? null) !== self::AUTO || !self::enabled()) {
            return false;
        }
        // Given for one run («Собрать сайт» of the brief): over with it, however it has ended.
        if (!empty($chat['approval_run']) && !(new Query())->from(ChatApi::RUN)->where(['id' => $chat['approval_run'], 'status' => ChatApi::ACTIVE])->exists()) {
            return false;
        }
        $row = ProjectTargets::row((int)$chat['ai_project_id']);
        return $row && $row['kind'] . ':' . $row['record_id'] === $chat['approval_record'];
    }

    /** Was the run made in this mode. */
    public static function ofRun(array $run): bool
    {
        return ($run['approval'] ?? null) === self::AUTO;
    }

    /**
     * The choice for the window, null — nothing to choose (switched off, no site, a site closed to the employee in a chat that
     * asks anyway): `mode`; `site` — [name, url]; `refusal` — why it cannot be switched on now, null — it can.
     */
    public static function view(?array $chat, ?int $project): ?array
    {
        if (!self::enabled() || !$project) {
            return null;
        }
        $auto = $chat !== null && self::of($chat);
        $state = ProjectTargets::state($project, (int)Yii::$app->user->id);
        if ($state === null || ($state['info'] === null && !$auto)) {
            return null;
        }
        return ['mode' => $auto ? self::AUTO : self::ASK, 'site' => $state['info'] ? ['name' => $state['info']['name'], 'url' => $state['info']['url']] : null,
            'closed' => $state['closed'], 'refusal' => $auto ? null : self::refusal($chat, $state)]
            // Given for the run going now, not chosen for the chat.
            + ($auto && !empty($chat['approval_run']) ? ['once' => true] : []);
    }

    /** The owner of the chat chooses. Back to asking — always; the next change of a run going now will already ask. */
    public static function set(int $chatId, string $mode): array
    {
        if (!in_array($mode, [self::ASK, self::AUTO], true)) {
            throw new BadRequestHttpException();
        }
        if ($mode === self::AUTO) {
            ChatMove::settle(ChatApi::find($chatId));
            ChatApi::reconcile($chatId);
        }
        Yii::$app->db->transaction(static function () use ($chatId, $mode): void {
            ChatApi::find($chatId);
            ChatApi::lock($chatId);
            $chat = ChatApi::find($chatId);
            if ($mode === self::ASK) {
                self::write($chatId, null);
                return;
            }
            if (self::of($chat) && empty($chat['approval_run'])) {
                return;
            }
            ChatMove::ensureSettled($chat);
            Projects::ofChat($chat, Projects::EDIT, true);
            self::write($chatId, self::allow($chat, (int)$chat['ai_project_id']));
        });
        $chat = ChatApi::find($chatId);
        return ['approval' => self::view($chat, (int)$chat['ai_project_id'])];
    }

    /** The site the mode may be switched on for now, `quick_site:5`; $chat null — a chat being made with its first message. */
    public static function allow(?array $chat, int $project): string
    {
        $state = self::enabled() ? ProjectTargets::state($project, (int)Yii::$app->user->id) : null;
        if (($refusal = self::refusal($chat, $state)) !== null) {
            throw new ConflictHttpException($refusal);
        }
        return $state['kind'] . ':' . $state['record_id'];
    }

    private static function refusal(?array $chat, ?array $state): ?string
    {
        if ($state === null) {
            return 'Режим «Подтверждать за меня» работает только в чатах проекта, у которого есть сайт.';
        }
        if ($state['closed'] !== null) {
            return 'Сейчас режим не включить: ' . $state['closed'];
        }
        if ($chat !== null && ChatApi::working((int)$chat['id'])) {
            return 'В чате выполняется поручение. Режим можно включить, когда оно закончится.';
        }
        return !empty($chat['pending']) ? 'В чате ждёт подтверждения действие. Подтвердите или отклоните его, потом включайте режим.' : null;
    }

    /** Why an order cannot be taken in this mode now, null — it can: without its site such a run has nothing to do. */
    public static function closed(array $chat): ?string
    {
        $state = ProjectTargets::state((int)$chat['ai_project_id'], (int)$chat['owner_id']);
        $why = $state === null ? 'у проекта больше нет сайта.' : $state['closed'];
        return $why === null ? null : 'Сайт проекта закрыт: ' . $why . ' В режиме «Подтверждать за меня» помощник работает только с сайтом. Включите «Спрашивать разрешение», чтобы продолжить без него.';
    }

    /** The project has lost its site: its chats ask again. Another site needs a choice of its own. */
    public static function dropProject(int $project): void
    {
        Yii::$app->db->createCommand()->update(ChatApi::CHAT, ['approval' => null, 'approval_record' => null, 'approval_run' => null], ['and', ['ai_project_id' => $project], ['not', ['approval' => null]]])->execute();
    }

    /** @internal the mode for one run of a chat that asks (SiteBrief::build); of() ends it with the run, over() takes the mark away. */
    public static function once(int $chatId, string $record, int $run): void
    {
        self::write($chatId, $record, $run);
    }

    public static function over(array $run): void
    {
        Yii::$app->db->createCommand()->update(ChatApi::CHAT, ['approval' => null, 'approval_record' => null, 'approval_run' => null], ['id' => $run['chat_id'], 'approval_run' => $run['id']])->execute();
    }

    private static function write(int $chatId, ?string $record, ?int $run = null): void
    {
        Yii::$app->db->createCommand()->update(ChatApi::CHAT, ['approval' => $record === null ? null : self::AUTO, 'approval_record' => $record, 'approval_run' => $run], ['id' => $chatId])->execute();
    }
}
