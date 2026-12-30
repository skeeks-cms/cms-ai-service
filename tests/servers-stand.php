<?php
/**
 * Several executors (Servers, ServerCheck), on the local stand in a transaction that is rolled back. Executors are written here (ExecutorClient::$transport) or, where the
 * connection itself matters, are fake ones of php -S; the bridge is asked as over HTTP by its controller.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/servers-stand.php
 *
 * What is checked: one server — nothing of this is seen; the settings and their mistakes; where a new service goes and where nobody can take it; every request for files
 * goes to the server of the project with its key and nowhere else; a server taken out of the settings is no other server; a run keeps its server; a key of one server
 * does not open a run of another; places and the line of each server apart; a silent server holds nobody; the trash and the cleanup of each apart; troubles told once;
 * the choice by an employee; what administrators see.
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientQueue;
use skeeks\cms\ai\service\EngineCheck;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunCredentials;
use skeeks\cms\ai\service\RunJobHandler;
use skeeks\cms\ai\service\ServerCheck;
use skeeks\cms\ai\service\Servers;
use skeeks\cms\ai\service\ServersView;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\StorageSync;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitForm;
use skeeks\cms\ai\service\Workspace;
use yii\db\Query;

require __DIR__ . '/support/clients.php';
require __DIR__ . '/support/silent-reporter.php';

$jobs = new class {
    public function push(string $type, array $payload, array $options = []): object
    {
        return (object)['id' => null];
    }
};
Yii::$app->set('jobs', $jobs);
Yii::$app->params['cmsAiExtensions'] = [];
$dir = sys_get_temp_dir() . '/skeeks-ai-servers-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
foreach (['ru1' => 'key-of-ru1-0123456789', 'ru2' => 'key-of-ru2-0123456789', 'same' => AiAccess::bridgeKey()] as $name => $key) {
    file_put_contents("$dir/$name.key", $key . "\n");
}
$checks = $exit = 0;
$ok = static function (bool $condition, string $what, $detail = null) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what . ($detail === null ? '' : ' ' . json_encode($detail, JSON_UNESCAPED_UNICODE)));
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$text = '';
$code = static function (callable $call) use (&$text): int {
    try {
        $call();
    } catch (yii\web\HttpException $e) {
        $text = $e->getMessage();
        return $e->statusCode;
    }
    return 200;
};
/** Executors by the server they are asked as: what each answers, what it was asked. */
$asked = [];
$away = [];
$ready = ['status' => 'ready', 'runs' => 0, 'maxConcurrent' => 4, 'disk' => ['percent' => 20.04, 'limit' => 85], 'images' => 'готово (x)', 'code' => ['version' => '1.28.0'], 'backup' => ['at' => time() - 600, 'ok' => true]];
$health = [];
$trash = [];
$refuses = [];
$probes = [];
ExecutorClient::$transport = static function (string $method, string $path, array $headers, ?string $body, ?string $sink, string $server) use (&$asked, &$away, &$health, &$trash, &$refuses, &$probes, $ready): array {
    $asked[] = ['server' => $server, 'key' => $headers['X-Skeeks-AI-Bridge'], 'what' => $method . ' ' . $path];
    if (in_array($server, $away, true)) {
        return [0, [], null];
    }
    $say = static fn(array $data, int $status = 200): array => [$status, [], json_encode($data)];
    return match (true) {
        $path === '/health/ready' => $say(($health[$server] ?? []) + $ready, ($health[$server]['status'] ?? '') === 'busy' ? 503 : 200),
        $path === '/runs/1' && isset($probes[$server]) => $probes[$server],
        $path === '/runs/1' => in_array($server, $refuses, true) ? $say(['error' => 'Нет доступа.'], 403) : $say(['state' => 'unknown']),
        str_starts_with($path, '/spaces/') => $say(['used' => 1000, 'limit' => 100000000, 'free' => 90000000]),
        $method === 'PUT' && (bool)preg_match('~^/store/(\d+)$~', $path, $m) => $say(['key' => $m[1] . '/' . hash('sha256', $body), 'sha256' => hash('sha256', $body), 'size' => strlen($body)]),
        str_starts_with($path, '/trash') && $method === 'GET' => $say(['items' => $trash[$server] ?? []]),
        str_contains($path, '/usage') => $say(['used' => 10, 'quota' => 1000, 'parts' => ['repo' => 5], 'chats' => []]),
        str_contains($path, '/index') => $say(['files' => [], 'main' => null, 'head' => null]),
        str_contains($path, '/sweep') => $say(['removed' => 0]),
        $path === '/limits' => $say(['version' => 1, 'connections' => ($server === 'main' ? ['codex' => ['status' => 'unsupported', 'at' => time()]] : ['claude' => ['status' => 'unsupported', 'at' => time()], 'codex' => ['status' => 'failed', 'reason' => 'login', 'at' => time()]])]),
        default => $say([]),
    };
};
$to = static function (callable $call) use (&$asked): array {
    $asked = [];
    $call();
    return array_values(array_unique(array_column($asked, 'server')));
};
$send = static fn(array $data = [], array $files = []): array => ChatApi::send($data + ['message' => 'Поручение', 'clientKey' => 'servers-' . bin2hex(random_bytes(9))], $files);
$server = static fn(int $deal) => (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deal])->select('server')->scalar();
$told = static fn(): array => (new Query())->from('{{%cms_web_notify}}')->where(['kind' => ServerCheck::KIND])->select('name')->groupBy('name')->orderBy('MAX(id)')->column();
$params['client']['parallel'] = 2;
$params['client']['storage'] = 100;
$params['client']['limits'] = ['parallel' => 9];
$params['runTiming'] = ['observeSeconds' => 3600];
$db->createCommand()->delete('{{%cms_web_notify}}', ['kind' => ServerCheck::KIND])->execute();
$transaction = $db->beginTransaction();
try {
    $openType();
    $db->createCommand()->delete(Servers::TABLE)->execute();
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'failed'], ['status' => ChatApi::ACTIVE])->execute();
    [$anna, $boris, $vera, $gleb] = [$person('Анна'), $person('Борис'), $person('Вера'), $person('Глеб')];

    // ---------- one server ----------
    unset($params['servers']);
    $old = $service($company('Прежняя', [$anna]), null, 'SkeekS AI прежний', 20000000);
    $ok(!Servers::many() && $server($old) === null && Servers::ofDeal($old) === 'main' && Servers::ofProject(999999999) === 'main' && array_keys(Servers::all()) === ['main'], 'one server: a new service has no word about it');
    $as($anna, $old);
    $first = $send();
    $ok(ChatApi::findRun($first['id'])['server'] === null && ServersView::render() === '' && $to(fn() => Workspace::store((int)(new Query())->from(ChatApi::CHAT)->where(['id' => $first['chatId']])->select('ai_project_id')->scalar(), 'x')) === ['main'], 'one server: runs and files as ever, no block for administrators');
    $package = (static fn(array $params): array => require dirname(__DIR__) . '/src/config/common.php')(['cmsAi' => array_diff_key($params, ['servers' => 1])]);
    $ok(!isset($package['components']['jobRegistry']['types'][ServerCheck::JOB_TYPE]), 'one server: no job of the check');

    // ---------- the settings ----------
    $two = ['main' => ['name' => 'Студия', 'accepts' => false], 'ru1' => ['name' => 'Россия 1', 'url' => 'https://ru1.example:18765/', 'keyFile' => "$dir/ru1.key", 'parallel' => 1]];
    $params['servers'] = $two;
    $ok(Servers::many() && Servers::base('ru1') === 'https://ru1.example:18765' && Servers::base('main') === AiAccess::executorBase() && Servers::key('ru1') !== Servers::key('main'), 'the second server has its own address and key, the first one those it always had');
    $ok(Servers::byKey('key-of-ru1-0123456789') === 'ru1' && Servers::byKey(AiAccess::bridgeKey()) === 'main' && Servers::byKey('') === null && Servers::byKey('чужой') === null, 'a key says whose it is; an empty and a foreign one — nobody');
    $params['servers']['ru1']['keyFile'] = "$dir/same.key";
    $ok(Servers::base('ru1') === '' && Servers::byKey(AiAccess::bridgeKey()) === 'main', 'the same key for two: the second one is closed');
    $params['servers']['ru1'] = ['url' => 'http://ru1.example:18765'] + $two['ru1'];
    $ok(Servers::base('ru1') === '', 'the key does not go to another machine over http');
    $params['servers']['ru1']['url'] = $two['ru1']['url'];
    unset($params['servers']['ru1']['keyFile']);
    $ok(Servers::base('ru1') === '' && Servers::byKey('') === null, 'without a key the server is not asked and an empty key opens nothing');
    $params['servers'] = $two;
    $package = (static fn(array $params): array => require dirname(__DIR__) . '/src/config/common.php')(['cmsAi' => $params]);
    $ok(isset($package['components']['jobRegistry']['types'][ServerCheck::JOB_TYPE]), 'with two there is a job of the check');
    Yii::$app->notifications->kinds = $package['components']['notifications']['kinds'] + (array)Yii::$app->notifications->kinds;
    $ok(!str_contains(json_encode(RunCredentials::decrypt(RunCredentials::encrypt('тайна'))), 'null'), 'what the CRM has encrypted stays readable');

    // ---------- where a new service goes ----------
    $ok(Servers::choose() === null, 'a server nobody has heard of takes no service');
    $nowhere = $service($company('Ранняя', [$gleb]), null, 'SkeekS AI ранний', 20000000);
    $ok($server($nowhere) === Servers::NOWHERE && count($told()) === 1 && str_contains($told()[0], 'негде разместить'), 'nobody can take it: the service is made, the administrators know');
    $as($gleb, $nowhere);
    $runs = (int)(new Query())->from(ChatApi::RUN)->count();
    $ok($code(fn() => $send([], [['name' => 'a.txt', 'bytes' => 'x']])) === 503 && $text === Servers::LATER && (int)(new Query())->from(ChatApi::RUN)->count() === $runs && !in_array('main', $to(fn() => $code(fn() => $send())), true), 'its order is «чуть позже», nothing is written anywhere');
    $ok(ServerCheck::run() === ['main' => 'ok', 'ru1' => 'ok'] && Servers::choose() === 'ru1', 'after a check the one that takes new services is chosen, not the studio');
    $late = $send();
    $ok($server($nowhere) === 'ru1' && ChatApi::findRun($late['id'])['server'] === 'ru1', 'the service that waited has a server with the next order, and its run is there');
    $b = $service($company('Василёк', [$boris]), null, 'SkeekS AI Василька', 20000000);
    $ok($server($b) === 'ru1' && Servers::ofDeal($old) === 'main', 'a new service — on the server of clients, the former one stays where it was');
    $params['servers']['ru2'] = ['name' => 'Россия 2', 'url' => 'https://ru2.example:18765', 'keyFile' => "$dir/ru2.key"];
    ServerCheck::run();
    $ok(Servers::choose() === 'ru2', 'of two the one with fewer services');
    $away = ['main', 'ru1', 'ru2'];
    ServerCheck::run(time() + 1000);
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['server' => Servers::NOWHERE], ['cms_deal_id' => $nowhere])->execute();
    $db->createCommand()->update(Servers::TABLE, ['answered_at' => 0])->execute();
    $away = [];
    $summary = $to(fn() => StorageSync::run());
    $ok($server($nowhere) === Servers::NOWHERE && !in_array(Servers::NOWHERE, $summary, true), 'the daily pass asks nobody of a service without a server');
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['server' => 'ru1'], ['cms_deal_id' => $nowhere])->execute();
    $db->createCommand()->delete(Servers::TABLE)->execute();
    $health['ru2'] = ['disk' => ['percent' => 80, 'limit' => 85]];
    ServerCheck::run();
    $ok(Servers::choose() === 'ru1', 'one whose disk is close to its bound comes after the others');
    $health['ru1'] = ['disk' => ['percent' => 90, 'limit' => 85]];
    ServerCheck::run();
    $ok(Servers::choose() === 'ru2', 'a full one takes nobody');
    $health = [];
    ServerCheck::run();
    $params['servers']['ru2']['engines'] = ['opencode'];
    $ok(Servers::choose() === 'ru1', 'one without a connection for clients takes nobody');
    unset($params['servers']['ru2']['engines']);
    $c = $service($company('Лютик', [$vera]), null, 'SkeekS AI Лютика', 20000000);
    $ok($server($c) === 'ru2', 'the third service — on the third server');

    // ---------- countries ----------
    $kept = $params['servers'];
    $where = static fn(int $deal): array => (new Query())->from(UnitAccount::ACCOUNT)->where(['cms_deal_id' => $deal])->select(['server', 'country'])->one();
    $params['servers']['ru1']['country'] = 'RU';
    $params['servers']['ru2']['country'] = 'NL';
    $ok(Servers::choose() === null, 'two countries and no word where new services go: nobody guesses');
    $params['client']['country'] = 'RU';
    $n1 = $service($company('Страна 1', []), null, 'SkeekS AI 1');
    $n2 = $service($company('Страна 2', []), null, 'SkeekS AI 2');
    $ok($where($n1) === ['server' => 'ru1', 'country' => 'RU'] && $where($n2) === ['server' => 'ru1', 'country' => 'RU'], 'a new service — in its country, though the other server has fewer');
    $health['ru1'] = ['disk' => ['percent' => 90, 'limit' => 85]];
    ServerCheck::run();
    $n3 = $service($company('Страна 3', []), null, 'SkeekS AI 3');
    $ok($where($n3) === ['server' => '', 'country' => 'RU'] && str_contains(implode($told()), 'страна: Россия'), 'no room at home: it waits and does not go abroad, the administrators know');
    $params['client']['country'] = 'NL';
    $ok(Servers::ofDeal($n3) === Servers::NOWHERE, 'nor when the settings name another country later');
    $health = [];
    ServerCheck::run();
    $ok(Servers::ofDeal($n3) === 'ru1' && $where($service($company('Страна 4', []), null, 'SkeekS AI 4')) === ['server' => 'ru2', 'country' => 'NL'], 'there is room again — at home; new ones go where the settings say now');
    $chosen = new UnitForm(['scenario' => UnitForm::PARALLEL, 'deal' => skeeks\cms\models\CmsDeal::findOne($n1), 'userId' => 1, 'server' => 'ru2']);
    $chosen->commit = true;
    $chosen->validate();
    $ok($where($n1) === ['server' => 'ru2', 'country' => 'NL'], 'an employee may choose another country for an empty service');
    $ok(Servers::place('ru1') === 'на сервере в России' && Servers::place('ru2') === 'на сервере в Нидерландах' && Servers::place('main') === 'на машине сервиса в Нидерландах', 'a client is told the country of his server');
    // Models by the server.
    $params['servers']['ru2']['models'] = ['secret-strong'];
    $as($vera, $c);
    $names = array_keys(skeeks\cms\ai\service\ClientModels::all());
    $as($boris, $b);
    $ok($names === ['strong'] && count(skeeks\cms\ai\service\ClientModels::all()) === 3 && Servers::has('ru2', 'claude', 'secret-strong') && !Servers::has('ru2', 'codex', 'secret-fast'), 'a client is offered only what his server has', $names);
    $as(1);
    $params['servers']['ru2']['gateway'] = 'gw7';
    $view = ServersView::render();
    $ok(str_contains($view, 'Нидерланды') && str_contains($view, 'secret-strong') && str_contains($view, 'через шлюз gw7 (его нет в настройках)') && str_contains($view, 'на самом сервере'), 'administrators see the country, the models and the way to them');
    $params['servers'] = $kept;
    unset($params['client']['country']);

    // ---------- files ----------
    $as($boris, $b);
    $run = $send([], [['name' => 'a.txt', 'bytes' => 'вложение']]);
    $keys = array_unique(array_column(array_filter($asked, static fn(array $a): bool => $a['server'] === 'ru1'), 'key'));
    $ok($keys === ['key-of-ru1-0123456789'], 'a request to the server carries its own key');
    $project = Projects::create(['name' => 'Проект', 'key' => 'servers-' . bin2hex(random_bytes(8))])['id'];
    $mine = (int)(new Query())->from(ChatApi::CHAT)->where(['id' => $run['chatId']])->select('ai_project_id')->scalar();
    $db->createCommand()->update(ChatApi::RUN, ['delivered_at' => time(), 'deliveries' => 1], ['id' => $run['id']])->execute();
    $calls = [
        fn() => Workspace::listing(null, $project), fn() => Workspace::listing($run['chatId']), fn() => Workspace::upload(null, 'a.txt', 'x', null, $project), fn() => Workspace::read(null, 'a.txt', $project), fn() => Workspace::diff($run['chatId'], null),
        fn() => Workspace::delete(null, 'a.txt', $project), fn() => Workspace::store($mine, 'x'), fn() => Workspace::usage($project), fn() => Workspace::archive(null, '', "$dir/x.zip", $project), fn() => Workspace::stored($mine, $mine . '/' . str_repeat('a', 64)),
        fn() => Workspace::forgetChat($mine, $run['chatId']), fn() => Workspace::moveToTrash($project, 'deleted', $boris), fn() => Workspace::syncTrash($project), fn() => Workspace::peek($project, null), fn() => ChatApi::usage(null),
    ];
    $servers = array_map(fn(callable $call): array => $to(fn() => $code($call)), $calls);
    $ok(!array_filter($servers, static fn(array $s): bool => $s !== ['ru1']), 'every operation with files goes to the server of the project and to no other', $servers);
    $as(1);
    $studio = Projects::create(['name' => 'Студия', 'key' => 'servers-' . bin2hex(random_bytes(8))])['id'];
    $ok($to(fn() => Workspace::listing(null, $studio)) === ['main'], 'a project of the studio — to the studio');
    $lost = false;
    try {
        ExecutorClient::json('GET', '/workspaces/1/index');
    } catch (LogicException $e) {
        $lost = true;
    }
    $ok($lost && ExecutorClient::json('POST', '/talk', [])[0] === 200 && end($asked)['server'] === 'main', 'a request for files without a server is not sent; a talk with a guest goes to the studio');
    $params['talkServer'] = 'ru1';
    $ok($to(fn() => ExecutorClient::json('POST', '/talk', [])) === ['ru1'] && $to(fn() => ExecutorClient::json('GET', '/talk/look/1')) === ['ru1'], 'guest requests follow the dedicated server');
    $ok($to(fn() => Workspace::listing(null, $studio)) === ['main'], 'guest routing does not move project files');
    unset($params['talkServer']);
    unset($params['servers']['ru1']);
    $ok(Servers::ofDeal($b) === 'ru1' && Servers::base('ru1') === '' && $to(fn() => $code(fn() => Workspace::peek($project, null))) === [], 'a server taken out of the settings: its files are looked for nowhere else');
    $params['servers'] = ['main' => $two['main']];
    $params['servers']['main']['gateway'] = 'gw1';
    $ok(Servers::many() && array_keys(Servers::all()) === ['main'], 'managed main retains placement checks without an auxiliary executor');
    $ok(Servers::ofDeal($b) === 'ru1' && $to(fn() => $code(fn() => Workspace::peek($project, null))) === [], 'also when only the first one is left');
    $params['servers'] = $two + ['ru2' => ['name' => 'Россия 2', 'url' => 'https://ru2.example:18765', 'keyFile' => "$dir/ru2.key"]];

    // ---------- where the files are, for the client ----------
    $said = static fn(int $of): string => skeeks\cms\ai\service\ProjectRulesStore::forRun($of)['globalRules'];
    $former = (int)(new Query())->from(ChatApi::CHAT)->where(['id' => $first['chatId']])->select('ai_project_id')->scalar();
    $ok(str_contains($said($project), 'файлы хранятся на сервере сервиса, страну уточнят') && str_contains($said($project), 'передаётся через сервер сервиса в Нидерландах') && str_contains($said($former), 'на машине сервиса в Нидерландах'), 'a place not named in the settings is not guessed; the former service is told as before');
    $params['servers']['ru1']['place'] = 'на сервере в России';
    $ok(str_contains($said($project), 'файлы хранятся на сервере в России, для') && str_contains($said($former), 'файлы хранятся на машине сервиса в Нидерландах') && !str_contains($said($project) . $said($former) . $said($studio), '{{'), 'each is told where his own files are');

    // ---------- an engine the server does not have ----------
    $params['servers']['ru1']['engines'] = ['claude'];
    $as($boris, $b);
    $new = $send();
    $ok(ChatApi::findRun($new['id'])['engine'] === 'claude', 'a new chat begins on a model the server has, whatever the usual one is');
    $status = $code(fn() => $send(['chatId' => $run['chatId']]));
    $ok($status >= 400 && $status < 500 && !str_contains($text, 'студии') && !preg_match('/codex|claude/i', $text), 'a chat begun on a model the server does not have is refused in words, without a word about the studio', [$status, $text]);
    unset($params['servers']['ru1']['engines']);

    // ---------- the trash and the cleanup ----------
    $entry = static function (int $project, string $id) use ($db): int {
        $db->createCommand()->insert(Workspace::TRASH, ['site_id' => Yii::$app->skeeks->site->id, 'ai_project_id' => $project, 'trash_id' => $id, 'reason' => 'deleted', 'state' => 'trashed', 'chats' => '[]', 'bytes' => 1, 'trashed_at' => time(), 'purge_at' => time() + 86400, 'updated_at' => time()])->execute();
        return (int)$db->lastInsertID;
    };
    $db->createCommand()->delete(Workspace::TRASH)->execute();
    [$there, $here] = [$entry($project, $project . '-1700000000001'), $entry($studio, $studio . '-1700000000002')];
    $trash = ['main' => [['id' => $studio . '-1700000000002', 'bytes' => 1]], 'ru1' => [['id' => $project . '-1700000000001', 'bytes' => 1]]];
    $state = static fn(int $id): string => (string)(new Query())->from(Workspace::TRASH)->where(['id' => $id])->select('state')->scalar();
    Workspace::syncTrash();
    $ok($state($there) === 'trashed' && $state($here) === 'trashed', 'what lies in the trash of one server is not «gone» because another does not have it');
    $trash['ru1'] = [];
    $away = ['main'];
    $ok(!Workspace::syncTrash() && $state($there) === 'purged' && $state($here) === 'trashed', 'removed by its term on one server; the one that is away loses nothing');
    $log = [];
    $asked = [];
    $summary = StorageSync::run(static function (string $level, string $message) use (&$log): void {
        $log[] = $message;
    });
    $swept = array_filter($asked, static fn(array $a): bool => str_contains($a['what'], '/sweep'));
    $count = count(array_filter($asked, static fn(array $a): bool => $a['server'] === 'main' && str_contains($a['what'], '/usage')));
    $ok(!empty($summary['unavailable']) && $swept && !array_filter($swept, static fn(array $a): bool => $a['server'] === 'main') && $count === 1, 'the daily pass: a server that is away is asked once and left alone, the others are cleaned');
    $away = [];

    // ---------- the check of connections ----------
    $asked = [];
    $states = EngineCheck::run();
    $ok($states['codex'] === 'unsupported' && $states['claude'] === 'unsupported' && in_array('ru1', array_column($asked, 'server'), true), 'limits: the first server tells of what it has, another only of what the first does not', $states);

    // ---------- places and the line ----------
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'failed'], ['status' => ChatApi::ACTIVE])->execute();
    $as($anna, $old);
    [$a1, $a2] = [$send(['chatId' => null])['id'], $send()['id']];
    $as($boris, $b);
    [$b1, $b2] = [$send()['id'], $send()['id']];
    $as(1);
    $ok(ClientQueue::places('main') === 2 && ClientQueue::places('ru1') === 1 && ClientQueue::places('ru2') === 2, 'places of a server are its own number or the usual one');
    $go = static fn(int $id) => $db->createCommand()->update(ChatApi::RUN, ['deliveries' => 1, 'delivered_at' => time(), 'contact_at' => time(), 'lease' => 'x' . $id, 'status' => 'running'], ['id' => $id])->execute();
    $go($a1);
    $ok(ClientQueue::mayGo($b1) && !ClientQueue::mayGo($b2), 'the only place of the second server is given while the first one works');
    $go($b1);
    $ok(ClientQueue::wait($b2)['ahead'] === 0 && !ClientQueue::mayGo($b2) && ClientQueue::wait($a2)['reason'] === 'own', 'runs going there and here are counted apart');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'failed'], ['id' => [$a1, $b1, $a2, $b2]])->execute();

    // ---------- the bridge ----------
    $as($boris, $b);
    $r = ChatApi::findRun($send()['id']);
    [$link, $hash] = RunCredentials::link();
    $db->createCommand()->insert('{{%cms_job_run}}', ['uid' => bin2hex(random_bytes(16)), 'job_type' => ChatApi::JOB_TYPE, 'queue_name' => 'ai-agent', 'status' => 'running', 'available_at' => time(), 'created_at' => time(), 'updated_at' => time()])->execute();
    $job = (int)$db->lastInsertID;
    $db->createCommand()->update(ChatApi::RUN, ['link_hash' => $hash, 'lease' => 'lease-of-it', 'deliveries' => 1, 'contact_at' => time(), 'job_run_id' => $job], ['id' => $r['id']])->execute();
    if (is_file($bridge = '/shared-vendor/skeeks/cms-ai/src/ChatStoreController.php') && str_contains((string)file_get_contents($bridge), 'Servers::byKey')) {
        $call = static function (string $key) use ($r, $link, $code): int {
            Space::enter(null);
            Yii::$app->user->setIdentity(null);
            $request = Yii::$app->request;
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $request->headers->set('X-Skeeks-AI-Bridge', $key);
            $request->headers->set('Authorization', 'Bearer ' . $link);
            $request->setRawBody(json_encode(['op' => 'agentHeartbeat', 'id' => (int)$r['chat_id'], 'run' => (int)$r['id'], 'lease' => 'lease-of-it']));
            return $code(fn() => (new skeeks\cms\ai\ChatStoreController('ai-chat-store', Yii::$app))->actionIndex());
        };
        $ok($call('key-of-ru1-0123456789') === 200, 'the server of the run is let to it');
        $ok($call('key-of-ru2-0123456789') === 403 && $call(AiAccess::bridgeKey()) === 403 && $call('') === 403 && $call('чужой') === 403, 'the key of another server, of the studio too, does not open the run, though the link key is right');
        $db->createCommand()->update(ChatApi::RUN, ['server' => null], ['id' => $r['id']])->execute();
        $ok($call('key-of-ru1-0123456789') === 403 && $call(AiAccess::bridgeKey()) === 200, 'a run of the studio is closed to the servers of clients');
        $db->createCommand()->update(ChatApi::RUN, ['server' => 'ru1'], ['id' => $r['id']])->execute();
    } else {
        echo "skipped — the bridge of skeeks/cms-ai on this stand does not know of servers\n";
    }
    $as(1);

    // ---------- the choice by an employee ----------
    $free = $service($company('Новая', []), null, 'SkeekS AI новый');
    $form = static function (int $deal, string $value): UnitForm {
        $form = new UnitForm(['scenario' => UnitForm::PARALLEL, 'deal' => skeeks\cms\models\CmsDeal::findOne($deal), 'userId' => 1, 'server' => $value]);
        $form->commit = true;
        $form->validate();
        return $form;
    };
    $ok(Servers::movable($free) && !$form($free, 'main')->hasErrors() && $server($free) === 'main', 'an employee chooses the server while there is nothing in the service');
    $ok($form($free, 'ru9')->hasErrors() && $server($free) === 'main', 'one that does not exist is refused');
    $ok(!Servers::movable($b) && $form($b, 'ru2')->hasErrors() && $server($b) === 'ru1' && !$form($b, 'ru1')->hasErrors(), 'with a project it stays: its files are there; the same one again is no change');

    // ---------- troubles ----------
    $db->createCommand()->delete('{{%cms_web_notify}}', ['kind' => ServerCheck::KIND])->execute();
    $db->createCommand()->delete(Servers::TABLE)->execute();
    $now = time();
    ServerCheck::run($now);
    $ok($told() === [], 'all is well: nothing is told');
    $health['ru1'] = ['status' => 'busy'];
    $ok(ServerCheck::run($now)['ru1'] === 'busy', 'a valid busy report with HTTP 503 is accepted');
    unset($health['ru1']);
    foreach ([[0, null], [502, null], [503, '{}'], [429, '{}'], [403, '<html>Forbidden</html>'], [403, '{"error":"proxy"}'], [200, '{}']] as [$status, $body]) {
        $db->createCommand()->update(Servers::TABLE, ['failed_since' => $now - 600], ['code' => 'ru1'])->execute();
        $probes['ru1'] = [$status, [], $body];
        $ok(ServerCheck::run($now += 300)['ru1'] === 'silent' && str_contains(ServersView::render($now), 'Проверим повторно') && !$told(), "inconclusive probe $status is not a key failure");
        $probes = [];
        $ok(ServerCheck::run($now += 300)['ru1'] === 'ok' && !$told(), 'a single missed probe recovers quietly');
    }
    $probes['ru1'] = [504, [], null];
    ServerCheck::run($now += 300);
    ServerCheck::run($now += 300);
    ServerCheck::run($now += 300);
    $ok(count($told()) === 1 && str_contains($told()[0], 'не отвечает'), 'persistent probe failure is reported once');
    $probes = [];
    $refuses = ['ru1'];
    ServerCheck::run($now += 300);
    ServerCheck::run($now += 300);
    $ok(count($told()) === 2 && str_contains(implode(' ', $told()), 'не принимает наш ключ'), 'explicit denial is reported once without premature recovery');
    $refuses = [];
    ServerCheck::run($now += 300);
    ServerCheck::run($now += 300);
    $ok(count($told()) === 3 && str_contains(implode(' ', $told()), 'снова отвечает'), 'only a successful probe confirms recovery once');
    $db->createCommand()->delete('{{%cms_web_notify}}', ['kind' => ServerCheck::KIND])->execute();
    $away = ['ru1'];
    ServerCheck::run($now + 300);
    $ok($told() === [] && Servers::states()['ru1']['failed_since'] === $now + 300, 'one missed check is not told yet');
    ServerCheck::run($now + 600);
    ServerCheck::run($now + 900);
    $ok(count($told()) === 1 && str_contains($told()[0], '«Россия 1» не отвечает'), 'two in a row are told, once', $told());
    $ok(str_contains($view = ServersView::render($now + 900), 'Не отвечает') && str_contains($view, 'Россия 2') && !str_contains($view, 'example') && !str_contains($view, 'key-of'), 'administrators see every server without addresses and keys');
    $away = [];
    $health['ru1'] = ['disk' => ['percent' => 77.5, 'limit' => 85], 'backup' => ['at' => $now - 90000, 'ok' => true]];
    ServerCheck::run($now + 1200);
    ServerCheck::run($now + 1500);
    $names = implode("\n", $told());
    $ok(count($told()) === 4 && str_contains($names, 'снова отвечает') && str_contains($names, 'занято 77,5 % диска') && str_contains($names, 'последняя резервная копия'), 'it is back; the disk and a late copy are told once each', $told());
    $health['ru1'] = ['backup' => null, 'tools' => ['python3' => '3.12.3', 'tesseract' => false]];
    $refuses = ['ru2'];
    $states = ServerCheck::run($now + 1800);
    $ok($states['ru2'] === 'key' && str_contains(implode("\n", $told()), '«Россия 2» не принимает наш ключ') && Servers::choose($now + 1800) !== 'ru2', 'a server that does not take our key gets no services');
    $ok(str_contains(implode("\n", $told()), 'нет программ обычного набора: tesseract') && str_contains(ServersView::render($now + 1800), 'не хватает: tesseract'), 'a program one server lacks is named');
    $health['main'] = ['backup' => null];
    ServerCheck::run($now + 2100);
    $ok(in_array('backup', Servers::states()['main']['told'], true), 'a machine without copies is a trouble too');
    $as($boris, $b);
    $ok(ServersView::render() === '', 'a client sees nothing of it');
    $as(1);
} catch (Throwable $e) {
    $exit = 1;
    echo get_class($e), ': ', $e->getMessage(), ' at ', basename($e->getFile()), ':', $e->getLine(), "\n", $e->getTraceAsString(), "\n";
} finally {
    $transaction->rollBack();
}

// ---------- a machine that is dead, outside a transaction: the mark of silence is written at once ----------
if (!$exit) {
    try {
        ExecutorClient::$transport = null;
        // A port that is open and says nothing: the worst of the dead.
        $dead = stream_socket_server('tcp://127.0.0.1:0');
        $params['servers'] = ['ru1' => ['url' => 'https://' . stream_socket_get_name($dead, false), 'keyFile' => "$dir/ru1.key"]];
        $db->createCommand()->delete(Servers::TABLE)->execute();
        $began = microtime(true);
        $one = ExecutorClient::json('GET', '/workspaces/1/index', null, [], 6, 'ru1')[0];
        $took = microtime(true) - $began;
        $began = microtime(true);
        for ($i = 0; $i < 20; $i++) {
            ExecutorClient::json('GET', '/workspaces/1/index', null, [], 6, 'ru1');
        }
        $ok($one === 0 && $took > 1 && microtime(true) - $began < 1 && Servers::silent('ru1') && !Servers::silent('main'), 'a dead machine is waited for once (' . round($took, 1) . ' s); the next twenty requests do not wait at all');
        $db->createCommand()->update(Servers::TABLE, ['silent_until' => time() - 1])->execute();
        $ok(!Servers::silent('ru1'), 'after a while it is tried again');
        unset($params['servers']);
        $ok(!Servers::silent('main'), 'one server is never left alone');
    } catch (Throwable $e) {
        $exit = 1;
        echo $e->getMessage(), ' at ', $e->getLine(), "\n";
    } finally {
        $db->createCommand()->delete(Servers::TABLE)->execute();
    }
}
array_map('unlink', glob("$dir/*"));
@rmdir($dir);
echo $exit ? "FAILED\n" : "OK: $checks checks — several executors: where a service lives, keys, files, places, silence, troubles.\n";
exit($exit);
