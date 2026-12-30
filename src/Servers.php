<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Expression;
use yii\db\Query;
use yii\web\ConflictHttpException;
use yii\web\HttpException;

/**
 * Executors of this installation (platform-plan crm/ai-servers.md): a client's service lives on ONE of them, with all its projects, chats, attachments and runs.
 *
 * The first one is always there and is called MAIN: params cmsAi.executorUrl and cmsAi.bridgeKeyFile, as ever. It is the studio's: projects of employees, subscriptions,
 * talks with guests of a site. Others are added by name:
 *
 *     'cmsAi' => ['servers' => [
 *         'main' => ['name' => 'Студия', 'accepts' => false],        // only what differs; url and key are those of executorUrl and bridgeKeyFile
 *         'ru1' => [
 *             'country' => 'RU',                                     // where it stands, ISO 3166; a service never leaves its country by itself
 *             'gateway' => 'gw1',                                    // which gateway of models it goes through (Gateway); not given — keys or sign-ins of its own
 *             'name' => 'Россия', 'url' => 'https://…:18765', 'keyFile' => '@root/frontend/runtime/skeeks-ai-ru1.key',
 *             'engines' => ['claude-deepseek'],                      // connections it has; not given — all of cmsAi.engines
 *             'models' => ['deepseek-flash'],                        // models of them it has; not given — all
 *             'parallel' => 4,                                       // places for clients there; not given — cmsAi.client.parallel
 *             'accepts' => true,                                     // new services of clients are placed here; not given — true
 *         ],
 *     ]]
 *
 * Without `servers` nothing of this is seen: one server, no choice, no check, no word in the cards.
 *
 * Where a service lives is cms_ai_account.server: NULL — MAIN (also everything made before there was a choice), a code, NOWHERE — no server could take it yet. A run keeps
 * its own (cms_ai_run.server), NULL — MAIN. ofProject(), ofDeal() and ofRun() are the only ones who tell it; a code that is not in the settings (any more) is no
 * server at all and never turns into MAIN: its files are not there.
 *
 * Servers may stand in different countries. A new service is made in the country cmsAi.client.country and keeps it (cms_ai_account.country): when there is no room, it waits, it
 * does not go abroad — the client has agreed to where his files are. Only an employee chooses another country, while the service is empty.
 *
 * Every server has a key of its own. The key tells who asks the bridge (byKey), so two servers with one key are both closed. The data the CRM keeps for itself (keys of
 * runs) is encrypted by the key of MAIN, whatever server the run is on: RunCredentials::key().
 *
 * The state of a server (TABLE) is written by its check (ServerCheck) and by whoever could not reach it: for SILENT seconds after that nobody else waits for it, so one
 * dead machine does not hold the only worker of the queue. With one server there is nobody to protect and nothing is written.
 */
final class Servers
{
    public const MAIN = 'main';
    public const NOWHERE = '';
    public const TABLE = '{{%cms_ai_server}}';
    public const SILENT = 15;
    /** A server heard of longer ago takes no new services. */
    public const STALE = 3 * ServerCheck::INTERVAL;
    /** So many per cent before the executor's own bound of the disk it is «близко к порогу». */
    public const DISK_NEAR = 10;
    public const LATER = 'Начнём чуть позже: готовим для вас место. Попробуйте ещё раз через несколько минут, юниты не потрачены.';

    /** Countries a client may be told of by name; [what an employee sees, what a client is told]. */
    private const COUNTRIES = ['RU' => ['Россия', 'на сервере в России'], 'NL' => ['Нидерланды', 'на сервере в Нидерландах'], 'DE' => ['Германия', 'на сервере в Германии'], 'FI' => ['Финляндия', 'на сервере в Финляндии'], 'KZ' => ['Казахстан', 'на сервере в Казахстане'], 'BY' => ['Беларусь', 'на сервере в Беларуси']];
    private const CODE = '/^[a-z][a-z0-9-]{0,23}$/D';

    // ---------- the settings ----------

    /**
     * @return array<string,array{code:string,name:string,url:string,key:string,country:?string,gateway:?string,engines:?array,models:?array,parallel:?int,accepts:bool}> MAIN first
     */
    public static function all(): array
    {
        $given = Yii::$app->params['cmsAi']['servers'] ?? [];
        $given = is_array($given) ? $given : [];
        $result = [];
        foreach ([self::MAIN => $given[self::MAIN] ?? []] + $given as $code => $row) {
            if (!is_string($code) || !preg_match(self::CODE, $code) || !is_array($row)) {
                Yii::error('SkeekS AI: cmsAi.servers has a server without a proper name, it is left out.', self::class);
                continue;
            }
            $main = $code === self::MAIN;
            $result[$code] = [
                'code' => $code, 'name' => is_string($row['name'] ?? null) && $row['name'] !== '' ? $row['name'] : ($main ? 'Основной' : $code),
                'url' => $main ? AiAccess::executorUrl() : trim((string)($row['url'] ?? '')),
                'key' => $main ? AiAccess::bridgeKey() : self::readKey($row['keyFile'] ?? null),
                'engines' => is_array($row['engines'] ?? null) ? array_values(array_filter($row['engines'], 'is_string')) : null,
                'models' => is_array($row['models'] ?? null) ? array_values(array_filter($row['models'], 'is_string')) : null,
                'country' => self::country($row['country'] ?? null),
                'gateway' => is_string($row['gateway'] ?? null) && $row['gateway'] !== '' ? $row['gateway'] : null,
                'parallel' => is_int($row['parallel'] ?? null) && $row['parallel'] > 0 ? $row['parallel'] : null,
                'accepts' => ($row['accepts'] ?? true) === true,
            ];
        }
        // The key says who asks: one key for two would open the runs of each to the other.
        $keys = array_count_values(array_filter(array_column($result, 'key'), static fn(string $key): bool => $key !== ''));
        foreach ($result as $code => $server) {
            if ($code !== self::MAIN && ($keys[$server['key']] ?? 0) > 1) {
                Yii::error("SkeekS AI: the server $code has the key of another one, it is closed until it has its own.", self::class);
                $result[$code]['key'] = '';
            }
        }
        return $result;
    }

    public static function get(string $code): ?array
    {
        return self::all()[$code] ?? null;
    }

    /** Is there a choice at all, and are its tables here. */
    public static function many(): bool
    {
        $given = Yii::$app->params['cmsAi']['servers'] ?? null;
        // A managed main server keeps its country and admission checks after the last auxiliary server is removed.
        return is_array($given) && (array_diff_key($given, [self::MAIN => 1]) !== [] || !empty($given[self::MAIN]['gateway'])) && self::installed();
    }

    /** Code installed before its migration works with MAIN alone. */
    public static function installed(): bool
    {
        return Yii::$app->db->getTableSchema(self::TABLE) !== null;
    }

    /** Where the files of the server are, for a client who asks. Not said in the settings — nothing is guessed; the first server has always been in the Netherlands. */
    public static function place(string $code): string
    {
        $place = Yii::$app->params['cmsAi']['servers'][$code]['place'] ?? null;
        $country = self::get($code)['country'] ?? null;
        return is_string($place) && trim($place) !== '' ? trim($place) : (self::COUNTRIES[$country][1] ?? null) ?? ($code === self::MAIN ? 'на машине сервиса в Нидерландах' : 'на сервере сервиса, страну уточнят сотрудники SkeekS');
    }

    public static function name(string $code): string
    {
        return $code === self::NOWHERE ? 'Ещё не выбран' : (self::get($code)['name'] ?? 'Нет в настройках: ' . $code);
    }

    /** Base address of the executor, '' — it may not be asked: no such server, no key, or the key must not go there. */
    public static function base(string $code): string
    {
        if ($code === self::MAIN) {
            return AiAccess::executorBase();
        }
        $server = self::get($code);
        if ($server === null || $server['key'] === '') {
            return '';
        }
        if (($problem = AiAccess::executorTransportProblem($server['url'])) !== null) {
            Yii::error("SkeekS AI: the server $code: $problem", self::class);
            return '';
        }
        return rtrim($server['url'], '/');
    }

    /** The key of the server, for requests to it. */
    public static function key(string $code): string
    {
        $key = $code === self::MAIN ? RunCredentials::key() : (self::get($code)['key'] ?? '');
        if ($key === '') {
            throw new \RuntimeException('Подключение SkeekS AI не настроено.');
        }
        return $key;
    }

    /** Whose key it is, for the bridge; null — nobody's. */
    public static function byKey(string $presented): ?string
    {
        $found = null;
        foreach (self::all() as $code => $server) {
            if ($server['key'] !== '' && hash_equals($server['key'], $presented)) {
                $found = $code;
            }
        }
        return $found;
    }

    private static function country($value): ?string
    {
        return is_string($value) && preg_match('/^[A-Z]{2}$/D', $value) ? $value : null;
    }

    public static function countryName(?string $country): string
    {
        return $country === null ? 'не указана' : (self::COUNTRIES[$country][0] ?? $country);
    }

    /** Has the server such a connection and, when it is named, the model. */
    public static function has(string $code, string $engine, string $model = ''): bool
    {
        $server = self::get($code);
        return $server !== null && ($server['engines'] === null || in_array($engine, $server['engines'], true)) && ($model === '' || $server['models'] === null || in_array($model, $server['models'], true));
    }

    /** Places for clients on the server (ClientQueue). */
    public static function places(string $code): int
    {
        return max(1, self::get($code)['parallel'] ?? (int)(Clients::params()['parallel'] ?? RunJobHandler::CLIENT_RUNS));
    }

    private static function readKey($file): string
    {
        $path = is_string($file) && $file !== '' ? Yii::getAlias($file, false) : false;
        return $path && is_file($path) && is_readable($path) ? trim((string)file_get_contents($path)) : '';
    }

    // ---------- who lives where ----------

    /** The server of the project; NOWHERE — its service has none yet. */
    public static function ofProject(int $project): string
    {
        if (!self::installed()) {
            return self::MAIN;
        }
        $deal = (new Query())->from(Projects::TABLE)->where(['id' => $project])->select('space_deal_id')->scalar();
        return self::ofDeal($deal ? (int)$deal : null);
    }

    /** The server of a client's service, null — the studio. A service without one gets it now, if there is any that can take it. */
    public static function ofDeal(?int $deal): string
    {
        // Not «is there a choice»: a server taken out of the settings has not given its files to MAIN.
        if (!$deal || !self::installed()) {
            return self::MAIN;
        }
        $row = (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deal])->select(['server'])->one();
        if (!$row || $row['server'] === null) {
            return self::MAIN;
        }
        return $row['server'] !== self::NOWHERE ? (string)$row['server'] : self::settle($deal);
    }

    /** The server a service has already, null — none yet or the studio: unlike ofDeal() it never gives one. */
    public static function known(?int $deal): ?string
    {
        if (!$deal || !self::many()) {
            return null;
        }
        $row = (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deal])->select(['server'])->one();
        return !$row || $row['server'] === self::NOWHERE ? null : (string)($row['server'] ?? self::MAIN);
    }

    public static function ofRun(array $run): string
    {
        return isset($run['server']) && $run['server'] !== '' ? (string)$run['server'] : self::MAIN;
    }

    /** Runs of the server, for a query with the columns of cms_ai_run under $alias. */
    public static function condition(string $code, string $alias = ''): array
    {
        if (!self::installed()) {
            return [];
        }
        $column = ($alias !== '' ? $alias . '.' : '') . 'server';
        return $code === self::MAIN ? ['or', [$column => null], [$column => self::MAIN]] : [$column => $code];
    }

    /** Before a new order of a client: his service has a server, and the server has the connection. */
    public static function ensure(int $project, ?string $engine = null, string $model = ''): void
    {
        $code = self::ofProject($project);
        if ($code === self::NOWHERE) {
            throw new HttpException(503, self::LATER);
        }
        if ($engine !== null && self::many() && !self::has($code, $engine, $model)) {
            throw new ConflictHttpException('На сервере, где лежат файлы этого проекта, нет такой модели. Выберите другую модель'
                . (Space::isClient() ? '.' : ' или работайте в проекте студии: её подключения есть только на её сервере.'));
        }
    }

    // ---------- the choice ----------

    /**
     * The server for a new service: among those that take new ones, have a connection for clients and have answered lately — first the ones whose disk is not close to its
     * bound, of them the one with fewer services. Only in $country; null — wherever, and then all of them must stand in one. Null — none.
     */
    public static function choose(?int $now = null, ?string $country = null): ?string
    {
        if (!self::many()) {
            return self::MAIN;
        }
        $now ??= time();
        $states = self::states();
        $counts = self::services();
        $models = array_filter(ClientModels::configured(), static fn(array $m): bool => Clients::worksOn($m['engine']));
        $takes = array_filter(self::all(), static fn(array $server): bool => $server['accepts']);
        if ($country === null && count(array_unique(array_map(static fn(array $server): string => (string)$server['country'], $takes))) > 1) {
            Yii::error('SkeekS AI: servers stand in several countries, and cmsAi.client.country does not say where new services go.', self::class);
            return null;
        }
        $found = [];
        foreach ($takes as $code => $server) {
            $state = $states[$code] ?? null;
            if (($country !== null && $server['country'] !== $country) || self::base($code) === '' || ($models && !array_filter($models, static fn(array $m): bool => self::has($code, $m['engine'], $m['model'])))
                || $state === null || $state['silent_until'] > $now || $state['answered_at'] < $now - self::STALE) {
                continue;
            }
            $disk = self::disk($state);
            if ($disk !== 'full') {
                $found[$code] = [$disk === 'near' ? 1 : 0, $counts[$code] ?? 0, $code];
            }
        }
        uasort($found, static fn(array $a, array $b): int => $a <=> $b);
        return array_key_first($found);
    }

    /** Gives the service a server, once: whoever comes second finds it. The studio hears that there is none (ServerCheck::tellFull). */
    private static function settle(int $deal): string
    {
        // The country it was made with, not the one of today's settings.
        $country = self::country((new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deal])->select('country')->scalar()) ?? self::usual();
        $code = self::choose(null, $country);
        if ($code === null) {
            ServerCheck::tellFull($country);
            return self::NOWHERE;
        }
        Yii::$app->db->createCommand()->update(UnitAccount::ACCOUNT, ['server' => $code, 'country' => self::get($code)['country']], ['cms_deal_id' => $deal, 'server' => self::NOWHERE])->execute();
        return (string)((new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deal])->select('server')->scalar() ?? self::MAIN);
    }

    /** The country new services are made in. */
    private static function usual(): ?string
    {
        return self::country(Clients::params()['country'] ?? null);
    }

    /** cms_ai_account.server and .country of an account being opened. */
    public static function forNew(): array
    {
        if (!self::many()) {
            return [];
        }
        $country = self::usual();
        $code = self::choose(null, $country);
        $code === null && ServerCheck::tellFull($country);
        return ['server' => $code ?? self::NOWHERE, 'country' => $code === null ? $country : self::get($code)['country']];
    }

    /** May an employee choose the server of the service by hand: only while it has no project, afterwards its files would stay behind. */
    public static function movable(int $deal): bool
    {
        return self::many() && !(new Query())->from(Projects::TABLE)->where(['space_deal_id' => $deal])->exists();
    }

    /** Under the lock of the account, which every new project of the service takes too (Projects::insert). */
    public static function set(array $account, string $code): void
    {
        $db = Yii::$app->db;
        if (self::get($code) === null) {
            throw new \yii\base\UserException('Такого сервера нет.');
        }
        if ($db->createCommand('SELECT 1 FROM ' . Projects::TABLE . ' WHERE space_deal_id = :d LIMIT 1 FOR UPDATE', [':d' => (int)$account['cms_deal_id']])->queryScalar()) {
            throw new \yii\base\UserException('У услуги уже есть проекты, их файлы лежат на прежнем сервере. Сменить сервер можно только переносом.');
        }
        $db->createCommand()->update(UnitAccount::ACCOUNT, ['server' => $code, 'country' => self::get($code)['country']], ['id' => (int)$account['id']])->execute();
    }

    /** Working services by servers. @return array<string,int> */
    public static function services(): array
    {
        $rows = (new Query())->from(['a' => UnitAccount::ACCOUNT])->innerJoin(['d' => '{{%cms_deal}}'], 'd.id = a.cms_deal_id')->where(['d.is_active' => 1])
            ->select(['code' => new Expression('COALESCE([[a.server]], :main)', [':main' => self::MAIN]), 'n' => new Expression('COUNT(*)')])->groupBy('code')->all();
        return array_map('intval', array_column($rows, 'n', 'code'));
    }

    // ---------- the state ----------

    /** @return array<string,array> rows of TABLE by codes, numbers as numbers */
    public static function states(): array
    {
        $result = [];
        foreach (self::installed() ? (new Query())->from(self::TABLE)->all() : [] as $row) {
            foreach (['checked_at', 'answered_at', 'failed_since', 'silent_until'] as $time) {
                $row[$time] = (int)$row[$time];
            }
            $row['facts'] = json_decode((string)$row['facts'], true) ?: [];
            $row['told'] = json_decode((string)$row['told'], true) ?: [];
            $result[$row['code']] = $row;
        }
        return $result;
    }

    /** full — the executor takes no runs, near — it soon will not, ok; '' — it has not said. */
    public static function disk(array $state): string
    {
        $percent = $state['facts']['disk'] ?? null;
        $limit = $state['facts']['diskLimit'] ?? null;
        if (!is_numeric($percent) || !is_numeric($limit) || $limit <= 0) {
            return '';
        }
        return $percent >= $limit ? 'full' : ($percent >= $limit - self::DISK_NEAR ? 'near' : 'ok');
    }

    /** Has the server just been found silent: nobody waits for it now. */
    public static function silent(string $code): bool
    {
        return self::many() && (int)(new Query())->from(self::TABLE)->where(['code' => $code])->select('silent_until')->scalar() > time();
    }

    /** Has a request got to the server, whatever became of it then. Over https an open port is not enough: something on the way may hold it for a dead machine. */
    public static function reached(\CurlHandle $curl): bool
    {
        return curl_getinfo($curl, str_starts_with((string)curl_getinfo($curl, CURLINFO_EFFECTIVE_URL), 'https:') ? CURLINFO_APPCONNECT_TIME_T : CURLINFO_CONNECT_TIME_T) > 0;
    }

    /** No connection to the server. Never inside a transaction: the row would be held until its end. */
    public static function failed(string $code): void
    {
        if (self::many() && Yii::$app->db->getTransaction() === null) {
            $now = time();
            Yii::$app->db->createCommand('INSERT INTO ' . self::TABLE . ' (code, checked_at, answered_at, failed_since, silent_until) VALUES (:c, 0, 0, :n, :s)
                ON DUPLICATE KEY UPDATE failed_since = IF(failed_since > 0, failed_since, :n), silent_until = :s', [':c' => $code, ':n' => $now, ':s' => $now + self::SILENT])->execute();
        }
    }
}
