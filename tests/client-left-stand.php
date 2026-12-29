<?php
/**
 * Chats of people who have left a company's service (ClientLeft), on the local stand in a transaction that is rolled back: who may delete them, whose, what goes and what stays,
 * that nothing of what is written in them gets out, and what happens when the list has changed.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-left-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientLeft;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\Projects;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

Yii::$app->set('jobs', new class {
    public function push(string $type, array $payload, array $options = []): object { return (object)['id' => null]; }
});
Yii::$app->params['cmsAiExtensions'] = [];
$asked = [];
ExecutorClient::$transport = static function (string $method, string $path, array $headers = [], $body = null) use (&$asked): array {
    $asked[] = $method . ' ' . $path;
    return [200, [], $method === 'PUT' && str_starts_with($path, '/store/') ? json_encode(['key' => substr($path, 7) . '/' . hash('sha256', $body), 'sha256' => hash('sha256', $body), 'size' => strlen($body)]) : '{"files":[]}'];
};
$checks = $exit = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$code = static function (callable $call): int {
    try {
        $call();
    } catch (yii\web\HttpException $e) {
        return $e->statusCode;
    }
    return 200;
};
$transaction = $db->beginTransaction();
try {
    $openType();
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'failed'], ['status' => ChatApi::ACTIVE])->execute();
    [$boss, $anna, $boris, $vera] = [$person('Директор'), $person('Анна'), $person('Борис'), $person('Вера')];
    $firm = $company('Ромашка', [$anna, $boris]);
    $link = new skeeks\cms\models\CmsCompany2user(['cms_company_id' => $firm, 'cms_user_id' => $boss, 'is_root' => 0]);
    $link->save();
    $allow($boss, null, $firm, 'full');
    $a = $service($firm, null, 'SkeekS AI Ромашки', 20000000);
    $a2 = $service($firm, null, 'SkeekS AI Ромашки, вторая', 20000000);
    $b = $service($company('Василёк', [$vera]), null, 'SkeekS AI Василька', 20000000);
    $send = static function (array $data = [], array $files = []) use ($db): int {
        $chat = ChatApi::send($data + ['message' => 'Тайна Бориса', 'clientKey' => 'left-' . bin2hex(random_bytes(9))], $files)['chatId'];
        $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time(), 'deliveries' => 1], ['chat_id' => $chat])->execute();
        return $chat;
    };
    $count = static fn(int $user, int $deal): int => (int)(new Query())->from(ChatApi::CHAT)->where(['owner_id' => $user, 'space_deal_id' => $deal])->count();
    $left = static fn(): array => array_column(ClientLeft::people(), 'chats', 'person');

    $as($boss, $a);
    $project = (int)Projects::create(['name' => 'Общий'])['id'];
    Projects::addMember($project, $boris);
    $send();
    $as($anna, $a);
    $send();
    $as($boris, $a);
    $one = $send([], [['name' => 'a.txt', 'bytes' => 'вложение Бориса']]);
    $send(['project' => $project]);
    $as($boris, $a2);
    $send();
    $as($vera, $b);
    $send();

    // ---------- nobody has left ----------
    $as($boss, $a);
    $ok($left() === [], 'everybody still uses the service: there is nobody in the list');
    $ok($code(static fn() => ClientLeft::delete($boris, 2)) === 404 && $count($boris, $a) === 2, 'chats of somebody who uses it cannot be deleted for him');

    // ---------- Boris leaves ----------
    $revoke = static fn(int $user) => $db->createCommand()->delete('{{%cms_client_access}}', ['cms_user_id' => $user])->execute();
    $revoke($boris);
    $list = ClientLeft::people();
    $ok(array_column($list, 'chats', 'person') === [$boris => 2] && array_keys($list[0]) === ['person', 'name', 'chats'], 'he is in the list with the number of his chats in this service');
    $ok(!str_contains(json_encode($list, JSON_UNESCAPED_UNICODE), 'Тайна') && $code(static fn() => ChatApi::chat($one)) === 404, 'not a word of them: no titles in the list, the chat itself does not open');
    $mine = static fn(int $deal): ?int => array_column(Clients::profiles(), 'left', 'key')[$deal] ?? null;
    $ok($mine($a) === 1, 'the window of the one who answers knows there is somebody');
    $as($anna, $a);
    $ok($mine($a) === 0 && $code(static fn() => ClientLeft::people()) === 403 && $code(static fn() => ClientLeft::delete($boris, 2)) === 403 && $count($boris, $a) === 2, 'an ordinary colleague neither sees nor deletes them');
    $as($vera, $b);
    $ok($code(static fn() => ClientLeft::people()) === 403, 'nor does another company');
    $as(1);
    $ok($code(static fn() => ClientLeft::people()) === 403, 'nor a request outside a service');

    // ---------- the list has changed ----------
    $as($boss, $a);
    $ok($code(static fn() => ClientLeft::delete($boris, 1)) === 409 && $count($boris, $a) === 2, 'another number of chats than was shown: asked again');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'running'], ['chat_id' => $one])->execute();
    $ok($code(static fn() => ClientLeft::delete($boris, 2)) === 409 && $count($boris, $a) === 2, 'a run is going: nothing is deleted');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded'], ['chat_id' => $one])->execute();
    $grant = $allow($boris, null, $firm);
    $ok($code(static fn() => ClientLeft::delete($boris, 2)) === 404 && $count($boris, $a) === 2, 'he has got his access back: his chats are his');
    $grant->delete();

    // ---------- the deletion ----------
    $asked = [];
    $ok(ClientLeft::delete($boris, 2) === ['deleted' => 2] && $count($boris, $a) === 0 && $left() === [], 'his chats of this service are gone');
    $ok(!(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $one])->exists() && count(array_filter($asked, static fn(string $q): bool => str_starts_with($q, 'DELETE /workspaces/'))) === 2, 'with messages and attachments; the executor is told of both drafts');
    $ok($count($boris, $a2) === 1 && $count($anna, $a) === 1 && $count($boss, $a) === 1, 'his chats in the other service of the company and chats of colleagues stay');
    $ok(Projects::row($project)['state'] === Projects::ACTIVE, 'the project he worked in stays');
    $log = (string)(new Query())->from('{{%cms_log}}')->where(['like', 'comment', 'удалил чаты человека без доступа'])->orderBy(['id' => SORT_DESC])->select('comment')->scalar();
    $ok(str_contains($log, 'Борис') && str_contains($log, 'чатов — 2') && !str_contains($log, 'Тайна'), 'the feed of the service says whose and how many');

    // ---------- a blocked account, the deletion of one's own ----------
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 0], ['id' => $anna])->execute();
    $ok($left() === [$anna => 1], 'a blocked account has left too');
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 1], ['id' => $anna])->execute();
    $as($anna, $a);
    $own = $send();
    ChatApi::delete($own);
    $as($vera, $b);
    $ok($count($anna, $a) === 1 && $code(static fn() => ChatApi::delete($one)) === 404, 'an ordinary deletion works as before: one\'s own, and nobody else\'s');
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
