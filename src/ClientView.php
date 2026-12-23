<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsDeal;
use Yii;
use yii\db\Query;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * The studio looks into a client's chats and files (platform-plan crm/ai-client.md, «Что видит студия»; owner 23.12.2026: at the
 * beginning — everything). Reading only: there is no method here that changes anything, and an employee's ordinary operations never
 * find a client's chat (Space).
 *
 * Two rights: the permission PERMISSION (administrators by default) and the service itself among those the employee sees. Every
 * opening is written before anything is given: who, when, which service, chat, project and file. Not written — not shown.
 */
final class ClientView
{
    public const PERMISSION = 'cmsAi/clientView';
    public const TABLE = '{{%cms_ai_client_view}}';
    public const PAGE = 50;

    public static function allowed(int $deal): bool
    {
        return !Space::isClient() && AiAccess::configured() && Yii::$app->has('user') && !Yii::$app->user->isGuest && Yii::$app->user->can(self::PERMISSION)
            && CmsDeal::find()->forManager(Yii::$app->user->identity)->andWhere([CmsDeal::tableName() . '.id' => $deal])->exists();
    }

    /** Chats and projects of the service, the latest first: `chats` [id, title, person, project, updatedAt], `total`, `projects` [id, name, state, owner]. */
    public static function chats(int $deal, int $offset = 0): array
    {
        self::open($deal, 'list');
        $query = (new Query())->from(['c' => ChatApi::CHAT])->leftJoin(['p' => Projects::TABLE], 'p.id = c.ai_project_id')->where(['c.space_deal_id' => $deal]);
        $total = (int)(clone $query)->count('c.id');
        $chats = $query->select(['c.id', 'c.title', 'c.owner_id', 'c.updated_at', 'c.ai_project_id', 'p.kind', 'p.name'])->orderBy(['c.updated_at' => SORT_DESC, 'c.id' => SORT_DESC])
            ->offset(max(0, $offset))->limit(self::PAGE)->all();
        $projects = (new Query())->from(Projects::TABLE)->where(['space_deal_id' => $deal, 'kind' => Projects::PROJECT])->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC])->all();
        $names = self::names(array_merge(array_column($chats, 'owner_id'), array_column($projects, 'owner_id')));
        return ['chats' => array_map(static fn(array $c): array => ['id' => (int)$c['id'], 'title' => (string)$c['title'], 'person' => $names[(int)$c['owner_id']] ?? null,
            'project' => $c['kind'] === Projects::PROJECT ? ['id' => (int)$c['ai_project_id'], 'name' => (string)$c['name']] : null, 'updatedAt' => (int)$c['updated_at']], $chats), 'total' => $total,
            'projects' => array_map(static fn(array $p): array => ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'state' => (string)$p['state'], 'owner' => $names[(int)$p['owner_id']] ?? null], $projects)];
    }

    /** The conversation: `history` [id, role, text, at], `files` — its attachments. */
    public static function chat(int $chatId): array
    {
        $chat = self::found(ChatApi::CHAT, $chatId);
        self::open((int)$chat['space_deal_id'], 'chat', $chat);
        return ['id' => $chatId, 'title' => (string)$chat['title'], 'person' => self::names([$chat['owner_id']])[(int)$chat['owner_id']] ?? null, 'project' => (int)$chat['ai_project_id'],
            'history' => array_map(static fn(array $m): array => ['id' => (int)$m['id'], 'role' => $m['role'], 'text' => $m['text'], 'at' => (int)$m['created_at']],
                (new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chatId])->orderBy('id')->all()),
            'files' => array_map(static fn(array $f): array => ['id' => (int)$f['id'], 'message' => (int)$f['message_id'], 'name' => $f['name'], 'size' => (int)$f['size'], 'kind' => $f['kind'] ?: 'file', 'expired' => ChatApi::expired($f)],
                (new Query())->from(['a' => ChatApi::ATTACHMENT])->innerJoin(['m' => ChatApi::MESSAGE], 'm.id = a.message_id')->where(['m.chat_id' => $chatId])->select('a.*')->orderBy('a.id')->all())];
    }

    /** An attachment of the conversation: [name, mime, inline, content]. */
    public static function attachment(int $chatId, int $fileId): array
    {
        $chat = self::found(ChatApi::CHAT, $chatId);
        $file = (new Query())->from(['a' => ChatApi::ATTACHMENT])->innerJoin(['m' => ChatApi::MESSAGE], 'm.id = a.message_id')->where(['m.chat_id' => $chatId, 'a.id' => $fileId])->select(['a.name', 'a.mime', 'a.store_key'])->one();
        self::open((int)$chat['space_deal_id'], 'attachment', $chat, $file ? (string)$file['name'] : null);
        if (!$file || $file['store_key'] === null) {
            throw new NotFoundHttpException('Файл недоступен.');
        }
        $mime = $file['mime'] ?: Workspace::mime((string)$file['name']);
        return ['name' => $file['name'], 'mime' => $mime, 'inline' => Workspace::inline($mime), 'content' => Workspace::stored((int)$chat['ai_project_id'], (string)$file['store_key'])];
    }

    /** Files of a chat's draft. */
    public static function draft(int $chatId): array
    {
        $chat = self::found(ChatApi::CHAT, $chatId);
        self::open((int)$chat['space_deal_id'], 'files', $chat);
        return Workspace::delivered($chatId) ? Workspace::peek((int)$chat['ai_project_id'], $chatId) : [];
    }

    /** Files of a project. */
    public static function files(int $projectId): array
    {
        $project = self::project($projectId);
        self::open((int)$project['space_deal_id'], 'files', null, null, $projectId);
        return $project['state'] === Projects::DELETED ? [] : Workspace::peek($projectId, null);
    }

    /** One file of a project or, with $chatId, of a chat's draft: [name, content, sha, kind]. */
    public static function read(?int $chatId, string $path, ?int $projectId = null): array
    {
        $path = Workspace::path($path);
        $chat = $chatId ? self::found(ChatApi::CHAT, $chatId) : null;
        $project = $chat ? (int)$chat['ai_project_id'] : (int)self::project((int)$projectId)['id'];
        self::open((int)($chat ?? self::project($project))['space_deal_id'], 'file', $chat, $path, $project);
        return Workspace::fetch($project, $chatId, $path);
    }

    /** Who opened what, the latest first: [user, name, what, chat, project, file, at]. Reading it is not an opening. */
    public static function journal(int $deal, int $limit = 100): array
    {
        self::ensure($deal);
        $rows = (new Query())->from(self::TABLE)->where(['cms_deal_id' => $deal])->orderBy(['id' => SORT_DESC])->limit(max(1, min(500, $limit)))->all();
        $names = self::names(array_column($rows, 'user_id'));
        return array_map(static fn(array $r): array => ['user' => (int)$r['user_id'], 'name' => $names[(int)$r['user_id']] ?? null, 'what' => $r['what'], 'chat' => $r['chat_id'] === null ? null : (int)$r['chat_id'],
            'project' => $r['ai_project_id'] === null ? null : (int)$r['ai_project_id'], 'file' => $r['name'], 'at' => (int)$r['created_at']], $rows);
    }

    // ---------- helpers ----------

    private static function ensure(int $deal): void
    {
        if (Space::isClient() || !AiAccess::configured()) {
            throw new NotFoundHttpException();
        }
        if (Yii::$app->user->isGuest || !Yii::$app->user->can(self::PERMISSION)) {
            throw new ForbiddenHttpException('Нет права смотреть переписку клиентов SkeekS AI.');
        }
        if (!self::allowed($deal)) {
            throw new NotFoundHttpException('Услуга не найдена.');
        }
    }

    /** The rights, then the line of the journal; the caller gives the content only after it. */
    private static function open(int $deal, string $what, ?array $chat = null, ?string $name = null, ?int $project = null): void
    {
        self::ensure($deal);
        Yii::$app->db->createCommand()->insert(self::TABLE, ['user_id' => (int)Yii::$app->user->id, 'cms_deal_id' => $deal, 'what' => $what, 'chat_id' => $chat ? (int)$chat['id'] : null,
            'ai_project_id' => $project ?? ($chat ? (int)$chat['ai_project_id'] : null), 'name' => $name === null ? null : mb_substr($name, 0, 1000), 'created_at' => time()])->execute();
    }

    /** A row of a client's; one of the studio and one that does not exist are the same 404, before any right is told. */
    private static function found(string $table, int $id): array
    {
        $row = Space::isClient() ? null : (new Query())->from($table)->where(['id' => $id])->andWhere(['not', ['space_deal_id' => null]])->one();
        if (!$row) {
            throw new NotFoundHttpException('Не найдено.');
        }
        return $row;
    }

    private static function project(int $id): array
    {
        $project = self::found(Projects::TABLE, $id);
        if ($project['kind'] !== Projects::PROJECT) {
            throw new NotFoundHttpException('Не найдено.');
        }
        return $project;
    }

    /** @return array<int,string> */
    private static function names(array $ids): array
    {
        return (new Query())->from('{{%cms_user}}')->where(['id' => array_values(array_unique(array_filter(array_map('intval', $ids))))])
            ->select(["COALESCE(NULLIF(TRIM(CONCAT_WS(' ', last_name, first_name)), ''), username)", 'id'])->indexBy('id')->column();
    }
}
