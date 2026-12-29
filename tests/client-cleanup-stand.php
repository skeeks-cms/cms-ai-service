<?php
/**
 * Chats and files after the term of a client's service (ClientCleanup), on the local stand in a transaction that is rolled back: off by default; the letters and their days; a
 * service prolonged at any moment, also between the plan and the deletion; what goes and what stays; other services; terms that were over before; a chat deleted by its owner.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-cleanup-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientCleanup;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ExecutorClient;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use skeeks\cms\ai\service\Workspace;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

Yii::$app->set('jobs', new class {
    public function push(string $type, array $payload, array $options = []): object { return (object)['id' => null]; }
});
Yii::$app->params['cmsAiExtensions'] = [];
final class CleanupLetters extends yii\mail\BaseMailer
{
    public $messageClass = CleanupLetter::class;
    public static array $sent = [];
    protected function sendMessage($message) { self::$sent[] = $message; return true; }
}
final class CleanupLetter extends yii\mail\BaseMessage
{
    public array $is = [];
    public function __call($name, $params) { if (str_starts_with($name, 'set')) { $this->is[lcfirst(substr($name, 3))] = $params[0]; return $this; } return parent::__call($name, $params); }
    public function getCharset() {} public function setCharset($v) { return $this; } public function getFrom() {} public function setFrom($v) { return $this; } public function getTo() { return $this->is['to']; }
    public function setTo($v) { $this->is['to'] = $v; return $this; } public function getReplyTo() {} public function setReplyTo($v) { return $this; } public function getCc() {} public function setCc($v) { return $this; }
    public function getBcc() {} public function setBcc($v) { return $this; } public function getSubject() { return $this->is['subject']; } public function setSubject($v) { $this->is['subject'] = $v; return $this; }
    public function setTextBody($v) { $this->is['text'] = $v; return $this; } public function setHtmlBody($v) { return $this; } public function attach($f, array $o = []) {} public function attachContent($c, array $o = []) {}
    public function embed($f, array $o = []) {} public function embedContent($c, array $o = []) {} public function toString() { return ''; }
}
Yii::$app->set('mailer', new CleanupLetters());
$asked = [];
$silent = false;
ExecutorClient::$transport = static function (string $method, string $path, array $headers = [], $body = null) use (&$asked, &$silent): array {
    $asked[] = [$method, $path, $body === null ? null : json_decode((string)$body, true)];
    return $silent ? [0, [], null] : ($method === 'PUT' && str_starts_with($path, '/store/')
        ? [200, [], json_encode(['key' => substr($path, 7) . '/' . hash('sha256', $body), 'sha256' => hash('sha256', $body), 'size' => strlen($body)])] : [200, [], '{"state":"trashed","files":[],"items":[]}']);
};
$checks = $exit = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$transaction = $db->beginTransaction();
try {
    $openType();
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'failed'], ['status' => ChatApi::ACTIVE])->execute();
    // Only the services made here: the ones of the stand are far from their ends.
    $db->createCommand('UPDATE {{%cms_deal}} d INNER JOIN ' . UnitAccount::ACCOUNT . ' a ON a.cms_deal_id = d.id SET d.end_at = NULL')->execute();
    [$anna, $boris, $vera, $gleb] = [$person('Анна'), $person('Борис'), $person('Вера'), $person('Глеб')];
    foreach (['anna' => $anna, 'boris' => $boris, 'vera' => $vera] as $name => $id) {
        $db->createCommand()->insert('{{%cms_user_email}}', ['cms_user_id' => $id, 'cms_site_id' => (new Query())->from('{{%cms_user}}')->where(['id' => $id])->select('cms_site_id')->scalar(), 'value' => "$name-cleanup@example.test", 'sort' => 1])->execute();
    }
    $firm = $company('Ромашка', [$anna, $boris]);
    $a = $service($firm, null, 'SkeekS AI Ромашки', 20000000);
    $b = $service($company('Василёк', [$vera]), null, 'SkeekS AI Василька', 20000000);
    $day = static fn(string $at): int => (new DateTimeImmutable($at, UnitAccount::dayZone()))->getTimestamp();
    $end = $day('2027-03-10 23:59:59');
    $over = static fn(int $deal, ?int $end) => $db->createCommand()->update('{{%cms_deal}}', ['end_at' => $end], ['id' => $deal])->execute();
    $message = static fn(array $files = [], array $data = []): array => ChatApi::send($data + ['message' => 'Поручение', 'clientKey' => 'cleanup-' . bin2hex(random_bytes(9))], $files);
    $done = static fn() => $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time(), 'deliveries' => 1], ['status' => ChatApi::ACTIVE])->execute();
    $have = static fn(int $deal): array => [(int)(new Query())->from(ChatApi::CHAT)->where(['space_deal_id' => $deal])->count(), (int)(new Query())->from(Projects::TABLE)->where(['space_deal_id' => $deal])->count()];
    $step = static fn(int $deal, int $now): ?string => array_column(ClientCleanup::plan($now), 'step', 'deal')[$deal] ?? null;
    $letters = static function (): array { $r = array_map(static fn($m) => $m->is, CleanupLetters::$sent); CleanupLetters::$sent = []; return $r; };

    // ---------- a chat deleted by its owner ----------
    $as($anna, $a);
    $project = (int)Projects::create(['name' => 'Договоры'])['id'];
    $one = $message([['name' => 'own.txt', 'bytes' => 'только здесь'], ['name' => 'both.txt', 'bytes' => 'в двух чатах']])['chatId'];
    $done();
    $two = $message([['name' => 'both.txt', 'bytes' => 'в двух чатах']])['chatId'];
    $done();
    $asked = [];
    ChatApi::delete($one);
    $ok($asked[0][0] === 'DELETE' && $asked[0][2] === ['objects' => [hash('sha256', 'только здесь')]], 'a deleted chat takes the attachments nobody else has, one of another chat stays');
    $inside = $message([], ['project' => $project])['chatId'];
    $done();
    $as($boris, $a);
    $mine = $message()['chatId'];
    $done();
    $code = 0;
    try {
        ChatApi::delete($two);
    } catch (yii\web\HttpException $e) {
        $code = $e->statusCode;
    }
    $ok($code === 404, 'a colleague cannot delete, nor see, somebody else\'s chat of the same service');
    $as($vera, $b);
    $message();
    $done();
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 0], ['cms_deal_id' => $b])->execute();

    // ---------- off ----------
    skeeks\cms\ai\service\Space::enter(null);
    $over($b, null);
    $over($a, $end);
    $was = $have($a);
    $asked = [];
    foreach ([[], ['days' => 5], ['days' => 5, 'delete' => true], ['delete' => true, 'since' => 'завтра'], ['since' => '2027-01-01']] as $params['client']['cleanup']) {
        ClientCleanup::run($day('2027-06-01 12:00'));
    }
    $ok($have($a) === $was && !$letters() && !$asked && ClientCleanup::until($a, $end) === null && !(new Query())->from(ClientCleanup::TABLE)->where(['cms_deal_id' => $a])->exists(), 'not switched on as a whole: no letter, no row, nothing deleted, months after the end');
    $plan = ClientCleanup::plan($day('2027-03-20 12:00'));
    $ok(count($plan) === 1 && $plan[0]['deal'] === $a && $plan[0]['chats'] === 3 && $plan[0]['people'] === 2, 'but the plan shows what would go: ' . $plan[0]['chats'] . ' chats, ' . $plan[0]['projects'] . ' projects');

    // ---------- letters ----------
    $params['client']['cleanup'] = ['days' => 5, 'delete' => true, 'since' => '2027-01-01'];
    $ok($step($a, $day('2027-02-20 12:00')) === null, 'far from the end: nothing');
    ClientCleanup::run($day('2027-03-08 03:00'));
    $ok(!$letters(), 'no letters at night');
    ClientCleanup::run($day('2027-03-08 10:00'));
    ClientCleanup::run($day('2027-03-08 10:15'));
    $sent = $letters();
    $ok(count($sent) === 2 && $sent[0]['to'] === 'anna-cleanup@example.test' && str_contains($sent[0]['text'], 'заканчивается 10 марта') && str_contains($sent[0]['text'], 'ещё 5 дней, до 15 марта включительно'), 'before the end, once, to everybody who uses the service');
    ClientCleanup::run($day('2027-03-11 09:05'));
    ClientCleanup::run($day('2027-03-12 12:00'));
    $sent = $letters();
    $ok(count($sent) === 2 && str_contains($sent[0]['text'], 'закончился 10 марта. Чаты, проекты и файлы мы храним до 15 марта включительно'), 'at the end, with the day');
    $as($anna, $a);
    $reason = Clients::stopped($a, $day('2027-03-12 12:00'));
    $ok(str_contains((string)$reason, 'храним до 15 марта включительно') && str_contains((string)$reason, 'открыть и скачать'), 'the window says the same: ' . $reason);
    $over($a, time() - 60);
    $ok(str_contains(json_encode(ChatApi::chat($inside), JSON_UNESCAPED_UNICODE), 'Поручение') && is_array(Workspace::listing(null, $project)['files']), 'in these days chats and files are open');
    $refused = 0;
    try {
        $message([], ['chatId' => $inside]);
    } catch (yii\web\HttpException $e) {
        $refused = $e->statusCode;
    }
    $ok($refused >= 400, 'new orders are not taken');
    ChatApi::delete($two);
    $over($a, $end);
    skeeks\cms\ai\service\Space::enter(null);
    ClientCleanup::run($day('2027-03-14 11:00'));
    $ok(!$letters(), 'the last letter does not go too early');
    ClientCleanup::run($day('2027-03-14 13:00'));
    $sent = $letters();
    $ok(count($sent) === 2 && str_contains($sent[0]['text'], '15 марта последний день') && $sent[0]['subject'] === 'SkeekS AI: 15 марта последний день хранения файлов', 'a day before, the last one: ' . $sent[0]['subject']);
    ClientCleanup::run($day('2027-03-15 23:30'));
    $ok($have($a)[0] === 2, 'the last day itself: everything is in place');

    // ---------- prolonged ----------
    $now = $day('2027-03-16 00:20');
    $ok($step($a, $now) === 'delete', 'the day after: to be deleted');
    $savepoint = $db->beginTransaction();
    UnitAccount::grant((int)UnitCrm::account($a)['id'], 1000, UnitAccount::formKey(), ['termEnd' => $day('2027-04-15 23:59:59'), 'userId' => 1]);
    $erase = (new ReflectionMethod(ClientCleanup::class, 'erase'))->invoke(null, $a, $end, $now);
    ClientCleanup::run($now);
    $ok($erase === false && $have($a)[0] === 2 && $step($a, $now) === null, 'prolonged between the plan and the deletion: nothing is deleted');
    $savepoint->rollBack();
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'running'], ['chat_id' => $mine])->execute();
    ClientCleanup::run($now);
    $ok($have($a)[0] === 2, 'a run is going: it waits');
    $done();

    // ---------- another service of the client ----------
    $savepoint = $db->beginTransaction();
    $new = $service($firm, null, 'SkeekS AI Ромашки, новая', 1000);
    $over($new, null);
    $ok($step($a, $now) === 'held' && ClientCleanup::run($now)['held'] === 1 && $have($a)[0] === 2, 'the company has a new service instead: an employee decides, nothing goes by itself');
    ClientCleanup::release($a, $now);
    $ok($step($a, $now) === 'delete', 'let go by an employee: the days go on');
    $savepoint->rollBack();
    $params['client']['cleanup']['keep'] = [$a];
    $ok($step($a, $now) === 'kept' && ClientCleanup::run($now)['deleted'] === 0 && $have($a)[0] === 2 && ClientCleanup::until($a, $end) === null, 'the studio\'s own service is never touched');
    unset($params['client']['cleanup']['keep']);

    // ---------- the deletion ----------
    $studio = (int)(new Query())->from(ChatApi::CHAT)->where(['space_deal_id' => null])->count();
    $entries = (int)(new Query())->from(UnitAccount::ENTRY)->where(['account_id' => UnitCrm::account($a)['id']])->count();
    $db->createCommand()->insert('{{%cms_ai_project_target}}', ['ai_project_id' => $project, 'kind' => 'quick_site', 'record_id' => 987654, 'created_by' => $anna, 'created_at' => time()])->execute();
    $db->createCommand()->insert(Clients::SITE, ['cms_deal_id' => $a, 'kind' => 'quick_site', 'record_id' => 987654, 'created_by' => 1, 'created_at' => time()])->execute();
    $sites = $db->getTableSchema('{{%hosting_quick_site}}') ? (new Query())->from('{{%hosting_quick_site}}')->count() : null;
    [$others, $projects] = [$have($b), array_map('intval', (new Query())->from(Projects::TABLE)->where(['space_deal_id' => $a])->select('id')->column())];
    $asked = [];
    $silent = true;
    $summary = ClientCleanup::run($now);
    $ok($summary['deleted'] === 1 && $have($a) === [0, 0] && !(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => [$inside, $mine]])->exists() && !(new Query())->from(ChatApi::RUN)->where(['space_deal_id' => $a])->exists(), 'chats, messages, runs and projects are gone');
    $ok(!(new Query())->from(Workspace::TABLE)->where(['ai_project_id' => $projects])->exists() && !(new Query())->from('{{%cms_ai_project_target}}')->where(['ai_project_id' => $projects])->exists() && !Clients::siteSpace('quick_site', 987654), 'and what hangs on them; the site is free for another assistant');
    $row = static fn(): array => (new Query())->from(ClientCleanup::TABLE)->where(['cms_deal_id' => $a])->one();
    $ok($row()['state'] === 'files', 'the executor does not answer: the folders wait for the next pass');
    $silent = false;
    $asked = [];
    ClientCleanup::run($now + 900);
    $ok($row()['state'] === 'done' && count($asked) === count($projects) && $asked[0][2] === ['reason' => 'service_ended'] && !array_diff(array_map(static fn($q) => (int)explode('/', $q[1])[2], $asked), $projects), 'then every folder goes to its trash');
    $asked = [];
    ClientCleanup::run($now + 86400);
    $ok(!$asked && !$letters() && ClientCleanup::until($a, $end) === null, 'and nothing is done twice');
    $ok($have($b) === $others && (int)(new Query())->from(ChatApi::CHAT)->where(['space_deal_id' => null])->count() === $studio, 'another company, whose units are over but not the term, and the chats of employees are whole');
    $ok(UnitCrm::account($a) !== null && (int)(new Query())->from(UnitAccount::ENTRY)->where(['account_id' => UnitCrm::account($a)['id']])->count() === $entries && ($sites === null || (int)(new Query())->from('{{%hosting_quick_site}}')->count() === (int)$sites),
        'the service, its journal of units and every site stay');
    $over($a, time() + 86400 * 30);
    $as($anna, $a);
    $ok($message()['status'] === 'queued', 'prolonged after all: the service works, from an empty place');
    $done();

    // ---------- terms that were over before it was switched on ----------
    skeeks\cms\ai\service\Space::enter(null);
    $over($a, null);
    $over($b, $day('2026-11-01 23:59:59'));
    $params['client']['cleanup']['since'] = '2027-05-10';
    $ok(ClientCleanup::plan($day('2027-05-10 12:00'))[0]['due'] === $day('2027-05-15 23:59:59'), 'the days of an old one are counted from the day it was switched on');
    foreach (['2027-05-20 12:00', '2027-05-20 12:15', '2027-05-20 12:30'] as $at) {
        ClientCleanup::run($day($at));
    }
    $sent = $letters();
    $ok(count($sent) === 2 && str_contains($sent[1]['text'], '21 мая последний день') && $have($b)[0] === 1, 'the pass was late: a letter still goes first and moves the day');
    ClientCleanup::run($day('2027-05-21 23:00'));
    $ok($have($b)[0] === 1, 'the day named in the letter is kept');
    ClientCleanup::run($day('2027-05-22 00:10'));
    $ok($have($b)[0] === 0, 'and then it is deleted');

    // ---------- nobody to write to ----------
    $c = $service($company('Лютик', [$gleb]), null, 'SkeekS AI Лютика', 20000000);
    $as($gleb, $c);
    $message();
    $done();
    skeeks\cms\ai\service\Space::enter(null);
    $over($c, $day('2027-05-12 23:59:59'));
    foreach (['05-13', '05-14', '05-15', '05-16', '05-17', '05-18', '05-19', '05-20', '05-25'] as $at) {
        ClientCleanup::run($day("2027-$at 13:00"));
    }
    $item = array_values(array_filter(ClientCleanup::plan($day('2027-05-25 14:00')), static fn($i) => $i['deal'] === $c))[0];
    $ok($have($c)[0] === 1 && $item['why'] !== null, 'no address: nothing is deleted without a letter, an employee sees why: ' . $item['why']);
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
