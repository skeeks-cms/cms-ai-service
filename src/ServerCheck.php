<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;

/**
 * How the executors are (Servers), when there are several: the job cms-ai.servers asks each every few minutes — does it answer, does it take our key, how full is its disk,
 * when was its last backup — and the administrators hear of a trouble once, and of a server that is back.
 *
 * Every trouble is told when it has lasted (a server — two checks in a row), and again only after it was gone. What an executor of an older version does not tell (the
 * backup, before 1.28) is not known and not a trouble.
 */
final class ServerCheck
{
    public const JOB_TYPE = 'cms-ai.servers';
    public const KIND = 'cms-ai.server';
    public const INTERVAL = 300;
    /** Copies are made every hour; one is late after so many seconds. */
    public const BACKUP_LATE = 6 * 3600;
    private const WAIT = 10;

    /** @return array<string,string> code => ok, busy, silent, key, off */
    public static function run(?int $now = null): array
    {
        $result = [];
        foreach (Servers::installed() ? array_keys(Servers::all()) : [] as $code) {
            $result[$code] = self::check($code, $now ?? time());
        }
        return $result;
    }

    private static function check(string $code, int $now): string
    {
        $db = Yii::$app->db;
        $db->createCommand('INSERT IGNORE INTO ' . Servers::TABLE . ' (code) VALUES (:c)', [':c' => $code])->execute();
        if (Servers::base($code) === '') {
            $db->createCommand()->update(Servers::TABLE, ['checked_at' => $now, 'failed_since' => new \yii\db\Expression('IF(failed_since > 0, failed_since, :n)', [':n' => $now])], ['code' => $code])->execute();
            self::tell($code, ['off'], $now);
            return 'off';
        }
        // The silence somebody else has met is no answer of the check: it looks for itself.
        $db->createCommand()->update(Servers::TABLE, ['silent_until' => 0], ['code' => $code])->execute();
        [$status, $ready] = ExecutorClient::json('GET', '/health/ready', null, [], self::WAIT, $code);
        // A busy executor also returns a valid readiness report (503).
        if (!in_array($status, [200, 503], true) || !is_string($ready['status'] ?? null) || $ready['status'] === '') {
            return self::missed($code, $now);
        }
        // Only the executor's explicit denial establishes that the bridge key was refused.
        [$known, $probe] = ExecutorClient::json('GET', '/runs/1', null, [], self::WAIT, $code);
        $key = $known === 200 && is_string($probe['state'] ?? null) && $probe['state'] !== '';
        if (!$key && !($known === 403 && ($probe['error'] ?? null) === 'Нет доступа.')) {
            return self::missed($code, $now);
        }
        $int = static fn($value): ?int => is_numeric($value) ? (int)$value : null;
        $facts = ['status' => mb_substr($ready['status'], 0, 20), 'version' => mb_substr((string)($ready['code']['version'] ?? ''), 0, 20), 'runs' => $int($ready['runs'] ?? null), 'most' => $int($ready['maxConcurrent'] ?? null),
            'disk' => is_numeric($ready['disk']['percent'] ?? null) ? round((float)$ready['disk']['percent'], 1) : null, 'diskLimit' => $int($ready['disk']['limit'] ?? null), 'images' => str_starts_with((string)($ready['images'] ?? ''), 'готово')];
        if (array_key_exists('backup', $ready)) {
            $facts['backup'] = is_array($ready['backup']) && !empty($ready['backup']['ok']) ? (int)$int($ready['backup']['at'] ?? 0) : 0;
        }
        if (is_array($ready['tools'] ?? null)) {
            // Programs of the ordinary set the engines do not find there: the same request must work on every server.
            $facts['noTools'] = array_slice(array_map(static fn($name): string => mb_substr((string)$name, 0, 40), array_keys(array_filter($ready['tools'], static fn($found): bool => $found === false))), 0, 20);
        }
        $db->createCommand()->update(Servers::TABLE, ['checked_at' => $now, 'facts' => json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]
            // A server that does not take our key can do nothing for us: no new services there.
            + ($key ? ['answered_at' => $now, 'failed_since' => 0] : ['answered_at' => 0, 'failed_since' => new \yii\db\Expression('IF(failed_since > 0, failed_since, :n)', [':n' => $now])]), ['code' => $code])->execute();
        self::tell($code, array_keys(array_filter(['key' => !$key, 'disk' => in_array(Servers::disk(['facts' => $facts]), ['near', 'full'], true),
            'tools' => !empty($facts['noTools']), 'backup' => isset($facts['backup']) && $facts['backup'] < $now - self::BACKUP_LATE])), $now);
        return $key ? ($ready['status'] === 'ready' ? 'ok' : 'busy') : 'key';
    }

    private static function missed(string $code, int $now): string
    {
        // Ordinary requests can set failed_since too. Count only consecutive monitoring polls.
        $state = Servers::states()[$code];
        $facts = $state['facts'];
        $repeat = ($facts['missedAt'] ?? null) === $state['checked_at'] && $now > $state['checked_at'];
        $facts['missedAt'] = $now;
        Yii::$app->db->createCommand()->update(Servers::TABLE, [
            'checked_at' => $now,
            'failed_since' => $repeat ? $state['failed_since'] : $now,
            'facts' => json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ], ['code' => $code])->execute();
        if ($repeat) {
            self::tell($code, ['down'], $now);
        }
        return 'silent';
    }

    /** Each trouble is told once until it is gone. */
    private static function tell(string $code, array $troubles, int $now): void
    {
        $state = Servers::states()[$code];
        $told = $state['told'];
        // Nothing is seen of the disk and the backup while the server is away: they are not gone.
        $away = array_intersect($troubles, ['down', 'off']) !== [];
        $keep = $away ? $told : array_values(array_intersect($told, $troubles));
        $new = array_values(array_diff($troubles, $told));
        Yii::$app->db->createCommand()->update(Servers::TABLE, ['told' => json_encode(array_values(array_unique(array_merge($keep, $troubles))))], ['code' => $code])->execute();
        $name = 'сервер «' . Servers::name($code) . '»';
        foreach ($new as $trouble) {
            self::send($code . ':' . $trouble . ':' . $now, match ($trouble) {
                'down' => "SkeekS AI: $name не отвечает с " . UnitAccount::format('d.m H:i', $state['failed_since']) . '.',
                'off' => "SkeekS AI: к серверу «" . Servers::name($code) . '» нельзя обратиться: проверьте его адрес и файл ключа в настройках.',
                'key' => "SkeekS AI: $name не принимает наш ключ связи. Проверьте настройки подключения.",
                'disk' => "SkeekS AI: на сервере «" . Servers::name($code) . '» занято ' . str_replace('.', ',', (string)$state['facts']['disk']) . ' % диска, на ' . $state['facts']['diskLimit'] . ' % он перестанет принимать поручения.',
                'tools' => "SkeekS AI: на сервере «" . Servers::name($code) . '» нет программ обычного набора: ' . implode(', ', $state['facts']['noTools']) . '. Их ставит ops/install.sh исполнителя.',
                'backup' => "SkeekS AI: у сервера «" . Servers::name($code) . '» ' . (($state['facts']['backup'] ?? 0) > 0 ? 'последняя резервная копия сделана ' . UnitAccount::format('d.m H:i', $state['facts']['backup']) . '.' : 'нет резервных копий.'),
            });
        }
        if (!$away && !in_array('key', $troubles, true) && array_intersect($told, ['down', 'off', 'key'])) {
            self::send($code . ':back:' . $now, "SkeekS AI: $name снова отвечает.");
        }
    }

    /** A new service has nowhere to go: once an hour. */
    public static function tellFull(?string $country = null): void
    {
        self::send('full:' . $country . ':' . intdiv(time(), 3600), 'SkeekS AI: новую услугу негде разместить' . ($country === null ? '' : ' (страна: ' . Servers::countryName($country) . ')') . '. Ни один сервер, принимающий новые услуги, не отвечает или не имеет места. Клиент видит «Начнём чуть позже».');
    }

    /** @internal of this package: to the administrators, once for a key. */
    public static function send(string $key, string $text): void
    {
        if (!Yii::$app->has('notifications')) {
            return;
        }
        try {
            $ids = EngineLimits::administrators();
            $ids && Yii::$app->notifications->notify($ids, self::KIND, ['name' => $text, 'eventKey' => self::KIND . ':' . $key]);
        } catch (\Throwable $e) {
            Yii::error($e, self::class);
        }
    }
}
