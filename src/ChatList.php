<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;

/**
 * Lists of the window (platform-plan crm/ai-projects.md, 3.1, 3.2; step П2): the employee's own chats by their projects —
 * for the column on the left, for the search and for the page of a project. The number of queries does not depend on how
 * many projects and chats there are; who sees which project is decided by Projects.
 *
 * Where a chat is shown. With an active project — under it. Of a project in the archive or in the trash — on that
 * project's page and in the search only, never among the chats without a project. Without a project — in «Недавние»,
 * and so is a chat whose project the employee has left (`closed`): its text is still his. A chat being moved is where
 * it is going.
 */
final class ChatList
{
    /** Chats of a project in the column on the left; the rest are on the project's page. */
    public const IN_PROJECT = 5;
    /** Chats without a project at first; the window asks for more. */
    public const RECENT = 30;
    public const PAGE = 50;
    /** Results of the search: chats and projects. */
    public const FOUND = 50;

    /**
     * The column on the left: `pinned`, `projects` (the ones worked in lately first; each with its last chats and their
     * number `total`), `recent` with `recentMore`, `closed` — how many projects lie in the archive and in the trash.
     */
    public static function sidebar(int $recent = self::RECENT): array
    {
        $scope = ChatApi::scope();
        $visible = Projects::visible();
        $projects = $closed = [];
        foreach ($visible as $id => $project) {
            if ($project['state'] === Projects::ACTIVE) {
                $projects[$id] = $project + ['total' => 0, 'more' => false, 'last' => 0, 'chats' => []];
            } else {
                $closed[$project['state']] = ($closed[$project['state']] ?? 0) + 1;
            }
        }
        $limit = max(1, min(2000, $recent));
        $pinned = $loose = [];
        $more = false;
        foreach (self::query($scope)->all() as $chat) {
            $place = self::place($chat, $visible);
            if ($place === null) {
                continue;
            }
            $project = &$projects[$place];
            if ($place) {
                $project['total']++;
                $project['last'] = max($project['last'], (int)$chat['updated_at']);
            }
            if ((int)$chat['is_pinned']) {
                $pinned[] = $chat;
            } elseif (!$place) {
                count($loose) < $limit ? $loose[] = $chat : $more = true;
            } elseif (count($project['chats']) < self::IN_PROJECT) {
                $project['chats'][] = $chat;
            } else {
                $project['more'] = true;
            }
            unset($project);
        }
        unset($projects[0]);
        // Projects an administrator only looks after come after those he works in.
        $rank = static fn(array $p): array => [$p['total'] || $p['role'] !== 'admin' ? 1 : 0, max($p['last'], $p['createdAt']), $p['id']];
        uasort($projects, static fn(array $a, array $b): int => $rank($b) <=> $rank($a));
        $working = self::working(array_merge($pinned, $loose, ...array_column($projects, 'chats')));
        $public = static fn(array $chats): array => array_map(static fn(array $c): array => self::info($c, $visible, $working), $chats);
        return [
            'pinned' => $public($pinned),
            'projects' => array_values(array_map(static fn(array $p): array => ['chats' => $public($p['chats'])] + array_diff_key($p, ['last' => 1]), $projects)),
            'recent' => $public($loose), 'recentMore' => $more,
            'closed' => ['archived' => $closed[Projects::ARCHIVED] ?? 0, 'deleted' => $closed[Projects::DELETED] ?? 0],
        ];
    }

    /** The search: projects by their names, chats by their titles and messages; closed projects and their chats as well. */
    public static function search(string $q): array
    {
        $scope = ChatApi::scope();
        $q = trim($q);
        if ($q === '' || mb_strlen($q) > 200) {
            throw new BadRequestHttpException('Введите от 1 до 200 символов.');
        }
        $visible = Projects::visible();
        $needle = mb_strtolower($q);
        $projects = array_values(array_filter($visible, static fn(array $p): bool => str_contains(mb_strtolower($p['name']), $needle)));
        $messages = (new Query())->select('m.id')->from(['m' => ChatApi::MESSAGE])->where('m.chat_id = c.id')->andWhere(['like', 'm.text', $q]);
        $chats = self::query($scope)->andWhere(['or', ['like', 'c.title', $q], ['exists', $messages]])->limit(self::FOUND + 1)->all();
        $more = count($chats) > self::FOUND;
        $chats = array_slice($chats, 0, self::FOUND);
        $working = self::working($chats);
        return ['projects' => array_slice($projects, 0, self::FOUND), 'chats' => array_map(static fn(array $c): array => self::info($c, $visible, $working), $chats),
            'more' => $more || count($projects) > self::FOUND];
    }

    /** The employee's own chats in a project, the latest first, by pages: `chats`, `total`, `more`. */
    public static function ofProject(int $id, int $offset = 0): array
    {
        $project = Projects::require($id);
        $query = self::query(ChatApi::scope())->andWhere(['or', ['c.move_project_id' => $id], ['c.move_project_id' => null, 'c.ai_project_id' => $id]]);
        $total = (int)(clone $query)->orderBy([])->count('c.id');
        $offset = max(0, $offset);
        $chats = $query->offset($offset)->limit(self::PAGE)->all();
        $working = self::working($chats);
        $visible = [$id => Projects::info($project)];
        return ['chats' => array_map(static fn(array $c): array => self::info($c, $visible, $working), $chats), 'total' => $total,
            'more' => $offset + count($chats) < $total];
    }

    private static function query(array $scope): Query
    {
        return (new Query())->from(['c' => ChatApi::CHAT])->leftJoin(['p' => Projects::TABLE], 'p.id = COALESCE(c.move_project_id, c.ai_project_id)')
            ->where(['c.owner_id' => $scope['owner_id'], 'c.site_id' => $scope['site_id'], 'c.space_deal_id' => $scope['space_deal_id']])
            ->select(['c.id', 'c.title', 'c.is_pinned', 'c.updated_at', 'c.workspace_changed', 'c.workspace_state', 'waiting' => '(c.pending IS NOT NULL)',
                'project' => 'p.id', 'kind' => 'p.kind', 'state' => 'p.state'])
            ->orderBy(['c.updated_at' => SORT_DESC, 'c.id' => SORT_DESC]);
    }

    /** Number of the active project the chat is shown under, 0 — «Недавние», null — not in the column. */
    private static function place(array $chat, array $visible): ?int
    {
        if ($chat['kind'] !== Projects::PROJECT) {
            return 0;
        }
        if ($chat['state'] !== Projects::ACTIVE) {
            return null;
        }
        return isset($visible[(int)$chat['project']]) ? (int)$chat['project'] : 0;
    }

    /** @return array<int,true> chats with a run going, in one query */
    private static function working(array $chats): array
    {
        $ids = array_map('intval', array_column($chats, 'id'));
        return $ids ? array_fill_keys(array_map('intval', (new Query())->from(ChatApi::RUN)->where(['chat_id' => $ids, 'status' => ChatApi::ACTIVE])
            ->select('chat_id')->distinct()->column()), true) : [];
    }

    private static function info(array $chat, array $visible, array $working): array
    {
        $project = $chat['kind'] === Projects::PROJECT ? ($visible[(int)$chat['project']] ?? null) : null;
        return ['id' => (int)$chat['id'], 'title' => (string)$chat['title'], 'pinned' => (bool)(int)$chat['is_pinned'], 'updatedAt' => (int)$chat['updated_at'],
            'project' => $project ? ['id' => $project['id'], 'name' => $project['name'], 'state' => $project['state']] : null,
            // The chat's project is not the employee's any more: only the text is left to him.
            'closed' => $chat['kind'] === Projects::PROJECT && $project === null,
            'working' => isset($working[(int)$chat['id']]), 'waiting' => (bool)(int)$chat['waiting'],
            'draft' => (int)$chat['workspace_changed'], 'removed' => $chat['workspace_state'] === 'removed'];
    }
}
