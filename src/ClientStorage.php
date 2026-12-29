<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Query;
use yii\web\HttpException;

/**
 * The place of a client's service on the disk of the executor (owner, 29.12.2026): one number for all its projects, by the tariff (ClientTariff, `storage`, megabytes),
 * its own (the card of the service) or the usual one (`cmsAi.client.storage`); none of them — no bound but the executor's own of one project.
 *
 * What is taken only the executor knows: it writes the files, and runs of several projects grow at the same time. This side knows whose the projects are. So the service
 * NAMES the space — {id, limit, projects} — before every write it asks for and at the start of a run (agentStart.space), and the executor counts and refuses with 507
 * (skeeks-ai-runner, workspace/spaces.mjs). Every way to add a file goes through name(); a new one must too. An executor that does not know it answers 404 and works as before.
 *
 * Nothing is ever removed for the bound: a smaller tariff or a term that is over only stops adding. Trash is not counted as taken, but with it a service holds no more than twice
 * its limit. The last answer is kept on cms_ai_account for the times the executor does not answer.
 */
final class ClientStorage
{
    private const MB = 1048576;

    /** Megabytes the service may take, null — no bound. */
    public static function allowed(?array $account, ?int $now = null): ?int
    {
        $usual = Clients::params()['storage'] ?? null;
        return ClientTariff::number('storage', $account, is_numeric($usual) && (int)$usual > 0 ? (int)$usual : null, $now);
    }

    /** What the executor is told of the service; limit null — no bound (any more). Null — the studio. */
    public static function space(?int $deal): ?array
    {
        if (!$deal) {
            return null;
        }
        $limit = self::allowed(ClientTariff::account($deal));
        return ['id' => $deal, 'limit' => $limit === null ? null : $limit * self::MB,
            // Deleted ones too: their files are in the trash.
            'projects' => $limit === null ? [] : array_map('intval', (new Query())->from(Projects::TABLE)->where(['space_deal_id' => $deal])->select('id')->column())];
    }

    /** Before a write into the project: the executor learns whose it is and how much there may be. */
    public static function name(int $project): void
    {
        $deal = (int)(new Query())->from(Projects::TABLE)->where(['id' => $project])->select('space_deal_id')->scalar();
        $deal && self::ask($deal, 120);
    }

    /**
     * How much the service takes now; the last known when the executor does not answer (`stale`), null without a bound or when nothing is known.
     *
     * @return array{used:int,limit:int,trash:int,free:int,measuredAt:int,stale?:bool}|null
     */
    public static function state(?int $deal, int $wait = 10): ?array
    {
        if (!$deal) {
            return null;
        }
        $answer = self::ask($deal, $wait);
        if ($answer !== null) {
            return $answer ?: null;
        }
        $account = ClientTariff::account($deal);
        $limit = self::allowed($account);
        if ($limit === null || ($account['storage_used'] ?? null) === null) {
            return null;
        }
        return ['used' => (int)$account['storage_used'], 'limit' => $limit * self::MB, 'trash' => 0, 'free' => max(0, $limit * self::MB - (int)$account['storage_used']),
            'measuredAt' => (int)$account['storage_at'], 'stale' => true];
    }

    /** Before a new order: with no room left it would only be refused by the executor, after its place in the line. An executor that does not answer decides itself. */
    public static function ensure(?int $deal): void
    {
        $state = self::state($deal);
        if ($state !== null && empty($state['stale']) && $state['free'] < self::MB) {
            throw new HttpException(507, self::full($state));
        }
    }

    /** The same in the window before anything is written: asked from the executor only when the last answer was «full». */
    public static function refusal(?int $deal): ?string
    {
        $account = ClientTariff::account($deal);
        $limit = $account === null ? null : self::allowed($account);
        if ($limit === null || (int)($account['storage_used'] ?? 0) < ($limit - 1) * self::MB) {
            return null;
        }
        $state = self::state($deal, 5);
        return $state !== null && empty($state['stale']) && $state['free'] < self::MB ? self::full($state) : null;
    }

    public static function size(int $bytes): string
    {
        foreach (['ГБ' => 1073741824, 'МБ' => self::MB, 'КБ' => 1024] as $unit => $size) {
            if ($bytes >= $size) {
                $n = $bytes / $size;
                return str_replace('.', ',', (string)($n >= 10 ? round($n) : round($n, 1))) . ' ' . $unit;
            }
        }
        return $bytes . ' Б';
    }

    private static function full(array $state): string
    {
        if ($state['used'] < $state['limit'] - self::MB) {
            return 'Добавить файлы пока нельзя: в корзине ' . self::size($state['trash']) . ', вместе с занятым местом это предел.'
                . (!empty($state['trashUntil']) ? ' Корзина начнёт освобождаться ' . UnitAccount::format('d.m.Y', $state['trashUntil']) . '.' : '') . ' Открывать и скачивать файлы можно.';
        }
        return 'Место закончилось: занято ' . self::size($state['used']) . ' из ' . self::size($state['limit']) . ' на все проекты. Удалите ненужные чаты, файлы или проекты'
            . ' либо перейдите на тариф, где места больше. Открывать и скачивать файлы можно.';
    }

    /** The state, [] — no bound, null — the executor has not answered or does not know the question. */
    private static function ask(int $deal, int $wait): ?array
    {
        $space = self::space($deal);
        if ($space['limit'] === null) {
            return [];
        }
        [$status, $data] = ExecutorClient::json('PUT', '/spaces/' . $deal, ['limit' => $space['limit'], 'projects' => $space['projects']], [], $wait, Servers::ofDeal($deal));
        if ($status !== 200 || !isset($data['used'], $data['limit'])) {
            $status === 0 || Yii::warning("The place of the service $deal is not counted: the executor answered $status", __METHOD__);
            return null;
        }
        Yii::$app->db->createCommand()->update(UnitAccount::ACCOUNT, ['storage_used' => (int)$data['used'], 'storage_at' => time()], ['cms_deal_id' => $deal])->execute();
        return ['used' => (int)$data['used'], 'limit' => (int)$data['limit'], 'trash' => (int)($data['trash'] ?? 0), 'free' => (int)($data['free'] ?? 0), 'measuredAt' => time(),
            'trashUntil' => ($data['trashUntil'] ?? null) ? (int)floor($data['trashUntil'] / 1000) : null];
    }
}
