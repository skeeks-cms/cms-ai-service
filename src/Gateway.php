<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * The studio's gateway of models (skeeks-ai-gateway; platform-plan crm/ai-servers.md, 4.10): keys of suppliers are there and on no executor. This side signs the pass of a
 * run, reads what the gateway has counted and compares it with what executors have told.
 *
 *     'cmsAi' => ['gateway' => [
 *         'kid' => 'crm1', 'signKeyFile' => '@root/frontend/runtime/skeeks-ai-pass.key',   // the private key (P-256), its public half is on every gateway
 *         'urls' => ['gw1' => 'https://…:18781', 'gw2' => '…'], 'keyFile' => '@root/frontend/runtime/skeeks-ai-gateway.key', // to read the ledger of each
 *         'tolerance' => 15,                                                                // per cent of difference in a day that is told
 *     ]]
 *
 * Units are debited as ever, by the usage of the run (RunUnits): one debit. The ledger of the gateway is a check of it, and is kept line by line under the number of the
 * request, unique, so that it can be debited by later — for a program on a person's own computer, whose words about its usage prove nothing.
 */
final class Gateway
{
    public const TABLE = '{{%cms_ai_gateway_usage}}';
    /** A pass outlives the run a little: the last request may still be going. */
    private const AFTER = 600;
    private const PAGE = 500;

    public static function params(): array
    {
        $given = Yii::$app->params['cmsAi']['gateway'] ?? null;
        return is_array($given) ? $given : [];
    }

    // ---------- the pass ----------

    /** The pass of the run for the server it is on, until $until; null — no gateway is set up. A key that does not sign is a mistake of the settings: told, never passed over. */
    public static function pass(array $run, int $until): ?string
    {
        $set = self::params();
        if (empty($set['signKeyFile'])) {
            return null;
        }
        return self::sign($set, ['kind' => 'run', 'server' => Servers::ofRun($run), 'run' => (int)$run['id'],
            'service' => Space::of($run), 'exp' => $until + self::AFTER] + self::subscription($run));
    }

    public static function imagePass(array $run, int $until): ?string
    {
        $set = self::params();
        $chat = (int)($run['chat_id'] ?? 0);
        $author = (int)($run['created_by'] ?? 0);
        if (($set['images'] ?? false) !== true || empty($set['signKeyFile']) || $chat < 1 || $author < 1 || (int)($run['id'] ?? 0) < 1) {
            return null;
        }
        // ClientPictures controls the quota. This pass cannot start a Codex session.
        return self::sign($set, ['kind' => 'image', 'engine' => 'image', 'profile' => 'codex',
            'server' => Servers::ofRun($run), 'run' => (int)$run['id'], 'chat' => $chat,
            'owner' => $author, 'service' => Space::of($run), 'exp' => $until + self::AFTER]);
    }

    public static function guestPass(string $server): ?string
    {
        $set = self::params();
        return empty($set['guest']) ? null : self::sign($set, ['kind' => 'guest', 'server' => $server, 'run' => 0, 'service' => null, 'exp' => time() + 300]);
    }

    private static function sign(array $set, array $claims): ?string
    {
        $key = openssl_pkey_get_private(self::read($set['signKeyFile']));
        $body = self::base64(json_encode(['v' => 1, 'kid' => (string)($set['kid'] ?? 'crm1')] + $claims, JSON_THROW_ON_ERROR));
        $signature = '';
        if ($key === false || !openssl_sign($body, $signature, $key, OPENSSL_ALGO_SHA256)) {
            Yii::error('SkeekS AI: the pass of a run is not signed, look at cmsAi.gateway.signKeyFile.', self::class);
            return null;
        }
        return $body . '.' . self::base64($signature);
    }

    /** A run cannot choose a login. The installation maps its actual payer, author and engine. */
    private static function subscription(array $run): array
    {
        $engine = $run['engine'] ?? '';
        $owner = (int)($run['created_by'] ?? 0);
        $chat = (int)($run['chat_id'] ?? 0);
        if (!in_array($engine, ['codex', 'antigravity'], true) || $chat < 1 || $owner < 1) {
            return [];
        }
        $profile = self::params()['subscriptions'][Space::of($run) ?? 'studio'][$owner][$engine] ?? null;
        if (!is_string($profile) || !preg_match('/^[a-z][a-z0-9-]{0,23}$/D', $profile)) {
            return [];
        }
        $claims = ['owner' => $owner, 'chat' => $chat, 'engine' => $engine, 'profile' => $profile];
        if (!empty(self::params()[$engine === 'codex' ? 'codexCatalog' : 'googleCatalog'])) {
            $claims['model'] = ModelCatalog::resolve($engine, (string)($run['model'] ?? ''));
        }
        return $claims;
    }

    private static function base64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function read($file): string
    {
        $path = is_string($file) && $file !== '' ? Yii::getAlias($file, false) : false;
        return $path && is_file($path) && is_readable($path) ? trim((string)file_get_contents($path)) : '';
    }

    // ---------- the ledger ----------

    /** @return array<string,string> gateways by their names */
    public static function urls(): array
    {
        $result = [];
        foreach ((array)(self::params()['urls'] ?? []) as $name => $url) {
            if (is_string($name) && preg_match('/^[a-z][a-z0-9-]{0,19}$/D', $name) && is_string($url) && AiAccess::executorTransportProblem($url) === null) {
                $result[$name] = rtrim($url, '/');
            } else {
                Yii::error('SkeekS AI: cmsAi.gateway.urls has an address that cannot be used, it is left out.', self::class);
            }
        }
        return $result;
    }

    public static function configured(): bool
    {
        return (self::params()['urls'] ?? []) !== [] && Yii::$app->db->getTableSchema(self::TABLE) !== null;
    }

    /** Reads on from every gateway and looks at its state: [name => ok | silent | key]. */
    public static function sync(?int $now = null): array
    {
        $now ??= time();
        $result = [];
        foreach (self::configured() ? self::urls() : [] as $name => $url) {
            [$status, $state] = self::get($url . '/v1/state');
            if ($status !== 200 || ($state['instance'] ?? null) !== $name) {
                // Another name behind the address: its lines would be written down as of this one.
                $result[$name] = $status === 0 ? 'silent' : 'key';
                self::keep($name, null, $now);
                continue;
            }
            for ($page = 0; $page < 20; $page++) {
                $after = (int)(new Query())->from(self::TABLE)->where(['gateway' => $name])->max('seq');
                [$status, $data] = self::get($url . '/v1/usage?limit=' . self::PAGE . '&after=' . $after);
                $items = $status === 200 && is_array($data['items'] ?? null) ? $data['items'] : [];
                $rows = array_filter(array_map(static fn($item): ?array => self::row($name, $item, $after), $items));
                $withConnection = isset(Yii::$app->db->getTableSchema(self::TABLE)->columns['connection_id']);
                foreach ($rows as $row) {
                    if (!$withConnection) {
                        unset($row['connection_id']);
                    }
                    Yii::$app->db->createCommand()->upsert(self::TABLE, $row, false)->execute();
                }
                if (count($items) < self::PAGE || !$rows) {
                    break;
                }
            }
            $result[$name] = 'ok';
            self::keep($name, $state, $now);
        }
        $result && self::compare($now);
        return $result;
    }

    private static function row(string $name, $item, int $after): ?array
    {
        $int = static fn(string $key): ?int => is_int($item[$key] ?? null) && $item[$key] >= 0 ? $item[$key] : null;
        if (!is_array($item) || !is_string($item['id'] ?? null) || !preg_match('/^[0-9a-f]{32}$/D', $item['id']) || ($int('seq') ?? 0) <= $after || $int('run') === null || $int('microUsd') === null) {
            Yii::warning("SkeekS AI: a line of the gateway $name is not usable and was left out.", self::class);
            return null;
        }
        $word = static fn(string $key, int $most): string => mb_substr(preg_replace('/[^A-Za-z0-9._:-]/', '', (string)($item[$key] ?? '')), 0, $most);
        return ['connection_id' => $word('connection', 24) ?: null, 'gateway' => $name, 'seq' => $int('seq'), 'request' => $item['id'], 'server' => $word('server', 24), 'run_id' => $int('run'), 'space_deal_id' => $int('service'), 'model' => $word('model', 80), 'status' => $int('status') ?? 0,
            'tokens_input' => ($int('input') ?? 0) + ($int('cached') ?? 0), 'tokens_cached' => $int('cached') ?? 0, 'tokens_output' => $int('output') ?? 0, 'units' => $int('microUsd'), 'basis' => $word('basis', 10), 'at' => $int('at') ?? 0];
    }

    /** Reports keyed by verified gateway name. */
    public static function limits(): array
    {
        $reports = [];
        foreach (self::urls() as $name => $url) {
            [$status, $data] = self::get($url . '/v1/limits', 30);
            if ($status === 200 && ($data['version'] ?? null) === 1 && ($data['instance'] ?? null) === $name && is_array($data['connections'] ?? null)) {
                $reports[$name] = $data['connections'];
            }
        }
        return $reports;
    }

    private static function get(string $url, int $timeout = 15): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::read(self::params()['keyFile'] ?? null)]]);
        $text = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return [$text === false ? 0 : $status, is_string($text) ? (json_decode($text, true) ?: null) : null];
    }

    // ---------- what is told ----------

    /** The state of the gateway beside those of the servers (Servers::TABLE, code «gw:<name>»); troubles once until they are gone. */
    private static function keep(string $name, ?array $state, int $now): void
    {
        $db = Yii::$app->db;
        $code = 'gw:' . $name;
        $db->createCommand('INSERT IGNORE INTO ' . Servers::TABLE . ' (code) VALUES (:c)', [':c' => $code])->execute();
        $was = Servers::states()[$code];
        $set = ['checked_at' => $now];
        $troubles = [];
        if ($state === null) {
            $set['failed_since'] = $was['failed_since'] ?: $now;
            $troubles = $now - $set['failed_since'] >= ServerCheck::INTERVAL ? ['down'] : array_intersect($was['told'], ['down']);
        } else {
            $total = (int)($state['today']['total'] ?? 0);
            $limit = (int)($state['limits']['total'] ?? 0);
            $set += ['failed_since' => 0, 'answered_at' => $now, 'facts' => json_encode(['version' => mb_substr((string)($state['version'] ?? ''), 0, 20), 'today' => $total, 'limit' => $limit], JSON_THROW_ON_ERROR)];
            $limit > 0 && $total >= $limit * 0.8 && $troubles[] = 'spend';
        }
        $new = array_diff($troubles, $was['told']);
        $db->createCommand()->update(Servers::TABLE, $set + ['told' => json_encode(array_values($troubles))], ['code' => $code])->execute();
        in_array('down', $new, true) && ServerCheck::send($code . ':down:' . $now, "SkeekS AI: шлюз моделей «{$name}» не отвечает с " . UnitAccount::format('d.m H:i', $set['failed_since']) . '. Если запасного нет, поручения на этих моделях не выполняются.');
        in_array('spend', $new, true) && ServerCheck::send($code . ':spend:' . $now, "SkeekS AI: через шлюз моделей «{$name}» сегодня израсходовано " . EngineCheck::amount('USD', $total / 1000000) . ' из ' . EngineCheck::amount('USD', $limit / 1000000) . '. На пределе запросы перестанут приниматься до завтра.');
        $state !== null && in_array('down', $was['told'], true) && ServerCheck::send($code . ':back:' . $now, "SkeekS AI: шлюз моделей «{$name}» снова отвечает.");
    }

    /**
     * Yesterday's runs that went through a gateway: tokens by its ledger and by the executors. A difference above `tolerance` per cent is told once; nothing is debited by it.
     *
     * @return array{gateway:int,runs:int,percent:float}|null null — there is nothing to compare
     */
    public static function compare(int $now): ?array
    {
        $until = (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', $now));
        $since = (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', $until - 43200));
        $runs = (new Query())->from(['r' => ChatApi::RUN])->innerJoin(['g' => (new Query())->from(self::TABLE)->select(['run_id', 'tokens' => new Expression('SUM([[tokens_input]] + [[tokens_output]])')])->groupBy('run_id')], 'g.run_id = r.id')
            ->where(['>=', 'r.finished_at', $since])->andWhere(['<', 'r.finished_at', $until])->select(['gateway' => new Expression('SUM(g.tokens)'), 'runs' => new Expression('SUM(r.tokens_input + r.tokens_output)')])->one();
        $gateway = (int)($runs['gateway'] ?? 0);
        if ($gateway <= 0) {
            return null;
        }
        $told = (int)$runs['runs'];
        $percent = round(abs($gateway - $told) / $gateway * 100, 1);
        if ($percent > (float)(self::params()['tolerance'] ?? 15)) {
            ServerCheck::send('gateway:compare:' . UnitAccount::format('Y-m-d', $since), 'SkeekS AI: за ' . UnitAccount::format('d.m', $since) . ' расход по шлюзу и по поручениям расходится на ' . str_replace('.', ',', (string)$percent) . ' %. Юниты списаны по поручениям, проверьте, почему они отличаются.');
        }
        return ['gateway' => $gateway, 'runs' => $told, 'percent' => $percent];
    }
}
