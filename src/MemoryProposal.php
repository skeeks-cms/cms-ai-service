<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Transaction;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\HttpException;

/**
 * A record for the project's memory proposed by the assistant (platform-plan crm/ai-client.md, «Запись в память проекта из чата»):
 * nothing changes until the person presses «Сохранить», in the mode «Подтверждать за меня» as well.
 *
 *     agentFinish.memoryProposal: {changes: [{section: instructions|skills, action: add|replace|remove, old?, text?}], note?}
 *
 * `old` is an exact passage of the section as it is now, met there once. accept() believes nothing: one bad change drops the whole proposal
 * (half of a thought is worse than none), the answer stays. One proposal per chat (cms_ai_chat.memory_proposal), a new one takes the place
 * of the former; a saved one stays as a word about it until the next.
 *
 * save() applies the changes to the text of that moment under the lock of the project's row, never to a snapshot: what others have
 * written stays, and when the passage is gone or met twice the save is refused and the card waits on. The right is that of
 * Projects::saveSettings (EDIT). The edition keeps who saved it and from which chat.
 */
final class MemoryProposal
{
    public const MAX_CHANGES = 5;
    public const MAX_TEXT = 4000;
    private const SECTIONS = ['instructions', 'skills'];
    /**
     * What a person would not see on the card: control characters but the line and the tab, zero-width and direction marks, tags of Unicode.
     * The joiner of emoji (200D) is visible in its result and stays.
     */
    private const HIDDEN = '/[\x{0}-\x{8}\x{B}-\x{1F}\x{7F}-\x{9F}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    // ---------- from the executor ----------

    /** May the assistant propose here (agentStart.memory): an ordinary project that can be changed. */
    public static function offered(array $chat): bool
    {
        $project = Projects::row((int)$chat['ai_project_id']);
        return $project !== null && $project['kind'] === Projects::PROJECT && $project['state'] === Projects::ACTIVE;
    }

    /** The proposal as it is kept, null — none or not to be believed. Never in the way of the answer. */
    public static function accept($raw, array $chat): ?array
    {
        if ($raw === null || !self::offered($chat)) {
            return null;
        }
        try {
            $changes = is_array($raw) ? ($raw['changes'] ?? null) : null;
            if (!is_array($changes) || !array_is_list($changes) || !$changes || count($changes) > self::MAX_CHANGES) {
                throw new BadRequestHttpException('changes');
            }
            $changes = array_map([self::class, 'change'], $changes);
            self::apply(ProjectRulesStore::get((int)$chat['ai_project_id']), $changes);
            $note = is_string($raw['note'] ?? null) && mb_check_encoding($raw['note'], 'UTF-8') ? $raw['note'] : '';
            return ['changes' => $changes, 'note' => mb_substr(trim((string)preg_replace(self::HIDDEN, '', $note)), 0, 500)];
        } catch (HttpException $e) {
            Yii::warning('SkeekS AI: a proposal for the memory of project ' . $chat['ai_project_id'] . ' was left out: ' . $e->getMessage(), self::class);
            return null;
        }
    }

    /** One change with its own fields only. */
    private static function change($raw): array
    {
        if (!is_array($raw) || !in_array($raw['section'] ?? null, self::SECTIONS, true) || !in_array($raw['action'] ?? null, ['add', 'replace', 'remove'], true)) {
            throw new BadRequestHttpException('section, action');
        }
        $change = ['section' => $raw['section'], 'action' => $raw['action']];
        // An empty field of the other kind says nothing; a filled one means that something else was meant.
        foreach (['old' => $change['action'] !== 'add', 'text' => $change['action'] !== 'remove'] as $field => $needed) {
            $value = $raw[$field] ?? null;
            if (!$needed) {
                if ($value !== null && $value !== '') {
                    throw new BadRequestHttpException($field);
                }
                continue;
            }
            $change[$field] = self::text($value);
        }
        return $change;
    }

    private static function text($value): string
    {
        return self::checked(is_string($value) ? str_replace("\r\n", "\n", $value) : $value);
    }

    private static function checked($value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || trim($value) === '') {
            throw new BadRequestHttpException('Запишите текст или нажмите «Не нужно».');
        }
        if (mb_strlen($value) > self::MAX_TEXT) {
            throw new BadRequestHttpException('Запись слишком длинная: не больше ' . self::MAX_TEXT . ' знаков.');
        }
        if (preg_match(self::HIDDEN, $value)) {
            throw new BadRequestHttpException('В тексте есть невидимые знаки. Наберите его заново.');
        }
        return $value;
    }

    /** Both sections with the changes: every `old` is looked for in the text before them, additions go to the end. */
    private static function apply(array $now, array $changes): array
    {
        $result = [];
        foreach (self::SECTIONS as $section) {
            if (!in_array($section, array_column($changes, 'section'), true)) {
                $result[$section] = (string)$now[$section];
                continue;
            }
            $text = str_replace("\r\n", "\n", (string)$now[$section]);
            $cuts = $added = [];
            foreach ($changes as $change) {
                if ($change['section'] !== $section) {
                    continue;
                }
                if ($change['action'] === 'add') {
                    $added[] = trim($change['text']);
                    if ($section === 'skills' && !preg_match('/^## [^\n]+\n\s*\S/u', trim($change['text']))) {
                        throw new BadRequestHttpException('Начните навык строкой «## Название», ниже запишите указания.');
                    }
                    continue;
                }
                $at = strpos($text, $change['old']);
                if ($at === false) {
                    throw new ConflictHttpException('Память проекта изменилась: текста, который нужно ' . ($change['action'] === 'remove' ? 'убрать' : 'заменить') . ', там больше нет. Попросите помощника предложить запись заново.');
                }
                if (strpos($text, $change['old'], $at + 1) !== false) {
                    throw new ConflictHttpException('Такой текст встречается в памяти проекта несколько раз, и непонятно, какой из них менять. Попросите помощника предложить запись заново или поправьте память сами.');
                }
                $cuts[$at] = $change;
            }
            ksort($cuts);
            $done = '';
            $from = 0;
            foreach ($cuts as $at => $change) {
                if ($at < $from) {
                    throw new ConflictHttpException('Изменения задевают один и тот же текст. Попросите помощника предложить запись заново.');
                }
                $done .= substr($text, $from, $at - $from) . ($change['text'] ?? '');
                $from = $at + strlen($change['old']);
                // A removed line goes with its end.
                if ($change['action'] === 'remove' && ($done === '' || str_ends_with($done, "\n")) && ($text[$from] ?? '') === "\n") {
                    $from++;
                }
            }
            $done = trim($done . substr($text, $from));
            foreach ($added as $piece) {
                $done .= ($done === '' ? '' : ($section === 'skills' ? "\n\n" : "\n")) . $piece;
            }
            if (mb_strlen($done) > ProjectRulesStore::MAX_LENGTH) {
                throw new BadRequestHttpException('В памяти проекта не хватает места: в каждом разделе не больше ' . ProjectRulesStore::MAX_LENGTH . ' знаков. Сократите её и сохраните запись ещё раз.');
            }
            if ($section === 'skills' && $done !== '' && !preg_match(ProjectRulesStore::SKILLS, $done)) {
                throw new BadRequestHttpException('Начните навык строкой «## Название», ниже запишите указания.');
            }
            $result[$section] = $done;
        }
        return $result;
    }

    // ---------- the person's decision ----------

    /**
     * «Сохранить»: exactly what the card shows. $texts — his own words instead of the proposed ones, by the number of the change. Pressed again —
     * the same answer and no second record.
     */
    public static function save(int $chatId, string $id, $texts = null): array
    {
        ChatMove::settle(ChatApi::find($chatId));
        Yii::$app->db->transaction(static function () use ($chatId, $id, $texts) {
            [$chat, $proposal] = self::own($chatId, $id);
            if (isset($proposal['saved'])) {
                return;
            }
            if (($chat['workspace_state'] ?? null) === 'removed') {
                throw new ConflictHttpException(Workspace::removedText($chat));
            }
            ChatMove::ensureSettled($chat);
            $project = (int)$chat['ai_project_id'];
            // Held from here: two people at once save one after the other, each over the text of the former.
            Projects::hold($project);
            $now = Projects::require($project, Projects::EDIT, true);
            $changes = self::edited($proposal['changes'], $texts);
            $user = (int)Yii::$app->user->id;
            $result = self::apply($now, $changes);
            $saved = ProjectRulesStore::save($project, $user, (int)$now['revision'], $result['instructions'], $result['skills'], $chatId);
            self::keep($chatId, ['changes' => $changes, 'saved' => ['revision' => $saved['revision'], 'user' => $user, 'at' => time()]] + $proposal);
        }, Transaction::READ_COMMITTED);
        return ['memoryProposal' => self::view(ChatApi::find($chatId))];
    }

    /** «Не нужно»: the card goes away, the memory stays as it is. */
    public static function dismiss(int $chatId, string $id): void
    {
        ChatApi::find($chatId);
        Yii::$app->db->transaction(static function () use ($chatId, $id) {
            [, $proposal] = self::own($chatId, $id);
            isset($proposal['saved']) || self::keep($chatId, null);
        });
    }

    /** The person's own chat, held, with the proposal of this number. */
    private static function own(int $chatId, string $id): array
    {
        ChatApi::lock($chatId);
        // A locking read: a plain one could show the row as it was before the wait.
        $row = Yii::$app->db->createCommand('SELECT memory_proposal FROM ' . ChatApi::CHAT . ' WHERE id = :id FOR UPDATE', [':id' => $chatId])->queryScalar();
        $proposal = json_decode((string)$row, true);
        if ($id === '' || !is_array($proposal) || !hash_equals((string)$proposal['id'], $id)) {
            throw new ConflictHttpException('Это предложение уже неактуально. Откройте чат заново.');
        }
        return [ChatApi::find($chatId), $proposal];
    }

    private static function edited(array $changes, $texts): array
    {
        if ($texts === null) {
            return $changes;
        }
        if (!is_array($texts) || array_diff_key($texts, $changes)) {
            throw new BadRequestHttpException('Некорректный запрос.');
        }
        foreach ($texts as $i => $text) {
            if ($text === null) {
                continue;
            }
            if (!isset($changes[$i]['text'])) {
                throw new BadRequestHttpException('Некорректный запрос.');
            }
            $changes[$i]['text'] = self::text($text);
        }
        return $changes;
    }

    public static function keep(int $chatId, ?array $proposal): void
    {
        Yii::$app->db->createCommand()->update(ChatApi::CHAT, ['memory_proposal' => $proposal === null ? null
            : json_encode($proposal, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)], ['id' => $chatId])->execute();
    }

    /** For the window: [id, messageId, changes, note, saved, canSave, reason — why it cannot be saved now]; null — nothing. */
    public static function view(array $chat): ?array
    {
        $proposal = json_decode((string)($chat['memory_proposal'] ?? ''), true);
        if (!is_array($proposal)) {
            return null;
        }
        $reason = null;
        try {
            Projects::require((int)$chat['ai_project_id'], Projects::EDIT);
        } catch (HttpException $e) {
            $reason = $e->getMessage();
        }
        return ['id' => (string)$proposal['id'], 'messageId' => (int)$proposal['messageId'], 'changes' => $proposal['changes'], 'note' => (string)$proposal['note'],
            'saved' => isset($proposal['saved']), 'canSave' => $reason === null, 'reason' => $reason];
    }
}
