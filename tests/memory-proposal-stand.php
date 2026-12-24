<?php
/**
 * A record proposed for the project's memory (MemoryProposal) in process on the local stand: what of the executor's proposal is believed, one
 * proposal per chat, «Сохранить» with and without the person's own words, «Не нужно», the text of the moment and not a snapshot, a second press,
 * another person's chat and project, an archived project, a moved chat, what a client gets. No model; one transaction, rolled back.
 * Two people at once — tests/memory-race-stand.php.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/memory-proposal-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\MemoryProposal;
use skeeks\cms\ai\service\ProjectRulesStore;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunBridge;
use skeeks\cms\ai\service\Space;
use skeeks\cms\ai\service\UnitAccount;
use skeeks\cms\ai\service\UnitCrm;
use yii\db\Query;

require __DIR__ . '/support/clients.php';

$transaction = $db->beginTransaction();
$checks = 0;
$ok = static function (bool $condition, string $what) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $what);
    }
    $checks++;
    echo "ok $checks — $what\n";
};
$text = '';
$code = static function (callable $call) use (&$text): int {
    $text = '';
    try {
        $call();
    } catch (yii\web\HttpException $e) {
        $text = $e->getMessage();
        return $e->statusCode;
    }
    return 200;
};
$bridge = static function (string $op, int $id, array $fields = []) use ($db): array {
    $r = ChatApi::findRun($id);
    if ($r['lease'] === null) {
        $db->createCommand()->update(ChatApi::RUN, ['lease' => str_repeat('p', 40), 'status' => 'running', 'deliveries' => 1, 'delivered_at' => time(), 'contact_at' => time()], ['id' => $id])->execute();
    }
    ChatApi::lock((int)$r['chat_id']);
    return RunBridge::handle($op, (new Query())->from(ChatApi::CHAT)->where(['id' => $r['chat_id']])->one(), $fields + ['run' => $id, 'lease' => str_repeat('p', 40)]);
};
/** An order in the chat (null — a new one of the project) whose answer brings this proposal. */
$answer = static function (?int $chat, ?int $project, $proposal, array $fields = []) use ($bridge): int {
    $sent = ChatApi::send(['message' => 'Запомни', 'engine' => 'codex', 'model' => Space::isClient() ? 'standard' : '', 'clientKey' => 'memory-' . bin2hex(random_bytes(9))] + ($chat ? ['chatId' => $chat] : ($project ? ['project' => $project] : [])), []);
    $bridge('agentFinish', $sent['id'], $fields + ['text' => 'Предложил запись.', 'memoryProposal' => $proposal]);
    return (int)$sent['chatId'];
};
$add = static fn(string $text, string $section = 'instructions'): array => ['changes' => [['section' => $section, 'action' => 'add', 'text' => $text]]];
$view = static fn(int $chat): ?array => ChatApi::chat($chat)['memoryProposal'];
$memory = static fn(int $project): array => ProjectRulesStore::get($project);
$write = static function (int $project, string $instructions, string $skills = '') use ($memory): void {
    ProjectRulesStore::save($project, 1, $memory($project)['revision'], $instructions, $skills);
};
$exit = 0;
try {
    $db->createCommand()->delete(UnitAccount::PROJECT, ['site_id' => (int)Yii::$app->skeeks->site->id])->execute();
    UnitAccount::bindProject((int)UnitCrm::account($service(null, 1, 'Услуга студии'))['id'], (int)Yii::$app->skeeks->site->id);
    [$ivan, $olga, $petr] = [$person('Иван', true), $person('Ольга', true), $person('Пётр', true)];
    $auth = Yii::$app->authManager;
    foreach ([AiAccess::PERMISSION, AiAccess::enginePermission('codex')] as $name) {
        $auth->getPermission($name) || $auth->add($auth->createPermission($name));
        foreach ([$ivan, $olga, $petr] as $user) {
            $auth->assign($auth->getPermission($name), $user);
        }
    }
    $auth->invalidateCache();
    $as($ivan);
    $project = Projects::create(['name' => 'Проект Ивана', 'members' => [$olga]])['id'];
    $write($project, "Пиши кратко.\nСайт: старый.example\nТон спокойный.");

    // ---------- from the executor ----------
    $chat = $answer(null, $project, $add('Проект связан с сайтом labtile.example.') + ['note' => "Адрес сайта\u{202E}"]);
    $p = $view($chat);
    $ok($p !== null && preg_match('/^[a-f0-9]{16}$/', $p['id']) && $p['changes'] === [['section' => 'instructions', 'action' => 'add', 'text' => 'Проект связан с сайтом labtile.example.']] && $p['note'] === 'Адрес сайта'
        && $p['canSave'] && !$p['saved'] && $p['messageId'] === (int)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat, 'role' => 'assistant'])->max('id'), 'a proposal is kept with its number and the answer it belongs to');
    $ok(!str_contains($memory($project)['instructions'], 'labtile') && $memory($project)['revision'] === 1, 'nothing is written without the button');
    $bad = [
        'not an object' => 'x', 'no changes' => ['changes' => []], 'an object for a list' => ['changes' => ['a' => $add('x')['changes'][0]]],
        'six' => ['changes' => array_fill(0, 6, $add('x')['changes'][0])],
        'section' => ['changes' => [['section' => 'rules', 'action' => 'add', 'text' => 'x']]], 'action' => ['changes' => [['section' => 'instructions', 'action' => 'append', 'text' => 'x']]],
        'empty' => $add(" \n"), 'not a string' => ['changes' => [['section' => 'instructions', 'action' => 'add', 'text' => ['x']]]],
        'too long' => $add(str_repeat('я', 4001)), 'a control character' => $add("a\x07b"), 'a hidden mark' => $add("a\u{200B}b"), 'a turned direction' => $add("a\u{202E}b"), 'a tag of Unicode' => $add("a\u{E0041}b"),
        'add with old' => ['changes' => [['section' => 'instructions', 'action' => 'add', 'text' => 'x', 'old' => 'Пиши']]],
        'replace without old' => ['changes' => [['section' => 'instructions', 'action' => 'replace', 'text' => 'x']]],
        'remove with text' => ['changes' => [['section' => 'instructions', 'action' => 'remove', 'old' => 'Пиши кратко.', 'text' => 'x']]],
        'old is not there' => ['changes' => [['section' => 'instructions', 'action' => 'remove', 'old' => 'Пиши длинно.']]],
        'old of the other section' => ['changes' => [['section' => 'skills', 'action' => 'remove', 'old' => 'Пиши кратко.']]],
        'old is met twice' => ['changes' => [['section' => 'instructions', 'action' => 'remove', 'old' => 'и']]],
        'one text twice' => ['changes' => [['section' => 'instructions', 'action' => 'remove', 'old' => 'Пиши кратко.'], ['section' => 'instructions', 'action' => 'replace', 'old' => 'кратко', 'text' => 'x']]],
        'a skill without its name' => $add('Просто текст', 'skills'), 'one bad among good' => ['changes' => [$add('Хорошее')['changes'][0], ['section' => 'instructions', 'action' => 'remove', 'old' => 'нет такого']]],
    ];
    foreach ($bad as $what => $raw) {
        $answer($chat, null, $raw);
        if ($view($chat)['id'] !== $p['id']) {
            throw new RuntimeException("FAILED: a bad proposal is kept: $what");
        }
    }
    $ok((new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat, 'role' => 'assistant', 'text' => 'Предложил запись.'])->count() == count($bad) + 1, count($bad) . ' kinds of a bad proposal are left out whole, every answer is saved, the former card stays');
    $answer($chat, null, $add('Не дошло'), ['failed' => true]);
    $answer($chat, null, $add('Не дошло'), ['canceled' => true]);
    $ok($view($chat)['id'] === $p['id'], 'a run that failed or was stopped proposes nothing');
    $answer($chat, null, null);
    $ok($view($chat)['id'] === $p['id'], 'an answer without a proposal leaves the waiting one');
    $answer($chat, null, $add('Второе'));
    $q = $view($chat);
    $ok($q['id'] !== $p['id'] && $q['changes'][0]['text'] === 'Второе' && $code(fn() => MemoryProposal::save($chat, $p['id'])) === 409 && !str_contains($memory($project)['instructions'], 'labtile'), 'a new one takes the place of the former; the old number saves nothing: ' . $text);
    $loose = $answer(null, null, $add('x'));
    $ok($view($loose) === null, 'a chat without a project has no memory');
    $row = static fn(int $id): array => (new Query())->from(ChatApi::CHAT)->where(['id' => $id])->one();
    $ok(MemoryProposal::offered($row($chat)) && !MemoryProposal::offered($row($loose)), 'the executor is told where it may propose');

    // ---------- the button ----------
    $was = $memory($project);
    $saved = MemoryProposal::save($chat, $q['id'])['memoryProposal'];
    $now = $memory($project);
    $ok($saved['saved'] && $now['instructions'] === $was['instructions'] . "\nВторое" && $now['revision'] === $was['revision'] + 1, 'saved: a new line at the end, one edition');
    $last = ProjectRulesStore::editions($project)[0];
    $ok($last['user_id'] === $ivan && $last['chat_id'] === $chat && ProjectRulesStore::editions($project)[1]['chat_id'] === null, 'the history keeps who and from which chat; an edition made in the settings has none');
    $ok(MemoryProposal::save($chat, $q['id'])['memoryProposal']['saved'] && MemoryProposal::save($chat, $q['id'], ['Другое'])['memoryProposal']['changes'][0]['text'] === 'Второе' && $memory($project) === $now, 'pressed again: the same answer, no second record');
    MemoryProposal::dismiss($chat, $q['id']);
    $ok($view($chat)['saved'], 'a saved one is not taken back by «Не нужно»');
    $sent = ChatApi::send(['chatId' => $chat, 'message' => 'Дальше', 'clientKey' => 'memory-' . bin2hex(random_bytes(9))], []);
    $start = $bridge('agentStart', $sent['id']);
    $ok($start['knowledge']['projectRules'] === $now['instructions'] && $start['memory'] === ['limit' => 12000], 'the next order gets the new memory');
    $bridge('agentFinish', $sent['id'], ['text' => 'Готово']);

    // Others write while the card waits.
    $answer($chat, null, ['changes' => [['section' => 'instructions', 'action' => 'replace', 'old' => 'Сайт: старый.example', 'text' => 'Сайт: новый.example'], ['section' => 'instructions', 'action' => 'remove', 'old' => 'Тон спокойный.'],
        ['section' => 'skills', 'action' => 'add', 'text' => "## Прайс\nСобирай по накладным."]]]);
    $r = $view($chat);
    $as($olga);
    $write($project, 'Правка Ольги.' . "\n" . $memory($project)['instructions']);
    $as($ivan);
    MemoryProposal::save($chat, $r['id']);
    $ok($memory($project)['instructions'] === "Правка Ольги.\nПиши кратко.\nСайт: новый.example\nВторое" && $memory($project)['skills'] === "## Прайс\nСобирай по накладным.", 'applied to the text of this moment: the other\'s line stays, a removed line leaves no empty one, a first skill is made');
    $answer($chat, null, $add('Без названия', 'skills'));
    $ok($view($chat)['saved'], 'a skill without its name is not added under the last one');
    $answer($chat, null, ['changes' => [['section' => 'instructions', 'action' => 'replace', 'old' => 'Второе', 'text' => 'Третье']]]);
    $r = $view($chat);
    $write($project, 'Пиши кратко.', $memory($project)['skills']);
    $was = $memory($project);
    $ok($code(fn() => MemoryProposal::save($chat, $r['id'])) === 409 && str_contains($text, 'больше нет') && $view($chat) === $r && $memory($project) === $was, 'the passage is gone: refused in words, the card waits, nothing is written: ' . $text);
    $write($project, "Второе\nВторое", $was['skills']);
    $ok($code(fn() => MemoryProposal::save($chat, $r['id'])) === 409 && str_contains($text, 'несколько раз') && $view($chat) === $r, 'met twice: refused as well');
    $write($project, 'абвабвабв', $was['skills']);
    $answer($chat, null, ['changes' => [['section' => 'instructions', 'action' => 'remove', 'old' => 'абвабв']]]);
    $ok($view($chat)['id'] === $r['id'], 'met twice with a common part: twice');
    $write($project, str_repeat('я', 11990), $was['skills']);
    $answer($chat, null, $add('123456789'));
    $full = $view($chat);
    $ok($full['id'] !== $r['id'] && $code(fn() => MemoryProposal::save($chat, $full['id'], ['1234567890'])) === 400 && str_contains($text, 'не хватает места'), 'above the limit of a section: ' . $text);
    MemoryProposal::save($chat, $full['id']);
    $ok(mb_strlen($memory($project)['instructions']) === 12000, 'exactly the limit is saved');
    $answer($chat, null, $add('1'));
    $ok($view($chat)['id'] === $full['id'], 'and a proposal that does not fit is not shown');

    // The person's own words.
    $write($project, 'Пиши кратко.', $was['skills']);
    $answer($chat, null, ['changes' => [['section' => 'instructions', 'action' => 'replace', 'old' => 'кратко.', 'text' => 'подробно'], ['section' => 'instructions', 'action' => 'remove', 'old' => 'Пиши ']]]);
    $r = $view($chat);
    foreach ([['x' => 'y'], [2 => 'y'], [1 => 'y'], 'y', ['']] as $texts) {
        if ($code(fn() => MemoryProposal::save($chat, $r['id'], $texts)) !== 400) {
            throw new RuntimeException('FAILED: own words ' . json_encode($texts));
        }
    }
    $ok($code(fn() => MemoryProposal::save($chat, $r['id'], [str_repeat('я', 4001)])) === 400 && $code(fn() => MemoryProposal::save($chat, $r['id'], ["a\u{200B}"])) === 400 && $memory($project)['instructions'] === 'Пиши кратко.', 'his own words are checked in the same way, the text to look for cannot be changed');
    $html = '<img src=x onerror=alert(1)> **и** [ссылка](javascript:1)';
    $done = MemoryProposal::save($chat, $r['id'], [$html, null])['memoryProposal'];
    $ok($memory($project)['instructions'] === $html && $done['changes'][0]['text'] === $html, 'saved exactly as typed: ' . $memory($project)['instructions']);

    $answer($chat, null, $add('Лишнее'));
    $r = $view($chat);
    $was = $memory($project);
    $ok($code(fn() => MemoryProposal::dismiss($chat, 'nope')) === 409 && $view($chat) !== null, 'an old number dismisses nothing');
    MemoryProposal::dismiss($chat, $r['id']);
    $ok($view($chat) === null && $memory($project) === $was && $code(fn() => MemoryProposal::save($chat, $r['id'])) === 409, '«Не нужно»: the card goes, the memory stays, the number is no longer good');

    // ---------- rights ----------
    $answer($chat, null, $add('Чужое'));
    $r = $view($chat);
    $was = $memory($project);
    foreach ([$olga, $petr, 1] as $user) {
        $as($user);
        if ($code(fn() => MemoryProposal::save($chat, $r['id'])) !== 404 || $code(fn() => MemoryProposal::dismiss($chat, $r['id'])) !== 404) {
            throw new RuntimeException('FAILED: a chat of another person, ' . $user . ' ' . $text);
        }
    }
    $as($ivan);
    $ok($memory($project) === $was && $view($chat) === $r, 'a chat of another person is not found: by a member, a stranger, an administrator');
    Projects::archive($project);
    $a = $view($chat);
    $ok(!$a['canSave'] && str_contains($a['reason'], 'архив') && $code(fn() => MemoryProposal::save($chat, $r['id'])) === 409 && $memory($project) === $was && !MemoryProposal::offered($row($chat)), 'an archived project: the card says why, the server refuses');
    Projects::unarchive($project);
    $as($olga);
    $hers = $answer(null, $project, $add('От Ольги'));
    $h = $view($hers);
    $as($ivan);
    Projects::removeMember($project, $olga);
    $as($olga);
    $ok($view($hers) === null && in_array($code(fn() => MemoryProposal::save($hers, $h['id'])), [403, 404], true) && $memory($project) === $was, 'a person taken out of the project neither sees nor saves');
    $as($ivan);
    $to = Projects::create(['name' => 'Другой'])['id'];
    $db->createCommand()->update(ChatApi::RUN, ['deliveries' => 0], ['chat_id' => $chat])->execute();
    ChatApi::move($chat, $to);
    $ok($view($chat) === null && $code(fn() => MemoryProposal::save($chat, $r['id'])) === 409 && $memory($to)['revision'] === 0 && $memory($project) === $was, 'a chat moved to another project loses the proposal: it was for the former one');

    // ---------- a client ----------
    [$anna, $boris] = [$person('Анна'), $person('Борис')];
    $company = $company('Ромашка', [$anna, $boris]);
    $deal = $service($company, null, 'SkeekS AI Ромашки');
    $openType();
    $params['client']['users'] = [$anna, $boris];
    $params['limits'] = [];
    $as($anna, $deal);
    $own = Projects::create(['name' => 'Проект Анны'])['id'];
    $c = $answer(null, $own, $add('Мы работаем с 9 до 18.'));
    $state = ChatApi::chat($c);
    $r = $state['memoryProposal'];
    $ok(array_keys($r) === ['id', 'messageId', 'changes', 'note', 'saved', 'canSave', 'reason'] && array_keys($r['changes'][0]) === ['section', 'action', 'text'], 'a client gets the card and no other field');
    $as($boris, $deal);
    $ok($code(fn() => MemoryProposal::save($c, $r['id'])) === 404 && $memory($own)['revision'] === 0, 'another person of the same service: not found');
    $as($ivan);
    $ok($code(fn() => MemoryProposal::save($c, $r['id'])) === 404, 'an employee outside the profile: not found');
    $as($anna, $deal);
    $ok(MemoryProposal::save($c, $r['id'])['memoryProposal']['saved'] && $memory($own)['instructions'] === 'Мы работаем с 9 до 18.', 'she saves it herself');
    $answer($c, null, $add('Ещё'));
    $r = $view($c);
    $db->createCommand()->update('{{%cms_deal}}', ['is_active' => 0], ['id' => $deal])->execute();
    $stopped = $code(fn() => MemoryProposal::save($c, $r['id']));
    $ok($stopped !== 200 && $memory($own)['instructions'] === 'Мы работаем с 9 до 18.', 'a stopped service saves nothing: ' . $stopped . ' ' . $text);
    $as($anna, $deal);
    echo "OK: $checks checks\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . mb_substr($e->getTraceAsString(), 0, 1500) . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $transaction->isActive && $transaction->rollBack();
    Yii::$app->authManager->invalidateCache();
}
exit($exit);
