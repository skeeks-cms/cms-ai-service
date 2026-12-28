<?php
/**
 * What runs of clients work on and what they may cost (README, «Клиенты на ключе API»), on the local stand in a transaction that is rolled back: the list of
 * connections above everything else — a new chat, an old one, a confirmation, a message added on the way, the queue, the engine of a special work; the seeing model for
 * pictures; the money of a day and an account without it. Employees work as before.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-engines-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ClientModels;
use skeeks\cms\ai\service\ClientPictures;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ClientSpend;
use skeeks\cms\ai\service\EngineCheck;
use skeeks\cms\ai\service\EngineLimits;
use skeeks\cms\ai\service\Gifts;
use skeeks\cms\ai\service\RunJobHandler;
use skeeks\cms\ai\service\RunWork;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

final class SilentReporter implements skeeks\cms\job\contracts\JobReporterInterface
{
    public function setStage(string $stage, ?string $message = null): void {}
    public function setTotal(?int $total): void {}
    public function advance(int $by = 1): void {}
    public function countSuccess(int $by = 1): void {}
    public function countWarning(int $by = 1): void {}
    public function countError(int $by = 1): void {}
    public function countSkipped(int $by = 1): void {}
    public function info(string $message, array $context = []): void {}
    public function warning(string $message, array $context = []): void {}
    public function error(string $message, array $context = []): void {}
    public function itemError(string $itemType, $itemId, string $message, array $row = []): void {}
    public function heartbeat(): void {}
    public function isCancelled(): bool { return false; }
    public function addArtifact(string $type, string $path, array $options = []): skeeks\cms\job\models\CmsJobRunArtifact { throw new LogicException('Not here.'); }
    public function setResult(array $result): void {}
}

$params['executorUrl'] = 'http://127.0.0.1:18795';
Yii::$app->set('jobs', new class {
    public function push(string $type, array $payload, array $options = []): object { return (object)['id' => null]; }
});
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
$n = 0;
$send = static function (array $data = [], array $files = []) use (&$n): array {
    return ChatApi::send($data + ['message' => 'Поручение', 'clientKey' => 'engines-' . getmypid() . '-' . str_pad((string)++$n, 8, '0', STR_PAD_LEFT)], $files);
};
$settled = static fn(array $more = []) => $db->createCommand()->update(ChatApi::RUN, $more + ['status' => 'succeeded', 'finished_at' => time()], ['status' => ChatApi::ACTIVE])->execute();
$run = static fn(int $id): array => (new Query())->from(ChatApi::RUN)->where(['id' => $id])->one();
$runs = static fn(): int => (int)(new Query())->from(ChatApi::RUN)->count();
$last = static fn(int $chat): string => (string)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat])->orderBy(['id' => SORT_DESC])->select('text')->scalar();
$transaction = $db->beginTransaction();
try {
    $openType();
    $db->createCommand()->delete(Gifts::TABLE)->execute();
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'failed'], ['status' => ChatApi::ACTIVE])->execute();
    $db->createCommand()->update(ChatApi::RUN, ['finished_at' => time() - 3 * 86400], ['>=', 'finished_at', time() - 2 * 86400])->execute();
    [$anna, $new] = [$person('Анна'), $person('Новый')];
    $a = $service($company('Ромашка', [$anna]), null, 'SkeekS AI Ромашки', 50000000);
    $as($anna, $a);

    $params['client']['limits'] = ['parallel' => 0];

    // ---------- before the switch: a client on the subscription of the studio ----------
    $ok(array_keys(ClientModels::all()) === ['fast', 'standard', 'strong'], 'no list in the params: every model, as before');
    $old = $send(['model' => 'standard']);
    $settled();
    $queued = $send(['model' => 'standard']);

    // ---------- the switch ----------
    $params['engines'][] = 'claude-key';
    $params['models'] += ['pro' => ['title' => 'Vendor Pro', 'engine' => 'claude-key', 'input' => 1.32, 'cached' => 0.044, 'output' => 3.96], 'flash' => ['title' => 'Vendor Flash', 'engine' => 'claude-key', 'input' => 0.3, 'cached' => 0.006, 'output' => 1.2]];
    $params['engineModels']['claude-key'] = 'flash';
    $params['client']['engines'] = ['claude-key'];
    $ok(ClientModels::all() === [] && $code(fn() => $send()) === 409, 'the list alone, the models forgotten: nothing is offered, nothing goes to the subscription');
    $params['client']['models'] = ['standard' => ['title' => 'SkeekS AI', 'engine' => 'claude-key', 'model' => 'pro', 'pictures' => 'flash'], 'strong' => ['title' => 'Сильная', 'engine' => 'codex', 'model' => 'secret-fast']];
    $blank = ChatApi::blank();
    $ok(array_column($blank['models'], 'title', 'code') === ['standard' => 'SkeekS AI'] && $blank['model'] === 'standard' && !preg_match('/codex|claude|flash|vendor/i', json_encode($blank, JSON_UNESCAPED_UNICODE)), 'a row on the subscription is left out though it is in the params, no engine is named');
    $fresh = $send();
    $ok($run($fresh['id'])['engine'] === 'claude-key' && $run($fresh['id'])['model'] === 'pro', 'a new chat is on the key');
    $settled(['status' => 'succeeded']);

    // ---------- what was begun before ----------
    $before = $runs();
    $state = ChatApi::chat($old['chatId']);
    $ok($state['modelNotice'] === ClientModels::GONE && $state['model'] === null && $code(fn() => $send(['chatId' => $old['chatId']])) === 409 && $text === ClientModels::GONE && $code(fn() => $send(['chatId' => $old['chatId'], 'model' => 'standard'])) === 409 && $runs() === $before, 'an old chat is read, says why, and takes nothing');
    $db->createCommand()->update(ChatApi::CHAT, ['pending' => json_encode(['id' => 'p-1', 'tool' => 'cms_tree_update', 'messageId' => 0, 'target' => ['kind' => 'site', 'record' => 'quick_site:1']])], ['id' => $old['chatId']])->execute();
    $ok($code(fn() => ChatApi::confirm($old['chatId'], 'p-1')) === 409 && $text === ClientModels::GONE && $runs() === $before, 'a step waiting for its button there is not run either');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'running', 'finished_at' => null], ['id' => $old['id']])->execute();
    ChatApi::steer($old['chatId'], $old['id'], 'И ещё одно');
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['id' => $old['id']])->execute();
    ChatApi::followUp($run($old['id']));
    $ok($runs() === $before && str_contains($last($old['chatId']), 'ответить не могу'), 'a message added to the last run of the old connection is answered by words, not by a run');

    // The queue: written before the switch, not handed over yet, and one given back by an executor.
    $handler = new RunJobHandler();
    $job = static function (int $id) use ($db, $handler): void {
        $record = new skeeks\cms\job\models\CmsJobRun();
        $record->setAttributes(['uid' => bin2hex(random_bytes(16)), 'job_type' => ChatApi::JOB_TYPE, 'job_version' => 1, 'status' => 'running', 'queue_name' => 'ai-agent', 'visibility' => 'admin', 'trigger_type' => 'manual', 'priority' => 0, 'attempt' => 1, 'max_attempts' => 3, 'available_at' => 0, 'overlap_policy' => 'allow', 'payload_json' => json_encode(['run' => $id]), 'created_at' => time()], false);
        $record->save(false);
        $db->createCommand()->update(ChatApi::RUN, ['job_run_id' => $record->id], ['id' => $id])->execute();
        $handler->run(new skeeks\cms\job\runtime\JobContext(['run' => $record]), new SilentReporter());
    };
    foreach ([0, 1] as $deliveries) {
        $db->createCommand()->update(ChatApi::RUN, ['status' => 'queued', 'finished_at' => null, 'lease' => null, 'deliveries' => $deliveries, 'contact_at' => time()], ['id' => $queued['id']])->execute();
        $job($queued['id']);
        $ok($run($queued['id'])['status'] === 'failed' && (int)$run($queued['id'])['deliveries'] === $deliveries && str_contains($last($queued['chatId']), 'помощник обновился'), $deliveries ? 'one given back by an executor is not handed over again' : 'an order that waited in the queue does not go out to the subscription');
    }

    // A special work with an engine of its own in the params.
    $work = new class extends RunWork { public function engine(): ?array { return ['engine' => 'codex', 'model' => 'secret-fast', 'effort' => '']; } };
    $before = $runs();
    $create = new ReflectionMethod(ChatApi::class, 'createRun');
    $create->setAccessible(true);
    $row = (new Query())->from(ChatApi::CHAT)->where(['id' => $fresh['chatId']])->one();
    $ok($code(fn() => $create->invoke(null, $row, (int)$run($fresh['id'])['message_id'], hash('sha256', 'x' . getmypid()), null, null, $work->engine())) === 409 && $runs() === $before, 'the engine of a special work is held by the same list');

    // ---------- pictures ----------
    $attach = static fn(int $message, string $name) => $db->createCommand()->insert(ChatApi::ATTACHMENT, ['message_id' => $message, 'name' => $name, 'size' => 10, 'kind' => 'file', 'mime' => 'x', 'sha256' => str_repeat('a', 64), 'store_key' => '1/' . str_repeat('a', 64)])->execute();
    $chosen = ClientModels::resolve('standard', null);
    $ok(ClientModels::forFiles($chosen, null, [['name' => 'Фото.JPG', 'path' => '/x']])['model'] === 'flash' && ClientModels::forFiles($chosen, null, [['name' => 'договор.docx'], ['name' => 'скан.pdf'], ['name' => 'знак.svg']])['model'] === 'pro', 'a picture goes to the model that sees, other files do not');
    $attach((int)$run($fresh['id'])['message_id'], 'vyveska.png');
    $next = $send(['chatId' => $fresh['chatId'], 'model' => 'standard']);
    $ok($run($next['id'])['model'] === 'flash' && $run($next['id'])['engine'] === 'claude-key', 'the next message without a file is about the same picture: the same model');
    $settled();
    $state = ChatApi::chat($fresh['chatId']);
    $ok($state['model'] === 'standard' && $state['modelNotice'] === null && !str_contains(json_encode($state['models']), 'flash'), 'he sees the same name all along');
    $other = $send(['model' => 'standard']);
    $ok($run($other['id'])['model'] === 'pro', 'another chat is on the main model');
    $settled();
    $params['client']['models']['standard']['pictures'] = 'no-such';
    $ok(ClientModels::all()['standard']['pictures'] === '' && ClientModels::forFiles(ClientModels::resolve('standard', null), null, [['name' => 'a.png']])['model'] === 'pro', 'a model that is not there is a mistake of the settings, the chat works');
    $params['client']['models']['standard']['pictures'] = 'flash';

    // ---------- money of a day ----------
    $db->createCommand()->update(ChatApi::RUN, ['cost_usd' => null, 'units' => 0], ['not', ['space_deal_id' => null]])->execute();
    $params['units']['runEstimate'] = 250000;
    $ok(ClientSpend::perDay() === null && ClientSpend::refusal() === null, 'no limit in the params: none');
    $params['client']['spend'] = ['perDay' => 1.0];
    $db->createCommand()->update(ChatApi::RUN, ['cost_usd' => 0.4, 'finished_at' => time()], ['id' => $fresh['id']])->execute();
    $db->createCommand()->update(ChatApi::RUN, ['cost_usd' => null, 'units' => 100000, 'finished_at' => time()], ['id' => $next['id']])->execute();
    $db->createCommand()->update(ChatApi::RUN, ['cost_usd' => 5, 'finished_at' => time() - 2 * 86400], ['id' => $other['id']])->execute();
    $ok(abs(ClientSpend::today()['spent'] - 0.5) < 0.0001, 'by the price, without it by units; yesterday is not in it');
    $first = $send();
    $ok(abs(ClientSpend::today()['reserved'] - 0.25) < 0.0001, 'a working run holds its estimate');
    $db->createCommand()->update(ChatApi::RUN, ['cost_usd' => 0.8], ['id' => $fresh['id']])->execute();
    $settled(['units' => 0]);
    $db->createCommand()->update(ChatApi::RUN, ['cost_usd' => 0.95], ['id' => $fresh['id']])->execute();
    $before = $runs();
    $ok($code(fn() => $send()) === 429 && str_contains($text, 'завтра') && $runs() === $before && ChatApi::blank()['limitNotice'] === $text, 'the day is over: refused before anything is written, the window knows it');
    $ok(!preg_match('/\$|доллар|предел расхода|движок|DeepSeek/iu', $text), 'no money and no supplier in the words for a client');
    $ok(ClientSpend::refusal(time() + 86400) === null, 'tomorrow it is open again');
    $phone($new, '+7 000 950-00-01');
    $params['client']['users'] = [$new];
    $as($new);
    Clients::open();
    $gifts = (int)(new Query())->from(Gifts::TABLE)->count();
    $ok($code(fn() => $send()) === 429 && (int)(new Query())->from(Gifts::TABLE)->count() === $gifts, 'a newcomer keeps his gift for tomorrow');
    $as(1);
    $studioPays = $service(null, 1, 'Услуга студии');
    $db->createCommand()->delete(UnitAccount::PROJECT, ['site_id' => (int)Yii::$app->skeeks->site->id])->execute();
    UnitAccount::bindProject((int)UnitCrm::account($studioPays)['id'], (int)Yii::$app->skeeks->site->id);
    $own = $send(['engine' => 'codex', 'model' => 'secret-fast']);
    $ok($run($own['id'])['engine'] === 'codex', 'an employee works on the subscription, whatever clients have spent');
    $settled();
    $params['client']['spend'] = ['perDay' => 'много'];
    $ok(ClientSpend::perDay() === 0.0, 'a limit that is not a number lets nothing through');

    // ---------- pictures: drawn with the studio's connection, paid in units ----------
    $as($anna, $a);
    $params['client']['spend'] = [];
    $db->createCommand()->update(ChatApi::RUN, ['images' => 0], ['not', ['space_deal_id' => null]])->execute();
    $balance = static fn(int $units) => $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => $units], ['cms_deal_id' => $a])->execute();
    $balance(500000);
    $sent = $send(['message' => 'Нарисуй']);
    $settled();
    $paint = $run($sent['id']);
    $ok(ClientPictures::forRun($paint) === ['left' => 5, 'why' => 'Юнитов на картинку не хватает: на остатке 500 тыс., а нужно 100 тыс. юнитов.'], 'without numbers in the params — as many as the units allow');
    $balance(99999);
    $ok(ClientPictures::forRun($paint)['left'] === 0 && str_contains(ClientPictures::forRun($paint)['why'], 'не хватает'), 'a unit short of one picture: none, and it is said why');
    $balance(5000000);
    $params['client']['pictures'] = ['perDay' => 10, 'perPerson' => 6];
    $db->createCommand()->update(ChatApi::RUN, ['images' => 4, 'finished_at' => time()], ['id' => $fresh['id']])->execute();
    $db->createCommand()->update(ChatApi::RUN, ['images' => 9], ['id' => $own['id']])->execute();
    $ok(ClientPictures::forRun($paint)['left'] === 2 && str_contains(ClientPictures::forRun($paint)['why'], ': 6.'), 'a person has his own number; pictures of employees are not in it');
    $db->createCommand()->update(ChatApi::RUN, ['images' => 5, 'finished_at' => time(), 'created_by' => $new], ['id' => $other['id']])->execute();
    $ok(ClientPictures::forRun($paint)['left'] === 1 && str_contains(ClientPictures::forRun($paint)['why'], 'на сегодня закончились'), 'the number of all clients is less: it rules');
    $ok(ClientPictures::forRun($paint, time() + 86400)['left'] === 6, 'tomorrow — anew');
    $db->createCommand()->update(ChatApi::RUN, ['free' => 'build'], ['id' => $other['id']])->execute();
    $ok(ClientPictures::forRun($paint)['left'] === 2 && ClientPictures::forRun(['free' => 'build'] + $paint) === null && ClientPictures::forRun($run($own['id'])) === null, 'a site the studio pays for is neither counted nor held, an employee is not held');
    $params['client']['pictures'] += ['engine' => 'codex', 'stopPercent' => 60];
    $db->createCommand()->delete(EngineLimits::TABLE)->execute();
    $ok(ClientPictures::forRun($paint)['left'] === 2, 'no figures of the connection: nothing is guessed');
    EngineLimits::report('codex', [['window' => 300, 'usedPercent' => 59, 'resetsAt' => time() + 3600, 'at' => time()]], time());
    $before = ClientPictures::forRun($paint)['left'];
    EngineLimits::report('codex', [['window' => 10080, 'usedPercent' => 60, 'resetsAt' => time() + 7200, 'at' => time()]], time());
    $ok($before === 2 && ClientPictures::forRun($paint) === ['left' => 0, 'why' => 'Создание картинок сейчас на паузе. Попробуйте позже.'], 'the studio has spent its share of the week: clients stop, employees go on');
    $db->createCommand()->delete(EngineLimits::TABLE)->execute();
    EngineLimits::record('codex', [], ['resetsAt' => time() + 3600], $run($own['id']));
    $ok(EngineLimits::ban('codex') !== null && ClientPictures::forRun($paint)['left'] === 0, 'the limit is over: no pictures');
    $after = $send(['message' => 'А теперь письмо']);
    $ok($run($after['id'])['status'] === 'queued' && $run($after['id'])['engine'] === 'claude-key', '…and the rest of the work goes on, it is on another connection');
    $settled();
    $db->createCommand()->delete(EngineLimits::TABLE)->execute();
    $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'units' => 214000, 'images' => 2], ['id' => $sent['id']])->execute();
    $stat = ((array)ChatApi::chat($sent['chatId'])['runStats'])[$paint['message_id']];
    $ok($stat['units'] === 214000 && $stat['images'] === 2 && $stat['imageUnits'] === 200000 && !isset($stat['tokens']), 'under the answer: the units and, of them, the pictures');
    $params['client']['pictures'] = [];
    $db->createCommand()->update(ChatApi::RUN, ['finished_at' => time() - 2 * 86400, 'free' => null, 'created_by' => $anna], ['id' => $other['id']])->execute();
    $db->createCommand()->update(ChatApi::RUN, ['units' => 0], ['id' => $sent['id']])->execute();

    // ---------- the administrators ----------
    $told = [];
    Yii::$app->set('notifications', new class($told) { public $kinds = []; private $told; public function __construct(&$told) { $this->told = &$told; } public function notify($ids, $kind, $data) { $this->told[$data['eventKey']] = $data['name']; } });
    $params['client']['spend'] = ['perDay' => 10];
    ClientSpend::tell();
    $ok($told === [], 'a tenth of the day: nothing is said');
    $params['client']['spend'] = ['perDay' => 1.3];
    ClientSpend::tell();
    ClientSpend::tell();
    $params['client']['spend'] = ['perDay' => 1];
    ClientSpend::tell();
    $ok(count($told) === 2 && str_contains(implode(' ', $told), 'исчерпан') && str_ends_with(array_key_first($told), ':near'), 'near the limit and at the end of it, once each: ' . implode(' | ', $told));

    // ---------- an account without money ----------
    $as($anna, $a);
    $params['client']['spend'] = [];
    $db->createCommand()->delete(EngineCheck::TABLE)->execute();
    $check = static fn(bool $available, int $at) => EngineCheck::accept('claude-key', ['status' => 'ok', 'at' => $at, 'balance' => ['available' => $available, 'amounts' => [['currency' => 'USD', 'total' => $available ? '9.00' : '0.00']]]]);
    $check(true, time() - 100);
    $ok(ClientSpend::refusal() === null, 'money is there');
    $check(false, time() - 50);
    $before = $runs();
    $ok($code(fn() => $send()) === 429 && str_contains($text, 'временно недоступен') && $runs() === $before, 'the supplier takes no requests: refused at once, no run and no units');
    $ok(ClientSpend::refusal(time() + 3600) === null, 'an old check says nothing');
    $check(true, time());
    $ok($code(fn() => $send()) === 200, 'the account is filled up: it works by itself');
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    $exit = 1;
    echo $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . (str_starts_with($e->getMessage(), 'FAILED') ? "last text: $text\n" : $e->getTraceAsString() . "\n");
} finally {
    $transaction->rollBack();
}
exit($exit);
