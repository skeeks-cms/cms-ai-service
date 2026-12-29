<?php
/**
 * The CRM's side of the gateway of models (Gateway) on the local stand, in a transaction that is rolled back; the gateway is a fake one of php -S.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/gateway-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\Gateway;
use skeeks\cms\ai\service\ServerCheck;
use skeeks\cms\ai\service\Servers;
use skeeks\cms\ai\service\ServersView;
use skeeks\cms\ai\service\UnitAccount;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
$dir = sys_get_temp_dir() . '/skeeks-ai-gateway-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
$pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_pkey_export($pair, $pem);
file_put_contents("$dir/pass.key", $pem);
file_put_contents("$dir/crm.key", "key-of-the-crm\n");
file_put_contents("$dir/router.php", '<?php $d = getenv("FAKE_DIR"); $s = json_decode(file_get_contents("$d/state.json"), true); header("Content-Type: application/json");
if (($_SERVER["HTTP_AUTHORIZATION"] ?? "") !== "Bearer key-of-the-crm") { http_response_code(401); exit("{}"); }
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
echo json_encode($p === "/v1/state" ? $s["state"] : ["instance" => $s["state"]["instance"], "items" => array_slice(array_values(array_filter($s["items"], fn($i) => $i["seq"] > (int)$_GET["after"])), 0, (int)$_GET["limit"])]);');
$port = 18811;
$server = proc_open(['php', '-S', "127.0.0.1:$port", "$dir/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_DIR' => $dir, 'PATH' => getenv('PATH')]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$checks = $exit = 0;
$ok = static function (bool $condition, string $what, $detail = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ' ' . json_encode($detail, JSON_UNESCAPED_UNICODE));
    }
    echo 'ok ', ++$checks, " — $what\n";
};
$items = [];
$fake = static function (array $state = []) use ($dir, &$items): void {
    file_put_contents("$dir/state.json", json_encode(['items' => $items, 'state' => $state + ['instance' => 'gw1', 'version' => '0.1.0', 'today' => ['total' => 1000000], 'limits' => ['total' => 15000000]]]));
};
$add = static function (int $run, array $more = []) use (&$items): void {
    $items[] = $more + ['seq' => count($items) + 1, 'id' => bin2hex(random_bytes(16)), 'at' => time(), 'server' => 'ru1', 'run' => $run, 'service' => 5, 'provider' => 'deepseek', 'model' => 'deepseek-flash', 'status' => 200, 'input' => 1000, 'cached' => 400, 'output' => 50, 'microUsd' => 363, 'basis' => 'provider', 'ms' => 1];
};
$told = static fn(): array => (new Query())->from('{{%cms_web_notify}}')->where(['kind' => ServerCheck::KIND])->select('name')->groupBy('name')->orderBy('MAX(id)')->column();
$rows = static fn(): int => (int)(new Query())->from(Gateway::TABLE)->count();
$transaction = $db->beginTransaction();
try {
    $db->createCommand()->delete('{{%cms_web_notify}}', ['kind' => ServerCheck::KIND])->execute();
    $db->createCommand()->delete(Servers::TABLE)->execute();
    $db->createCommand()->delete(Gateway::TABLE)->execute();
    $as(1);
    unset($params['gateway'], $params['servers']);
    $ok(Gateway::pass(['id' => 5, 'server' => 'ru1', 'space_deal_id' => 7], time()) === null && Gateway::sync() === [] && ServersView::render() === '', 'without a gateway nothing of it is seen');

    // ---------- the pass ----------
    $params['gateway'] = ['kid' => 'crm1', 'signKeyFile' => "$dir/pass.key", 'urls' => ['gw1' => "http://127.0.0.1:$port"], 'keyFile' => "$dir/crm.key"];
    $package = (static fn(array $params): array => require dirname(__DIR__) . '/src/config/common.php')(['cmsAi' => $params]);
    Yii::$app->notifications->kinds = $package['components']['notifications']['kinds'] + (array)Yii::$app->notifications->kinds;
    $ok(isset($package['components']['jobRegistry']['types'][ServerCheck::JOB_TYPE]), 'the job reads the ledger with one server too');
    $until = time() + 100;
    $pass = Gateway::pass(['id' => 5, 'server' => 'ru1', 'space_deal_id' => 7], $until);
    [$body, $signature] = explode('.', $pass);
    $back = static fn(string $text): string => base64_decode(strtr($text, '-_', '+/'));
    $ok(openssl_verify($body, $back($signature), openssl_pkey_get_details($pair)['key'], OPENSSL_ALGO_SHA256) === 1 && json_decode($back($body), true) === ['v' => 1, 'kid' => 'crm1', 'kind' => 'run', 'server' => 'ru1', 'run' => 5, 'service' => 7, 'exp' => $until + 600], 'the pass says the server, the run, the service and its term, signed');
    $ok(json_decode($back(explode('.', Gateway::pass(['id' => 6, 'server' => null, 'space_deal_id' => null], $until))[0]), true)['service'] === null && !str_contains($pass, 'PRIVATE'), 'a run of the studio — without a service, on the first server');

    // ---------- the ledger ----------
    foreach (range(1, 3) as $i) {
        $add(900000001);
    }
    $fake();
    $ok(Gateway::sync() === ['gw1' => 'ok'] && $rows() === 3 && (int)(new Query())->from(Gateway::TABLE)->sum('units') === 1089 && (int)(new Query())->from(Gateway::TABLE)->max('tokens_input') === 1400, 'lines are read');
    $add(900000001);
    $add(900000001, ['id' => $items[0]['id']]);
    $add(900000001, ['id' => 'плохая']);
    $fake();
    Gateway::sync();
    Gateway::sync();
    $ok($rows() === 4, 'read on from the last one; a request already written, though by another number, and a bad line are not counted again', $rows());
    foreach (range(1, 1100) as $i) {
        $add(900000002);
    }
    $fake();
    Gateway::sync();
    $ok($rows() === 1104, 'a long ledger is read page by page', $rows());
    $fake(['instance' => 'gw9']);
    $ok(Gateway::sync() === ['gw1' => 'key'] && $rows() === 1104, 'another gateway behind the address is not taken for this one');
    $fake();
    $params['gateway']['keyFile'] = "$dir/none";
    $ok(Gateway::sync() === ['gw1' => 'key'], 'a wrong key');
    $params['gateway']['keyFile'] = "$dir/crm.key";

    // ---------- told ----------
    $now = time();
    $db->createCommand()->delete(Servers::TABLE)->execute();
    Gateway::sync($now);
    $ok($told() === [] && str_contains($view = ServersView::render(), 'Шлюз моделей gw1') && str_contains($view, 'Работает') && !str_contains($view, (string)$port), 'administrators see the gateway and the day, without its address');
    $fake(['today' => ['total' => 13000000]]);
    Gateway::sync($now + 300);
    Gateway::sync($now + 600);
    $ok(count($told()) === 1 && str_contains($told()[0], 'израсходовано'), 'close to the bound of the day — once', $told());
    $params['gateway']['urls'] = ['gw1' => 'http://127.0.0.1:1'];
    foreach ([900, 1200, 1500] as $later) {
        Gateway::sync($now + $later);
    }
    $ok(count($told()) === 2 && str_contains($told()[1], 'не отвечает'), 'silent for two checks — once', $told());
    $params['gateway']['urls'] = ['gw1' => "http://127.0.0.1:$port"];
    $fake();
    Gateway::sync($now + 1800);
    $ok(count($told()) === 3 && str_contains($told()[2], 'снова отвечает'), 'and that it is back');

    // ---------- the comparison ----------
    $yesterday = (int)UnitAccount::parseDay(UnitAccount::format('Y-m-d', time())) - 3600;
    $chat = (new Query())->from(ChatApi::CHAT)->max('id');
    $made = static function (int $tokens) use ($db, $chat, $yesterday): int {
        $db->createCommand()->insert(ChatApi::RUN, ['chat_id' => $chat, 'message_id' => 1, 'request_key' => bin2hex(random_bytes(16)), 'engine' => 'codex', 'status' => 'succeeded', 'state' => '{}', 'time_limit' => 60, 'created_by' => 1, 'created_at' => $yesterday, 'updated_at' => $yesterday,
            'finished_at' => $yesterday, 'tokens_input' => $tokens, 'tokens_output' => 0])->execute();
        return (int)$db->lastInsertID;
    };
    $ok(Gateway::compare(time()) === null, 'nothing went through it yesterday — nothing to compare');
    $a = $made(1450);
    $add($a);
    $fake();
    Gateway::sync();
    $ok(Gateway::compare(time()) === ['gateway' => 1450, 'runs' => 1450, 'percent' => 0.0] && count($told()) === 3, 'both say the same');
    $add($made(200));
    $fake();
    Gateway::sync();
    Gateway::sync();
    $ok(Gateway::compare(time())['percent'] > 40 && count($told()) === 4 && str_contains($told()[3], 'расходится'), 'a difference is told once a day, nothing is debited by it', $told());
} catch (Throwable $e) {
    $exit = 1;
    echo $e->getMessage(), ' at ', basename($e->getFile()), ':', $e->getLine(), "\n";
} finally {
    $transaction->rollBack();
    proc_terminate($server);
    array_map('unlink', glob("$dir/*"));
    @rmdir($dir);
}
echo $exit ? "FAILED\n" : "OK: $checks checks — the gateway of models.\n";
exit($exit);
