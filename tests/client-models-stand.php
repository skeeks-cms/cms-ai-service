<?php
/**
 * Which model does an order of a client and what going on after a break costs (platform-plan crm/ai-client.md, «Короткое начало поручения»), on
 * the local stand in a transaction that is rolled back: a model that is not for a site, not for free units; a chat that already works with one;
 * direct orders; the advice to an employee; the origin of units by the journal; the estimate, its thresholds and its words.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/client-models-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\Clients;
use skeeks\cms\ai\service\ClientText;
use skeeks\cms\ai\service\Gifts;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\ProjectTargets;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

/** A quick site open to everybody here; `$closed` — its state. */
final class OpenSite extends skeeks\cms\ai\service\TargetKind
{
    public static bool $closed = false;
    public string $title = 'Быстрый сайт';
    public function describe(int $id, int $user): ?array { return ['name' => 'site' . $id . '.example', 'url' => 'https://site' . $id . '.example', 'address' => 'https://site' . $id . '.example', 'card' => null, 'state' => self::$closed ? self::CLOSED : self::READY, 'status' => '', 'reason' => 'Сайт выключен.']; }
    public function describeFor(int $id, int $deal): ?array { return $this->describe($id, 0); }
    public function issue(int $id, int $seconds, string $ref): array { throw new LogicException('Not here.'); }
    public function revoke(int $id, string $ref): void {}
    public function offered(int $user): bool { return true; }
    public function search(string $q, int $limit, int $user, array $except = []): array { return [1 => 'site1.example']; }
}

$params['executorUrl'] = 'http://127.0.0.1:18795';
Yii::$app->params['cmsAiTargets'] = ['kinds' => ['quick_site' => ['class' => OpenSite::class]]];
Yii::$app->set('jobs', new class {
    private int $n = 0;
    public function push(string $type, array $payload, array $options = []): object { return (object)['id' => 985000000 + getmypid() % 10000 * 1000 + ++$this->n]; }
    public function cancel($job, $userId = null): void {}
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
$send = static function (array $data = []) use (&$n): array {
    return ChatApi::send($data + ['message' => 'Поручение', 'clientKey' => 'models-' . getmypid() . '-' . str_pad((string)++$n, 8, '0', STR_PAD_LEFT)], []);
};
$settled = static fn() => $db->createCommand()->update(ChatApi::RUN, ['status' => 'succeeded', 'finished_at' => time()], ['status' => ChatApi::ACTIVE, 'created_by' => (int)Yii::$app->user->id])->execute();
$models = static fn(array $state): array => array_column($state['models'], null, 'code');
$runs = static fn(): int => (int)(new Query())->from(ChatApi::RUN)->count();
$chatRow = static fn(int $id): array => (new Query())->from(ChatApi::CHAT)->where(['id' => $id])->one();
$rule = static function (string $model, string $name, $value = false) use (&$params): void {
    $params['client']['models'][$model][$name] = $value;
};
$transaction = $db->beginTransaction();
try {
    $openType();
    $db->createCommand()->delete(Gifts::TABLE)->execute();
    [$anna, $new] = [$person('Анна'), $person('Новый')];
    $firm = $company('Ромашка', [$anna]);
    $a = $service($firm, null, 'SkeekS AI Ромашки', 5000000);
    $as($anna, $a);
    $with = Projects::create(['name' => 'Сайт'])['id'];
    $without = Projects::create(['name' => 'Тексты'])['id'];
    $site = static fn(int $project, bool $on) => $on
        ? $db->createCommand()->insert(ProjectTargets::TABLE, ['ai_project_id' => $project, 'kind' => 'quick_site', 'record_id' => 1, 'created_at' => time()])->execute()
        : $db->createCommand()->delete(ProjectTargets::TABLE, ['ai_project_id' => $project])->execute();
    $db->createCommand()->insert(Clients::SITE, ['cms_deal_id' => $a, 'kind' => 'quick_site', 'record_id' => 1, 'created_at' => time()])->execute();
    $site($with, true);

    // ---------- no rules: as before ----------
    $blank = ChatApi::blank($with);
    $ok($blank['project']['target']['closed'] === null && array_column($blank['models'], 'available') === [true, true, true] && $blank['modelNotice'] === null && !isset($blank['models'][0]['reason']), 'no rule in the params: every model, a site or not');
    $kept = $send(['project' => $with, 'model' => 'fast'])['chatId'];
    $settled();
    $ok($chatRow($kept)['effort'] === 'low', 'a chat of the site on the first model');

    // ---------- a model that is not for a site ----------
    $rule('fast', 'site');
    $blank = ChatApi::blank($with);
    $ok(!$models($blank)['fast']['available'] && $models($blank)['fast']['reason'] === 'Для работы с сайтом нужна «Стандартная».' && $models($blank)['fast']['note'] === 'не для сайта' && $blank['model'] === 'standard' && $models($blank)['strong']['available'], 'a new chat of a project with a site: it is in the list with the reason, another is chosen');
    $ok($models(ChatApi::blank($without))['fast']['available'] && $models(ChatApi::blank())['fast']['available'], 'without a site, in a project or out of it, it is as the others');
    $before = $runs();
    $ok($code(fn() => $send(['project' => $with, 'model' => 'fast'])) === 409 && $text === 'Для работы с сайтом нужна «Стандартная».' && $runs() === $before, 'a direct order with it is refused, nothing is written');
    $params['client']['defaultModel'] = 'fast';
    $ok(ChatApi::blank($with)['model'] === 'standard' && ChatApi::blank($without)['model'] === 'fast', 'also when it is the default one: a fitting one for the site');
    $made = $send(['project' => $with])['chatId'];
    $settled();
    $ok($chatRow($made)['effort'] === 'high', 'an order without a model in a new chat of the site takes the fitting one');
    $params['client']['defaultModel'] = 'standard';
    OpenSite::$closed = true;
    $ok($models(ChatApi::blank($with))['fast']['available'] && $code(fn() => $send(['project' => $with, 'model' => 'fast'])) === 200, 'the site is closed: nothing to spoil, no rule');
    $settled();
    OpenSite::$closed = false;

    // ---------- the chat worked with it before ----------
    $state = ChatApi::chat($kept);
    $ok($state['model'] === 'standard' && $state['modelNotice'] === 'Для работы с сайтом «Быстрая» не подходит. Следующее поручение выполнит «Стандартная».' && $chatRow($kept)['effort'] === 'low', 'a chat on it: the other one is offered and it is said, the chat itself is not changed');
    $before = $runs();
    $ok($code(fn() => $send(['chatId' => $kept])) === 409 && $code(fn() => $send(['chatId' => $kept, 'model' => 'fast'])) === 409 && $runs() === $before && $chatRow($kept)['effort'] === 'low', 'an order without a model or with it is refused: nothing is replaced in silence');
    $ok($send(['chatId' => $kept, 'model' => 'standard'])['chatId'] === $kept && $chatRow($kept)['effort'] === 'high', 'with the offered one it goes on');
    $settled();
    $ok(ChatApi::chat($kept)['modelNotice'] === null, 'and there is nothing to say any more');
    $moved = $send(['project' => $without, 'model' => 'fast', 'clientKey' => $key = 'models-repeat-' . str_repeat('r', 10)]);
    $settled();
    $site($with, false);
    $site($without, true);
    $ok(ChatApi::chat($moved['chatId'])['model'] === 'standard' && $code(fn() => $send(['chatId' => $moved['chatId'], 'model' => 'fast'])) === 409, 'a site connected to the project of such a chat: from the next order on');
    $ok($send(['project' => $without, 'model' => 'fast', 'clientKey' => $key])['id'] === $moved['id'], 'a repeat of the order that was taken gets its run');
    $site($without, false);
    $site($with, true);
    $ok(ChatApi::chat($moved['chatId'])['model'] === 'fast' && ChatApi::chat($moved['chatId'])['modelNotice'] === null, 'the site is taken away: the chat is on its own model again');
    $rule('standard', 'site');
    $only = ChatApi::blank($with);
    $ok($only['model'] === 'strong' && $models($only)['fast']['reason'] === 'Для работы с сайтом нужна «Сильная».', 'two rules: the one that is left');
    $rule('strong', 'site');
    $none = ChatApi::blank($with);
    $ok($none['model'] === 'standard' && $models($none)['standard']['reason'] === 'Для работы с сайтом эта модель не подходит.' && $code(fn() => $send(['project' => $with])) === 409, 'no model for a site at all: refused with words');
    $rule('standard', 'site', true);
    $rule('strong', 'site', true);

    // ---------- an employee is only advised ----------
    $studioPays = $service(null, 1, 'Услуга студии');
    $db->createCommand()->delete(UnitAccount::PROJECT, ['site_id' => (int)Yii::$app->skeeks->site->id])->execute();
    UnitAccount::bindProject((int)UnitCrm::account($studioPays)['id'], (int)Yii::$app->skeeks->site->id);
    $as(1);
    $studio = Projects::create(['name' => 'Проект студии'])['id'];
    $ok(ChatApi::blank($studio)['modelHints'] === [], 'no site: no advice');
    $db->createCommand()->delete(ProjectTargets::TABLE, ['kind' => 'quick_site', 'record_id' => 1])->execute();
    $db->createCommand()->delete(Clients::SITE)->execute();
    $site($studio, true);
    $hints = ChatApi::blank($studio)['modelHints'];
    $ok(array_column($hints, 'effort', 'model') === ['secret-fast' => 'low', '' => 'low'] && str_contains($hints[0]['text'], 'справляется хуже'), 'one model under two names: the advice is about its effort');
    $params['client']['models']['fast']['model'] = 'secret-tiny';
    $params['models'] = ['secret-tiny' => ['title' => 'Vendor Tiny', 'engine' => 'codex', 'efforts' => ['low'], 'input' => 1, 'output' => 5]] + $params['models'];
    $hints = ChatApi::blank($studio)['modelHints'];
    $ok($hints === [['engine' => 'codex', 'model' => 'secret-tiny', 'effort' => null, 'text' => 'С сайтом эта модель справляется хуже. Лучше подойдёт «Vendor Fast».']], 'a model of its own: the better one is named');
    $own = $send(['project' => $studio, 'engine' => 'codex', 'model' => 'secret-tiny']);
    $ok($own['status'] === 'queued' && !array_key_exists('modelNotice', ChatApi::chat($own['chatId'])), 'and his order is taken');
    $settled();
    $params['client']['models']['fast']['model'] = 'secret-fast';

    $as($anna, $a);

    // ---------- free units ----------
    $rule('strong', 'gift');
    $ok($models(ChatApi::blank())['strong']['available'], 'units of a tariff: the rule of free units says nothing');
    $phone($new, '+7 000 950-00-01');
    $params['client']['users'] = [$new];
    $as($new);
    Clients::open();
    $blank = ChatApi::blank();
    $deals = static fn(int $user): array => array_map('intval', (new Query())->from('{{%cms_deal}}')->where(['cms_user_id' => $user, 'cms_deal_type_id' => UnitCrm::dealTypeId()])->select('id')->column());
    $ok(!$models($blank)['strong']['available'] && $models($blank)['strong']['note'] === 'с тарифом' && $code(fn() => $send(['model' => 'strong'])) === 409 && str_contains($text, 'после выбора тарифа') && $deals($new) === [], 'before the first message: closed, and a refused order makes no service');
    $first = $send();
    $settled();
    $gift = (int)UnitCrm::account($deals($new)[0])['id'];
    $ok(UnitAccount::origin($gift) === 'gift' && $code(fn() => $send(['model' => 'strong'])) === 409 && $code(fn() => $send(['model' => 'fast'])) === 200, 'only the gift in the journal: closed');
    $settled();
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 0], ['id' => $gift])->execute();
    $ok(UnitAccount::origin($gift) === 'gift', 'whatever is left of it');
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 500000], ['id' => $gift])->execute();
    UnitAccount::adjust($gift, -1000, UnitAccount::formKey(), 'проверка', 1);
    $ok(UnitAccount::origin($gift) === 'gift', 'a correction downwards adds nothing');
    UnitAccount::topup($gift, 1000, UnitAccount::formKey(), ['userId' => 1]);
    $ok(UnitAccount::origin($gift) === 'given' && $code(fn() => $send(['model' => 'strong'])) === 200, 'anything added since: open');
    $settled();
    $as(1);
    $guest = $person('Впущенный');
    $let = Gifts::letIn($guest, 500000, time() + 86400, $form = UnitAccount::formKey());
    $ok(Gifts::letIn($guest, 500000, time() + 86400, $form) === ['deal' => $let['deal'], 'repeated' => true], 'let in by an employee; the same form again finds it');
    $account = (int)UnitCrm::account($let['deal'])['id'];
    $as($guest, $let['deal']);
    $ok(UnitAccount::origin($account) === 'letin' && $models(ChatApi::blank())['strong']['available'], 'his units are told from a gift: the rule of the gift is not for him');
    $db->createCommand()->update(UnitAccount::ENTRY, ['source' => $form], ['account_id' => $account])->execute();
    $ok(UnitAccount::origin($account) === 'letin', 'also those of the former releases');
    $rule('strong', 'letIn');
    $ok(!$models(ChatApi::blank())['strong']['available'] && $code(fn() => $send(['model' => 'strong'])) === 409, 'a rule of its own closes it');
    $as(1);
    $plain = $service(null, $guest, 'Обычная');
    $ok(UnitAccount::origin((int)UnitCrm::account($plain)['id']) === 'given' && UnitAccount::origin(UnitAccount::open((int)$plain)) === 'given', 'a service made the ordinary way');
    $rule('strong', 'gift', true);
    $rule('strong', 'letIn', true);

    // ---------- going on after a break ----------
    $as($anna, $a);
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 5000000], ['cms_deal_id' => $a])->execute();
    $long = $send(['project' => $without, 'model' => 'standard']);
    $was = static function (int $tokens, int $ago, array $more = []) use ($db, $long): void {
        $db->createCommand()->update(ChatApi::RUN, $more + ['status' => 'succeeded', 'context' => json_encode(['lastInput' => $tokens]), 'finished_at' => time() - $ago], ['id' => $long['id']])->execute();
    };
    $resume = static fn(): ?array => ChatApi::chat($long['chatId'])['resume'];
    $was(113400, 3 * 3600);
    $r = $resume();
    $ok($r['after'] === 0 && $r['costs']['standard'] === ['units' => 226800, 'text' => '230 тыс.'] && $r['costs']['fast']['units'] === 226800 && !isset($r['costs']['strong']), 'three hours later: the last call at the price of the input without the cache, for the models this chat can work with');
    $ok(!preg_match('/token|токен|cache|кеш|secret|codex|113400/iu', json_encode($r, JSON_UNESCAPED_UNICODE)), 'no tokens, cache or models of a supplier');
    $was(113400, 600);
    $ok($resume()['after'] > 2990 && $resume()['after'] <= 3000, 'ten minutes later: said from when it will be true');
    $was(20000, 7200);
    $ok($resume() === null, 'a short chat: nothing to say');
    $db->createCommand()->update(UnitAccount::ACCOUNT, ['balance' => 350000], ['cms_deal_id' => $a])->execute();
    $ok($resume()['costs']['standard']['units'] === 40000, 'the same chat is a tenth of a small balance');
    $was(19000, 7200);
    $ok($resume() === null, 'below the floor a new chat would cost as much');
    $was(113400, 7200, ['kind' => 'revert']);
    $ok($resume() === null, '«Вернуть как было» is no call of a model');
    $was(113400, 7200, ['kind' => null]);
    $params['resume'] = ['minutes' => 180];
    $ok($resume()['after'] > 3500, 'the break is a setting');
    $params['resume'] = ['minutes' => 0];
    $ok($resume() === null, '0 — never');
    $params['resume'] = ['units' => 1, 'minutes' => 'x', 'share' => -1];
    $ok($resume()['after'] === 0 && $resume()['costs'] !== [], 'a wrong value is the default one');
    unset($params['resume']);
    $ok($code(fn() => $send(['chatId' => $long['chatId']])) === 200, 'and the order is taken all the same');
    $settled();
    $as(1);
    $db->createCommand()->update(ChatApi::RUN, ['context' => json_encode(['lastInput' => 500000]), 'finished_at' => time() - 7200], ['id' => $own['id']])->execute();
    $r = ChatApi::chat($own['chatId'])['resume'];
    $ok($r['costs']['secret-fast']['units'] === 1000000 && $r['costs']['secret-tiny']['units'] === 500000 && $r['costs']['']['units'] === 1000000, 'an employee: by the models of his list, the default one included');
    $params['units']['enabled'] = false;
    $ok(ChatApi::chat($own['chatId'])['resume'] === null, 'without the accounting of units there is nothing to count in');
    $params['units']['enabled'] = true;
    foreach (['Для работы с сайтом нужна «Стандартная».', 'Эта модель доступна после выбора тарифа. Сейчас можно работать на «Стандартная».'] as $words) {
        if (ClientText::technical($words)) {
            throw new RuntimeException('FAILED: words that would be hidden from a client: ' . $words);
        }
    }
    $ok(true, 'the reasons reach the client as they are');
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 900) . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
}
echo $exit ? "FAILED\n" : "OK: $checks checks\n";
exit($exit);
