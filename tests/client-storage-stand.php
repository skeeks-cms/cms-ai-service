<?php
/**
 * The place of a client's service on the disk (ClientStorage), on the local stand in a transaction that is rolled back: the numbers, who is named to the executor and when,
 * the edge, two projects of one company, a smaller tariff, a term that is over, room made again, an executor that is older or does not answer.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-storage-stand.php
 *
 * The executor here is a sum of sizes. With SKEEKS_AI_EXECUTOR=http://… (its routes of files, store, trash and spaces, any bridge key) the same checks go to the real one.
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientStorage;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\UnitCrmActions;
use skeeks\cms\ai\service\UnitForm;
use skeeks\cms\ai\service\UsageLimits;
use skeeks\cms\ai\service\Workspace;
use skeeks\cms\models\CmsDeal;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

const MB = 1048576;
Yii::$app->set('jobs', new class {
    public function push(string $type, array $payload, array $options = []): object { return (object)['id' => null]; }
});
Yii::$app->params['cmsAiExtensions'] = [];
$tariff = static fn(string $code, int $storage): array => ['code' => $code, 'name' => $code, 'days' => 30, 'units' => 1000000, 'parallel' => 5, 'storage' => $storage];
$params['units']['tariffs'] = [$tariff('small', 100), $tariff('big', 200), ['code' => 'old', 'name' => 'old', 'days' => 30, 'units' => 1000000]];
$checks = $exit = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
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

// ---------- the executor ----------
$real = (string)getenv('SKEEKS_AI_EXECUTOR');
$asked = $took = $trash = $spaces = [];
$mode = 'on';
ExecutorClient::$transport = static function (string $method, string $path, array $headers = [], $body = null, ?string $sink = null) use (&$asked, &$took, &$trash, &$spaces, &$mode, $real): array {
    $asked[] = $method . ' ' . preg_replace('~\?.*$~', '', $path);
    if ($mode === 'off') {
        return [0, [], null];
    }
    if ($mode === 'old' && str_starts_with($path, '/spaces/')) {
        return [404, [], '{"error":"Не найдено."}'];
    }
    if ($real !== '') {
        $curl = curl_init($real . $path);
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => array_map(static fn($k, $v) => "$k: $v", array_keys($headers), $headers)]
            + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
        $answer = curl_exec($curl);
        return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), [], (string)$answer];
    }
    $json = static fn(int $status, array $data): array => [$status, [], json_encode($data, JSON_UNESCAPED_UNICODE)];
    $state = static function (int $id) use (&$took, &$trash, &$spaces): array {
        $sum = static fn(array $of): int => array_sum(array_intersect_key($of, array_flip($spaces[$id]['projects'])));
        $used = $sum($took);
        return ['used' => $used, 'limit' => $spaces[$id]['limit'], 'trash' => $sum($trash), 'trashUntil' => null, 'free' => max(0, min($spaces[$id]['limit'] - $used, 2 * $spaces[$id]['limit'] - $used - $sum($trash)))];
    };
    if (preg_match('~^/spaces/(\d+)$~', $path, $m)) {
        $spaces[(int)$m[1]] = json_decode($body, true);
        return $json(200, $state((int)$m[1]));
    }
    if ($method === 'PUT' && preg_match('~^/(store|workspaces)/(\d+)~', $path, $m)) {
        foreach ($spaces as $id => $space) {
            if (in_array((int)$m[2], $space['projects'], true) && $state($id)['free'] < strlen($body)) {
                return $json(507, ['error' => 'Не хватает места, нужно ещё ' . strlen($body), 'reason' => 'quota', 'scope' => 'space']);
            }
        }
        $took[(int)$m[2]] = ($took[(int)$m[2]] ?? 0) + strlen($body);
        return $m[1] === 'store' ? $json(200, ['key' => $m[2] . '/' . hash('sha256', $body), 'sha256' => hash('sha256', $body), 'size' => strlen($body)])
            : $json(200, ['scope' => 'project', 'main' => str_repeat('a', 40), 'previous' => str_repeat('b', 40), 'changes' => []]);
    }
    if (preg_match('~^/workspaces/(\d+)/trash$~', $path, $m)) {
        $trash[(int)$m[1]] = $took[(int)$m[1]] ?? 0;
        $took[(int)$m[1]] = 0;
        return $json(200, ['state' => 'trashed', 'trash' => ['id' => $m[1] . '-1798560000000', 'chats' => [], 'bytes' => $trash[(int)$m[1]], 'trashedAt' => time() * 1000, 'purgeAt' => (time() + 30 * 86400) * 1000]]);
    }
    return $json(200, ['files' => [], 'main' => str_repeat('a', 40), 'used' => 0, 'quota' => 2048 * MB]);
};
$named = static function () use (&$asked): int { $n = count(array_filter($asked, static fn(string $a): bool => str_starts_with($a, 'PUT /spaces/'))); $asked = []; return $n; };
$file = static fn(float $mb): string => random_bytes((int)($mb * MB));
$message = static fn(array $files = [], array $data = []): array => ChatApi::send($data + ['message' => 'Поручение', 'clientKey' => 'storage-' . bin2hex(random_bytes(9))], $files);
$transaction = $db->beginTransaction();
try {
    $openType();
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'failed'], ['status' => ChatApi::ACTIVE])->execute();
    [$anna, $boris, $vera] = [$person('Анна'), $person('Борис'), $person('Вера')];
    $firm = $company('Ромашка', [$anna, $boris]);
    $a = $service($firm, null, 'SkeekS AI Ромашки', 20000000);
    $b = $service($company('Василёк', [$vera]), null, 'SkeekS AI Василька', 20000000);
    $row = static fn(int $deal): array => UnitCrm::account($deal);
    $grant = static fn(int $deal, string $tariff) => UnitAccount::grant((int)$row($deal)['id'], 20000000, UnitAccount::formKey(), ['termEnd' => time() + 30 * 86400, 'userId' => 1, 'tariff' => $tariff]);
    $form = static function (int $deal, $storage): UnitForm {
        $form = new UnitForm(['scenario' => UnitForm::PARALLEL, 'deal' => CmsDeal::findOne($deal), 'userId' => 1, 'storage' => $storage]);
        $form->commit = true;
        $form->validate();
        return $form;
    };
    $end = static fn() => $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['status' => ChatApi::ACTIVE])->execute();

    // ---------- the bound is not set: as before ----------
    unset($params['client']['storage']);
    $as($anna, $a);
    $p1 = (int)Projects::create(['name' => 'Первый'])['id'];
    $p2 = (int)Projects::create(['name' => 'Второй'])['id'];
    Workspace::upload(null, 'a.bin', $file(0.1), null, $p1);
    $ok(ClientStorage::allowed($row($a)) === null && $named() === 0 && ClientStorage::state($a) === null && ClientStorage::space($a)['limit'] === null, 'no number anywhere: the executor is asked nothing new, the run is told of no bound');

    // ---------- the numbers ----------
    $params['client']['storage'] = 150;
    $most = static fn(int $deal): ?int => ClientStorage::allowed($row($deal));
    $ok($most($a) === 150 && ClientStorage::allowed(null) === 150, 'no tariff, no service yet: the usual one');
    $grant($a, 'old');
    $ok($most($a) === 150, 'a tariff without the number: the usual one');
    $grant($a, 'big');
    $ok($most($a) === 200 && $most($b) === 150, 'by the tariff, the neighbour has his own');
    $ok(!$form($a, '300')->hasErrors() && $most($a) === 300 && $form($a, '99')->hasErrors() && $form($a, '1,5')->hasErrors() && $most($a) === 300, 'its own number stands above; less than 100 MB or a fraction is refused');
    $ok((new Query())->from('{{%cms_log}}')->where(['like', 'comment', 'место, МБ — 300'])->exists(), 'the change is in the feed of the service');
    $form($a, '');
    $ok($most($a) === 200, 'emptied: by the tariff again');

    // ---------- who is named ----------
    $asked = [];
    Workspace::upload(null, 'b.bin', $file(1), null, $p1);
    $ok($asked[0] === 'PUT /spaces/' . $a && $named() === 1, 'before a file goes, the executor is told whose the project is');
    $space = ClientStorage::space($a);
    $ok($space['id'] === $a && $space['limit'] === 200 * MB && !array_diff([$p1, $p2], $space['projects']) && !array_intersect($space['projects'], ClientStorage::space($b)['projects']), 'the space: every project of the company, none of another');
    $ok(ClientStorage::space(null) === null && ClientStorage::state(null) === null, 'the studio has no bound');

    // ---------- the edge, two projects ----------
    foreach ([1, 2, 3, 4] as $i) {
        Workspace::upload(null, "p1-$i.bin", $file($real === '' ? 24 : 12), null, $p1); // twice at the real one: the file and its history
    }
    $grant($a, 'small');
    $state = ClientStorage::state($a);
    $ok($state['used'] > 90 * MB && $state['limit'] === 100 * MB, 'a smaller tariff: ' . ClientStorage::size($state['used']) . ' of ' . ClientStorage::size($state['limit']));
    $ok($code(static fn() => Workspace::upload(null, 'more.bin', $file(24), null, $p2)) === 507 && str_starts_with($text, 'Не хватает места'), 'the other project of the company gets no more: ' . $text);
    Workspace::store($p2, random_bytes((int)(ClientStorage::state($a)['free'] - 0.2 * MB)));
    $ok(ClientStorage::state($a)['free'] < MB, 'the company is full');
    $runs = (int)(new Query())->from(ChatApi::RUN)->count();
    $ok($code(static fn() => $message()) === 507 && str_contains($text, 'на все проекты. Удалите ненужные чаты, файлы или проекты') && (int)(new Query())->from(ChatApi::RUN)->count() === $runs,
        'an order is refused before it is written: ' . $text);
    $as($boris, $a);
    $ok($code(static fn() => $message([['name' => 'x.txt', 'bytes' => 'x']])) === 507, 'a colleague with an attachment too');
    $ok(str_starts_with((string)UsageLimits::refusal(6, $boris), 'Место закончилось') && str_starts_with((string)ChatApi::blank()['limitNotice'], 'Место закончилось'), 'the window says it before anything is written');
    $as($anna, $a);
    $listing = Workspace::listing(null, $p1);
    $ok($listing['space']['limit'] === 100 * MB && $listing['space']['used'] >= 99 * MB && is_array($listing['files']), 'files are listed, with «taken X of Y» of the company');
    $ok(ChatApi::usage(null)['storage']['limit'] === 100 * MB, 'and so does the panel of the use');
    $as($vera, $b);
    $ok($message()['status'] === 'queued', 'another company works');
    $end();

    // ---------- room again ----------
    $as($anna, $a);
    Projects::delete($p1, 'Первый');
    $state = ClientStorage::state($a);
    $ok($state['used'] < 5 * MB && $state['trash'] > 90 * MB && $state['free'] > 50 * MB, 'a project is deleted: it is not counted at once, no nightly work needed');
    $run = $message([['name' => 'x.txt', 'bytes' => 'x']]);
    $ok($run['status'] === 'queued' && UsageLimits::refusal(6, $anna) === null, 'the next order with an attachment is taken');
    $end();

    // ---------- the term is over ----------
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => time() - 1], ['id' => $a])->execute();
    $ok($most($a) === 150 && in_array($p2, ClientStorage::space($a)['projects'], true), 'the term is over: the usual number, the projects are the same, nothing is removed');
    $db->createCommand()->update('{{%cms_deal}}', ['end_at' => time() + 86400], ['id' => $a])->execute();

    // ---------- an executor that is older or silent ----------
    $mode = 'old';
    Workspace::upload(null, 'old.bin', $file(0.1), null, $p2);
    $ok($message()['status'] === 'queued', 'an older executor does not know the question: everything works as before');
    $end();
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['storage_used' => 100 * MB, 'storage_at' => 1], ['cms_deal_id' => $a])->execute();
    $mode = 'off';
    $state = ClientStorage::state($a);
    $ok(!empty($state['stale']) && $state['used'] === 100 * MB && $state['measuredAt'] === 1, 'a silent one: the last known use, marked so');
    $ok($message()['status'] === 'queued', 'and the order waits for it instead of a refusal by an old number');
    $end();
    $mode = 'on';

    // ---------- the card ----------
    $as(1);
    $card = preg_replace('~\s+~u', ' ', strip_tags(UnitCrmActions::block(CmsDeal::findOne($a))));
    $ok((bool)preg_match('~Место:? ?[\d,]+ МБ из 100 МБ~u', $card), 'the card of the service shows the place: ' . mb_substr($card, (int)mb_strpos($card, 'Картинок'), 90));
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    echo $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    $exit = 1;
} finally {
    while ($db->getTransaction()) {
        $db->getTransaction()->rollBack();
    }
}
exit($exit);
