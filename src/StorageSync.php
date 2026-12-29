<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;

/**
 * The daily reconciliation of SkeekS AI storage (technical project crm/ai-workspaces.md, sections 3.4 and 4.2; step
 * З1в-6), run by the cms-job type `cms-ai.storage` (StorageJobHandler) from the cmsAgent schedule. For the whole
 * installation:
 *
 * 1. screenshots past their expiry date (cms_ai_attachment.expires_at, set from the executor's screenshotDays) lose
 *    their store key — the chat shows «Снимок удалён по сроку хранения»;
 * 2. for every project with working folders: the pointer cms_ai_workspace_file is brought to the executor's full list
 *    of the project (what differed is written to the journal); a list older than a change written meanwhile is not
 *    applied (the row lock of Workspace::reconcile);
 * 3. the executor cleans the project's store by the list of live keys (attachments of messages, answer files,
 *    screenshots not expired). The executor removes an object only when two cleanups at least a day apart did not
 *    list it, so a wrong list removes nothing;
 * 4. usage, quota, the last backup and archived drafts are kept on cms_ai_workspace and cms_ai_chat;
 * 5. moves of chats to another project left unfinished are finished (ChatMove);
 * 6. life cycle (step З1в-7): a project whose site was deleted goes to the executor's trash (its chats «without
 *    files»), comes back when the site exists again within the term. A disabled site (is_active = 0) keeps its files:
 *    it may stay disabled longer than the trash term and be enabled again (owner decision 20.12.2026); it is
 *    reconciled like an active one. Trash entries the executor removed
 *    by their term become «purged»; 30 days after a site was deleted (and nothing of it is left in the trash) its
 *    chats and records are removed (owner decision 6: a removed quick site); drafts of chats that no longer exist in
 *    the CRM are given back to the executor (it keeps them a few days, then removes them).
 *
 * Projects are the ones with a working folder record, a chat (so attachments alone count) or a trash entry, hidden ones
 * (chats without a project) included; a project in the trash is skipped: its files lie in the executor's trash.
 * Nothing here waits for or stops a run: the executor serves these requests under its own locks; a draft that is
 * busy is simply not archived. The executor unreachable — nothing more of that server is touched in this pass; projects of the other servers go on (Servers).
 */
final class StorageSync
{
    public const JOB_TYPE = 'cms-ai.storage';
    public const LOG = 'skeeks-ai.storage';
    /** Chats of a deleted site stay this long after it was found deleted (and while its files are in the trash). */
    public const DELETED_SITE_DAYS = 30;

    /**
     * @param callable|null $log fn(string $level, string $message, array $context): the job's journal
     * @param callable|null $alive fn(): renews the job's lease between projects
     * @return array summary for the job result
     */
    public static function run(?callable $log = null, ?callable $alive = null): array
    {
        $say = static function (string $level, string $message, array $context = []) use ($log): void {
            $level === 'warning' ? Yii::warning($message . ' ' . json_encode($context, JSON_UNESCAPED_UNICODE), self::LOG)
                : Yii::info($message . ' ' . json_encode($context, JSON_UNESCAPED_UNICODE), self::LOG);
            if ($log) {
                $log($level, $message, $context);
            }
        };
        $summary = ['expired' => self::expireScreenshots(), 'projects' => 0, 'pointerFixed' => 0, 'removed' => 0, 'freedBytes' => 0, 'archived' => 0, 'skipped' => 0,
            'trashed' => 0, 'restored' => 0, 'chatsRemoved' => 0, 'orphanDrafts' => 0];
        if ($summary['expired']) {
            $say('info', 'Снимки экрана с истёкшим сроком хранения: ' . $summary['expired'], ['count' => $summary['expired']]);
        }
        $summary['expiredStates'] = RunActions::expire();
        $summary = RunWork::get()->sweep() + $summary;
        // Site keys of runs that are over and whose job was lost (RunTargets).
        if ($summary['siteKeys'] = RunTargets::sweep()) {
            $say('warning', 'Ключи сайтов не были отозваны вовремя — отзыв поставлен снова', ['runs' => $summary['siteKeys']]);
        }
        // Sites deleted past ProjectTargets::release(): their projects must not keep a dead one.
        if ($summary['goneSites'] = ProjectTargets::sweep()) {
            $say('info', 'Удалённые сайты сняты с проектов: ' . $summary['goneSites'], ['count' => $summary['goneSites']]);
        }
        // Entries the executor removed by their term (it never asks the CRM for that).
        $purgedBefore = (int)(new Query())->from(Workspace::TRASH)->where(['state' => 'purged'])->count();
        if (Workspace::syncTrash()) {
            $summary['purged'] = (int)(new Query())->from(Workspace::TRASH)->where(['state' => 'purged'])->count() - $purgedBefore;
        }
        $summary['chatsMoved'] = ChatMove::finishAll($say);
        $silent = [];
        foreach (self::projects() as $id) {
            $alive && $alive();
            $server = Servers::ofProject($id);
            if (isset($silent[$server]) || $server === Servers::NOWHERE) {
                continue;
            }
            $row = (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $id])->one() ?: null;
            $project = Projects::row($id);
            if (!$project) {
                // Never taken for a project of a deleted site: that would end in the removal of its files.
                $say('warning', 'У файлов SkeekS AI нет записи проекта — пропущены', ['project' => $id]);
                $summary['skipped']++;
                continue;
            }
            $siteState = self::siteState((int)$project['site_id']);
            if ($siteState !== 'active') {
                if (($row['state'] ?? null) !== $siteState && !self::trashForSite($id, $siteState, $say, $summary)) {
                    $silent[$server] = true;
                    continue;
                }
                if ($siteState === 'site_deleted') {
                    self::forgetDeletedSite($id, $say, $summary);
                }
                continue;
            }
            if (in_array($row['state'] ?? null, ['site_deleted', 'site_disabled'], true)) {
                self::siteBack($id, $say, $summary);
            }
            if ($project['state'] === Projects::DELETED) {
                self::finishDeletion($id, $say, $summary);
                continue;
            }

            [$status, $usage] = ExecutorClient::json('GET', '/workspaces/' . $id . '/usage?fresh=1', null, [], 120, $server);
            if ($status === 0 || $status === 503) {
                $say('warning', 'Исполнитель SkeekS AI недоступен — сверка остановлена, хранилище не убиралось', ['project' => $id, 'status' => $status]);
                $summary['unavailable'] = true;
                $silent[$server] = true;
                continue;
            }
            $usage = $status === 200 && is_array($usage) && isset($usage['used'], $usage['quota']) ? $usage : null;
            // A project with only attachments (no run reached the executor) gets no folder: only its store is cleaned.
            $folder = $row !== null || (int)($usage['parts']['repo'] ?? 0) > 0;
            $summary['projects']++;
            if ($folder) {
                // The project's row before the list: a change written meanwhile makes the list stale (Workspace::reconcile).
                $before = (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $id])->select(['main'])->one() ?: ['main' => null];
                [$status, $index] = ExecutorClient::json('GET', '/workspaces/' . $id . '/index', null, [], 120, $server);
                if ($status !== 200 || !is_array($index)) {
                    $say('warning', 'Список файлов проекта не получен', ['project' => $id, 'status' => $status, 'error' => mb_substr((string)($index['error'] ?? ''), 0, 200)]);
                    $summary['skipped']++;
                    continue;
                }
                $diff = Workspace::reconcile($id, is_array($index['files'] ?? null) ? $index['files'] : [], $index['main'] ?? null, $before);
                if ($diff === null) {
                    $say('info', 'Указатель проекта не сверялся: пока шла сверка, проект изменился', ['project' => $id]);
                } elseif ($diff['added'] || $diff['changed'] || $diff['removed']) {
                    $summary['pointerFixed']++;
                    $say('warning', 'Указатель файлов проекта расходился с папкой исполнителя и исправлен', ['project' => $id,
                        'added' => count($diff['added']), 'changed' => count($diff['changed']), 'removed' => count($diff['removed']),
                        'paths' => array_slice(array_merge($diff['added'], $diff['changed'], $diff['removed']), 0, 20)]);
                }
            }

            [$status, $swept] = ExecutorClient::json('POST', '/store/' . $id . '/sweep', ['keep' => self::liveObjects($id)], [], 120, $server);
            if ($status === 200 && is_array($swept)) {
                $summary['removed'] += (int)($swept['removed'] ?? 0);
                $summary['freedBytes'] += (int)($swept['freedBytes'] ?? 0);
                Yii::$app->db->createCommand()->update(Workspace::TABLE, ['swept_at' => time()], ['ai_project_id' => $id])->execute();
                if (!empty($swept['removed'])) {
                    $say('info', 'Хранилище проекта убрано', ['project' => $id, 'removed' => (int)$swept['removed'], 'freedBytes' => (int)$swept['freedBytes'], 'marked' => (int)($swept['marked'] ?? 0)]);
                }
            } else {
                $say('warning', 'Хранилище проекта не убрано', ['project' => $id, 'status' => $status]);
            }

            if ($folder) {
                [$status, $fresh] = ExecutorClient::json('GET', '/workspaces/' . $id . '/usage?fresh=1', null, [], 120, $server);
                $usage = $status === 200 && is_array($fresh) && isset($fresh['used'], $fresh['quota']) ? $fresh : $usage;
            }
            if ($usage !== null) {
                if ($folder) {
                    Workspace::keepUsage($id, $usage);
                }
                $chats = (array)($usage['chats'] ?? []);
                $summary['archived'] += self::draftStates($id, $chats);
                $summary['orphanDrafts'] += self::orphanDrafts($id, $chats, $say);
                if ((int)$usage['used'] > 0.9 * (int)$usage['quota']) {
                    $say('warning', 'Проект близок к пределу места', ['project' => $id, 'used' => (int)$usage['used'], 'quota' => (int)$usage['quota']]);
                }
            }
        }
        $say('info', 'Сверка хранения SkeekS AI закончена', $summary);
        return $summary;
    }

    /** Projects: a working folder record, a chat (attachments alone count — remark of the step З1в-6), a trash entry. */
    public static function projects(): array
    {
        $projects = array_merge(
            (new Query())->from(Workspace::TABLE)->select('ai_project_id')->column(),
            (new Query())->from(ChatApi::CHAT)->select('ai_project_id')->distinct()->column(),
            (new Query())->from(Workspace::TRASH)->where(['state' => 'trashed'])->select('ai_project_id')->distinct()->column(),
            // Projects of a deleted site without anything of their own: their records go with the others.
            (new Query())->from(['p' => Projects::TABLE])->leftJoin(['s' => '{{%cms_site}}'], 's.id = p.site_id')->where(['s.id' => null])->select('p.id')->column()
        );
        $projects = array_values(array_unique(array_map('intval', $projects)));
        sort($projects);
        return array_values(array_filter($projects, static fn(int $p) => $p > 0));
    }

    /**
     * active / site_deleted — the site a project belongs to, in cms_site. A disabled site (is_active = 0) is «active» here:
     * its files are never trashed, because the trash term ends in a final removal and a site may stay disabled longer
     * than that (owner decision 20.12.2026). The state «site_disabled» is only read: entries trashed with it before
     * this decision come back by siteBack.
     */
    public static function siteState(int $siteId): string
    {
        return (new Query())->from('{{%cms_site}}')->where(['id' => $siteId])->exists() ? 'active' : 'site_deleted';
    }

    /** The site is deleted: its project goes to the trash (or is only marked when it has no folder). */
    private static function trashForSite(int $id, string $state, callable $say, array &$summary): bool
    {
        try {
            $result = Workspace::moveToTrash($id, $state, null);
        } catch (\yii\web\HttpException $e) {
            if ($e->statusCode === 503) {
                $say('warning', 'Исполнитель SkeekS AI недоступен — сверка остановлена, хранилище не убиралось', ['project' => $id, 'status' => 503]);
                $summary['unavailable'] = true;
                return false;
            }
            // A busy project (a run is going) is moved at the next pass.
            $say('warning', 'Файлы проекта удалённого сайта не перенесены в корзину', ['project' => $id, 'error' => $e->getMessage()]);
            $summary['skipped']++;
            return true;
        }
        if ($result['state'] === 'trashed') {
            $summary['trashed']++;
            $say('warning', 'Сайт удалён — файлы проекта перенесены в корзину', ['project' => $id,
                'until' => date('Y-m-d', $result['trash']['until']), 'chats' => $result['trash']['chats']]);
        }
        return true;
    }

    /** A project deleted by an employee whose files did not get to the trash (the process was cut off in between). */
    private static function finishDeletion(int $id, callable $say, array &$summary): void
    {
        if (in_array(Projects::trashEntry($id)['state'] ?? null, ['trashed', 'purged'], true)) {
            return;
        }
        try {
            if (Workspace::moveToTrash($id, Projects::TRASH_REASON, null)['state'] === 'trashed') {
                $summary['trashed']++;
                $say('info', 'Файлы удалённого проекта перенесены в корзину', ['project' => $id]);
            }
        } catch (\yii\web\HttpException $e) {
            $say('warning', 'Файлы удалённого проекта не перенесены в корзину', ['project' => $id, 'error' => $e->getMessage()]);
        }
    }

    /** The site is active again: the project its deletion or disabling trashed comes back (unless a new one has files). */
    private static function siteBack(int $id, callable $say, array &$summary): void
    {
        $entry = (new Query())->from(Workspace::TRASH)->where(['ai_project_id' => $id, 'state' => 'trashed', 'reason' => ['site_deleted', 'site_disabled']])
            ->orderBy(['id' => SORT_DESC])->one();
        if ($entry) {
            try {
                Workspace::restoreEntry($entry, null);
                $summary['restored']++;
                $say('info', 'Сайт снова работает — файлы проекта возвращены из корзины', ['project' => $id]);
                return;
            } catch (\yii\web\HttpException $e) {
                $say('warning', 'Сайт снова работает, но файлы проекта из корзины не возвращены — их может вернуть администратор', ['project' => $id, 'error' => $e->getMessage()]);
            }
        }
        Workspace::markState($id, 'active');
    }

    /**
     * A deleted site, DELETED_SITE_DAYS after it was found deleted and with nothing of it left in the trash: its chats
     * (with messages, attachments, runs), the pointer, the project's row, rules and trash records are removed.
     */
    private static function forgetDeletedSite(int $id, callable $say, array &$summary): void
    {
        $row = (new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $id])->one();
        if (!$row || ($row['state'] ?? '') !== 'site_deleted' || (int)$row['state_at'] > time() - self::DELETED_SITE_DAYS * 86400
            || (new Query())->from(Workspace::TRASH)->where(['ai_project_id' => $id, 'state' => 'trashed'])->exists()) {
            return;
        }
        $db = Yii::$app->db;
        $chats = (new Query())->from(ChatApi::CHAT)->where(['ai_project_id' => $id])->select('id')->column();
        $db->transaction(static function () use ($db, $id, $chats) {
            foreach ($chats as $chatId) {
                ChatApi::remove((int)$chatId);
            }
            $db->createCommand()->delete(Workspace::FILE, ['ai_project_id' => $id])->execute();
            $db->createCommand()->delete(Workspace::TRASH, ['ai_project_id' => $id])->execute();
            $db->createCommand()->delete(Workspace::TABLE, ['ai_project_id' => $id])->execute();
            $db->createCommand()->delete('{{%cms_ai_project_rules_edition}}', ['ai_project_id' => $id])->execute();
            RunWork::get()->forget($id);
            // Members and links go with the project (foreign keys).
            $db->createCommand()->delete(Projects::TABLE, ['id' => $id])->execute();
        });
        $summary['chatsRemoved'] += count($chats);
        $say('warning', 'Сайт удалён больше ' . self::DELETED_SITE_DAYS . ' дней назад — его чаты и записи SkeekS AI удалены', ['project' => $id, 'chats' => count($chats)]);
    }

    /** Drafts the executor keeps for chats that no longer exist in the CRM: given back (the executor removes them after its term). */
    private static function orphanDrafts(int $id, array $chats, callable $say): int
    {
        $ids = array_values(array_filter(array_map(static fn($c) => is_array($c) ? (int)($c['chat'] ?? 0) : 0, $chats)));
        if (!$ids) {
            return 0;
        }
        $known = array_map('intval', (new Query())->from(ChatApi::CHAT)->where(['id' => $ids])->select('id')->column());
        $count = 0;
        foreach (array_diff($ids, $known) as $chatId) {
            if (Workspace::forgetChat($id, (int)$chatId)) {
                $count++;
            }
        }
        if ($count) {
            $say('info', 'Черновики удалённых чатов отданы исполнителю на удаление', ['project' => $id, 'chats' => $count]);
        }
        return $count;
    }

    /**
     * sha256 of every live object of the project's store: every attachment row that still has its key, and the former states of
     * the site kept for the way back (RunActions). Whatever keeps a key anywhere else must be added here, or it is cleaned away.
     */
    public static function liveObjects(int $id): array
    {
        $keys = (new Query())->from(ChatApi::ATTACHMENT)->where(['like', 'store_key', $id . '/%', false])->select('store_key')->distinct()->column();
        $live = [];
        foreach ($keys as $key) {
            if (Workspace::validKey($id, (string)$key)) {
                $live[] = substr((string)$key, strlen((string)$id) + 1);
            }
        }
        return array_values(array_unique(array_merge($live, RunActions::liveObjects($id))));
    }

    /** Screenshots past expires_at lose their key; their bytes go at the next cleanups of the store. */
    public static function expireScreenshots(): int
    {
        return Yii::$app->db->createCommand()->update(ChatApi::ATTACHMENT, ['store_key' => null],
            ['and', ['kind' => 'screenshot'], ['not', ['store_key' => null]], ['not', ['expires_at' => null]], ['<=', 'expires_at', time()]])->execute();
    }

    /** A draft the executor packed into its archive: the chat's draft state «archived»; back to «active» once used. */
    private static function draftStates(int $id, array $chats): int
    {
        $archived = $active = [];
        foreach ($chats as $chat) {
            if (is_array($chat) && (int)($chat['chat'] ?? 0) > 0) {
                ($chat['state'] ?? '') === 'archived' ? $archived[] = (int)$chat['chat'] : $active[] = (int)$chat['chat'];
            }
        }
        $db = Yii::$app->db;
        $count = $archived ? $db->createCommand()->update(ChatApi::CHAT, ['workspace_state' => 'archived'],
            ['and', ['id' => $archived, 'ai_project_id' => $id], ['or', ['workspace_state' => null], ['!=', 'workspace_state', 'archived']]])->execute() : 0;
        if ($active) {
            $db->createCommand()->update(ChatApi::CHAT, ['workspace_state' => 'active'], ['id' => $active, 'ai_project_id' => $id, 'workspace_state' => 'archived'])->execute();
        }
        return $count;
    }
}
