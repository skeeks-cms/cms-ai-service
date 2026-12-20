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
 * 4. usage, quota, the last backup and archived drafts are kept on cms_ai_workspace and cms_ai_chat.
 *
 * Nothing here waits for or stops a run: the executor serves these requests under its own locks; a draft that is
 * busy is simply not archived. The executor unreachable — the pass stops without cleaning anything.
 */
final class StorageSync
{
    public const JOB_TYPE = 'cms-ai.storage';
    public const LOG = 'skeeks-ai.storage';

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
        $summary = ['expired' => self::expireScreenshots(), 'projects' => 0, 'pointerFixed' => 0, 'removed' => 0, 'freedBytes' => 0, 'archived' => 0, 'skipped' => 0];
        if ($summary['expired']) {
            $say('info', 'Снимки экрана с истёкшим сроком хранения: ' . $summary['expired'], ['count' => $summary['expired']]);
        }
        foreach (self::projects() as $site) {
            $alive && $alive();
            // The project's row before the list: a change written meanwhile makes the list stale (Workspace::reconcile).
            $before = (new Query())->from(Workspace::TABLE)->where(['site_id' => $site])->select(['main'])->one() ?: ['main' => null];
            [$status, $index] = ExecutorClient::json('GET', '/workspaces/' . $site . '/index');
            if ($status === 0 || $status === 503) {
                $say('warning', 'Исполнитель SkeekS AI недоступен — сверка остановлена, хранилище не убиралось', ['site' => $site, 'status' => $status]);
                $summary['unavailable'] = true;
                break;
            }
            if ($status !== 200 || !is_array($index)) {
                $say('warning', 'Список файлов проекта не получен', ['site' => $site, 'status' => $status, 'error' => mb_substr((string)($index['error'] ?? ''), 0, 200)]);
                $summary['skipped']++;
                continue;
            }
            $summary['projects']++;
            $diff = Workspace::reconcile($site, is_array($index['files'] ?? null) ? $index['files'] : [], $index['main'] ?? null, $before);
            if ($diff === null) {
                $say('info', 'Указатель проекта не сверялся: пока шла сверка, проект изменился', ['site' => $site]);
            } elseif ($diff['added'] || $diff['changed'] || $diff['removed']) {
                $summary['pointerFixed']++;
                $say('warning', 'Указатель файлов проекта расходился с папкой исполнителя и исправлен', ['site' => $site,
                    'added' => count($diff['added']), 'changed' => count($diff['changed']), 'removed' => count($diff['removed']),
                    'paths' => array_slice(array_merge($diff['added'], $diff['changed'], $diff['removed']), 0, 20)]);
            }

            [$status, $swept] = ExecutorClient::json('POST', '/store/' . $site . '/sweep', ['keep' => self::liveObjects($site)]);
            if ($status === 200 && is_array($swept)) {
                $summary['removed'] += (int)($swept['removed'] ?? 0);
                $summary['freedBytes'] += (int)($swept['freedBytes'] ?? 0);
                Yii::$app->db->createCommand()->update(Workspace::TABLE, ['swept_at' => time()], ['site_id' => $site])->execute();
                if (!empty($swept['removed'])) {
                    $say('info', 'Хранилище проекта убрано', ['site' => $site, 'removed' => (int)$swept['removed'], 'freedBytes' => (int)$swept['freedBytes'], 'marked' => (int)($swept['marked'] ?? 0)]);
                }
            } else {
                $say('warning', 'Хранилище проекта не убрано', ['site' => $site, 'status' => $status]);
            }

            [$status, $usage] = ExecutorClient::json('GET', '/workspaces/' . $site . '/usage?fresh=1');
            if ($status === 200 && is_array($usage) && isset($usage['used'], $usage['quota'])) {
                Workspace::keepUsage($site, $usage);
                $summary['archived'] += self::draftStates($site, (array)($usage['chats'] ?? []));
                if ((int)$usage['used'] > 0.9 * (int)$usage['quota']) {
                    $say('warning', 'Проект близок к пределу места', ['site' => $site, 'used' => (int)$usage['used'], 'quota' => (int)$usage['quota']]);
                }
            }
        }
        $say('info', 'Сверка хранения SkeekS AI закончена', $summary);
        return $summary;
    }

    /** Projects with working folders: a kept pointer, or a chat whose run reached the executor. */
    public static function projects(): array
    {
        $sites = array_map('intval', (new Query())->from(Workspace::TABLE)->select('site_id')->column());
        $delivered = (new Query())->from(['c' => ChatApi::CHAT])->innerJoin(['r' => ChatApi::RUN], 'r.chat_id = c.id')
            ->where(['>', 'r.deliveries', 0])->select('c.site_id')->distinct()->column();
        $sites = array_values(array_unique(array_merge($sites, array_map('intval', $delivered))));
        sort($sites);
        return array_values(array_filter($sites, static fn(int $s) => $s > 0));
    }

    /** sha256 of every live object of the project's store: every attachment row that still has its key. */
    public static function liveObjects(int $site): array
    {
        $keys = (new Query())->from(ChatApi::ATTACHMENT)->where(['like', 'store_key', $site . '/%', false])->select('store_key')->distinct()->column();
        $live = [];
        foreach ($keys as $key) {
            if (Workspace::validKey($site, (string)$key)) {
                $live[] = substr((string)$key, strlen((string)$site) + 1);
            }
        }
        return $live;
    }

    /** Screenshots past expires_at lose their key; their bytes go at the next cleanups of the store. */
    public static function expireScreenshots(): int
    {
        return Yii::$app->db->createCommand()->update(ChatApi::ATTACHMENT, ['store_key' => null],
            ['and', ['kind' => 'screenshot'], ['not', ['store_key' => null]], ['not', ['expires_at' => null]], ['<=', 'expires_at', time()]])->execute();
    }

    /** A draft the executor packed into its archive: the chat's draft state «archived»; back to «active» once used. */
    private static function draftStates(int $site, array $chats): int
    {
        $archived = $active = [];
        foreach ($chats as $chat) {
            if (is_array($chat) && (int)($chat['chat'] ?? 0) > 0) {
                ($chat['state'] ?? '') === 'archived' ? $archived[] = (int)$chat['chat'] : $active[] = (int)$chat['chat'];
            }
        }
        $db = Yii::$app->db;
        $count = $archived ? $db->createCommand()->update(ChatApi::CHAT, ['workspace_state' => 'archived'],
            ['and', ['id' => $archived, 'site_id' => $site], ['or', ['workspace_state' => null], ['!=', 'workspace_state', 'archived']]])->execute() : 0;
        if ($active) {
            $db->createCommand()->update(ChatApi::CHAT, ['workspace_state' => 'active'], ['id' => $active, 'site_id' => $site, 'workspace_state' => 'archived'])->execute();
        }
        return $count;
    }
}
