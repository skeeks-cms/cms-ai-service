<?php
/**
 * «Вернуть как было» (platform-plan crm/ai-approval.md, section 5; step З8-2), in process on the local stand: what belongs to one
 * answer, the list before, who may and when not, one run at a time, what the executor is given and may say, results, units and
 * limits untouched, an action confirmed with the button in the journal, former states kept 30 days. The bench —
 * support/approval-bench.php; everything is written in one transaction that is rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/revert-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\Approval;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ProjectTargets;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\Reverts;
use skeeks\cms\ai\service\RunActions;
use skeeks\cms\ai\service\RunJobHandler;
use skeeks\cms\ai\service\StorageSync;
use skeeks\cms\ai\service\UsageLimits;
use yii\db\Query;

require __DIR__ . '/support/approval-bench.php';
try {
    $people = [];
    foreach ((new Query())->from('{{%cms_user}}')->where(['is_active' => 1])->andWhere(['>', 'id', 1])->select('id')->orderBy('id')->limit(500)->column() as $id) {
        if (!$auth->checkAccess((int)$id, AiAccess::PERMISSION) && count($people) < 2) {
            $people[] = (int)$id;
        }
    }
    [$with, $stranger] = $people;
    foreach ($people as $id) {
        foreach ([AiAccess::PERMISSION, AiAccess::enginePermission('codex')] as $name) {
            $auth->getAssignment($name, $id) || $auth->assign($auth->getPermission($name), $id);
        }
    }
    $auth->invalidateCache();
    $sites = &TestSiteTarget::$sites;
    $site = static fn(string $code): array => ['code' => $code, 'name' => 'Сайт ' . $code, 'url' => 'https://' . $code . '.example', 'address' => 'https://' . $code . '.sites.example', 'users' => [1, $with, $stranger]];
    $sites = [1 => $site('rosa'), 2 => $site('mak')];
    TestSiteTarget::$judge = static fn(array $a): array => ['decision' => str_contains(json_encode($a['args']), 'risky') ? 'ask' : 'do', 'title' => $a['tool'] . ' ' . ($a['args']['id'] ?? $a['args']['name'] ?? ''), 'object' => 'tree', 'patch' => ['publish' => false], 'notice' => 'Опубликуй.', 'reason' => 'Рискованно.'];
    $params['siteApproval'] = true;
    $p = Projects::create(['name' => 'Роза', 'members' => [$with], 'target' => 'quick_site:1'])['id'];
    $message = static fn(int $id): int => (int)$run($id)['message_id'];
    $group = static fn(int $chat, int $message): array => ((array)ChatApi::chat($chat)['actions'])[$message];
    /** An order with these changes: [[tool, object, way, more]…]; returns its number. */
    $work = static function (array $changes, array $data = [], bool $end = true) use ($send, $execute, $bridge, $act, $acted, $p, $finish): int {
        $id = $send($data + ['project' => $p, 'approval' => 'auto']);
        $execute($id);
        $bridge('agentStart', $id);
        foreach ($changes as [$tool, $object, $way, $more]) {
            $a = $act($id, ['tool' => $tool, 'args' => str_ends_with($tool, '_update') ? ['id' => $object] : ['parent_id' => 1, 'name' => 'N' . $object]]);
            $acted($id, $a['ref'], $more['state'] ?? 'done', ['object' => $object, 'way' => $way] + $more);
        }
        $end && $bridge('agentFinish', $id, ['text' => 'Готово.']);
        return $id;
    };
    $actsOf = static fn(int $chat): array => (new Query())->from(RunActions::TABLE)->where(['chat_id' => $chat])->orderBy('id')->all();
    $begin = static function (int $chat, int $message) use ($execute, $bridge): array {
        $id = Reverts::start($chat, $message)['id'];
        $execute($id);
        return [$id, $bridge('agentStart', $id)];
    };

    // ---------- the button and the list ----------
    $one = $work([['cms_tree_update', 5, 'back', []], ['cms_tree_create', 6, 'hide', []], ['cms_storage_file_upload', 7, 'stay', []], ['cms_tree_update', 5, 'back', ['note' => 'прежний файл «a.png» вернуть не получится: он слишком большой']], ['cms_tree_update', 9, 'back', ['state' => 'unknown']]]);
    $chat = (int)$run($one)['chat_id'];
    $m = $message($one);
    $g = $group($chat, $m);
    $ok($g['back'] === ['can' => true, 'why' => null, 'state' => null, 'text' => null] && array_column($g['items'], 'state') === ['done', 'done', 'done', 'done', 'unknown'], 'under the answer: the changes and the button');
    $plan = Reverts::plan($chat, $m);
    $ok($plan['refusal'] === null && array_column($plan['items'], 'will') === [false, true, false, true, true] && array_column($plan['items'], 'title') === ['cms_tree_update 9', 'cms_tree_update 5', 'cms_storage_file_upload N7', 'cms_tree_create N6', 'cms_tree_update 5'], 'the list before: the latest first, what will come back and what will not');
    $how = array_column($plan['items'], 'how');
    $ok(str_contains($how[0], 'проверьте на сайте') && str_contains($how[1], 'слишком большой') && str_contains($how[2], 'останется на сайте') && str_contains($how[3], 'снята с публикации') && $how[4] === 'вернётся прежнее', 'each with its reason: ' . implode(' | ', $how));
    $two = $work([['cms_tree_update', 5, 'back', []]], ['chatId' => $chat]);
    $ok(str_contains(Reverts::plan($chat, $m)['items'][4]['how'], 'позже в этом чате') && !str_contains(Reverts::plan($chat, $message($two))['items'][0]['how'], 'позже'), 'a record changed again by a later order: said beforehand');

    // ---------- who and when ----------
    foreach ([$with, $stranger] as $other) {
        $as($other);
        $ok($code(fn() => Reverts::plan($chat, $m)) === 404 && $code(fn() => Reverts::start($chat, $m)) === 404, 'a chat of another employee: nothing, not even that it is there');
    }
    $as($with);
    $foreign = $work([['cms_tree_update', 11, 'back', []]]);
    $as(1);
    $ok($code(fn() => Reverts::start($chat, $message($foreign))) === 409 && $code(fn() => Reverts::start($chat, 0)) === 409 && str_contains($text, 'у этого ответа нет'), 'a message of another chat brings nothing of it');
    $going = $work([], ['chatId' => $chat], false);
    $ok($code(fn() => Reverts::start($chat, $m)) === 409 && str_contains($text, 'выполняется поручение') && Reverts::button(RunActions::ofMessages($chat)[$m], $run($going), 'quick_site:1')['can'] === false, 'not while an order of the chat is going');
    $bridge('agentFinish', $going, ['text' => 'Жду.', 'pending' => ['id' => 'press-1', 'tool' => 'cms_tree_update', 'args' => ['id' => 5, 'risky' => 1], 'target' => 'site']]);
    $ok($code(fn() => Reverts::start($chat, $m)) === 409 && str_contains($text, 'ждёт подтверждения') && $row($chat)['pending'] !== null, 'nor while an action waits for the button: the question stays');
    ChatApi::reject($chat, 'press-1');
    $sites[1]['state'] = 'closed'; $sites[1]['reason'] = 'Сайт отключён.';
    $ok($code(fn() => Reverts::start($chat, $m)) === 409 && str_contains($text, 'Сайт отключён.') && str_contains((string)Reverts::plan($chat, $m)['refusal'], 'Сайт отключён.'), 'the site is closed: the reason, nothing begins');
    $sites[1]['state'] = 'ready';
    $sites[1]['users'] = [$with];
    $ok($code(fn() => Reverts::start($chat, $m)) === 409, 'the employee has lost the right to the site');
    $sites[1]['users'] = [1, $with, $stranger];

    // ---------- the run ----------
    $params['limits'] = ['user' => ['runsPerDay' => 1]];
    $spent = UsageLimits::state(1, 1);
    $messages = (int)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat])->count();
    $tokens = (int)(new Query())->from('{{%cms_oauth_access_token}}')->count();
    $before = ChatApi::usage($chat);
    $first = Reverts::start($chat, $m);
    $again = Reverts::start($chat, $m);
    $ok($first['id'] === $again['id'] && (int)(new Query())->from(ChatApi::RUN)->where(['chat_id' => $chat, 'kind' => 'revert'])->count() === 1, 'two presses — one run');
    $r = $run($first['id']);
    $ok($r['credential'] === null && $r['account_id'] === null && (int)$r['units'] === 0 && $r['approval'] === null && $tokens === (int)(new Query())->from('{{%cms_oauth_access_token}}')->count(), 'without the CRM, without an account of units; the spent limit of orders does not hinder');
    $ok($code(fn() => Reverts::start($chat, $message($two))) === 409 && $code(fn() => $send(['chatId' => $chat])) !== 200 && $code(fn() => ChatApi::steer($chat, $first['id'], 'И ещё')) === 409 && str_contains($text, 'возвращается прежнее'), 'while it goes, nothing else begins and nothing is added to it');
    $ok(ChatApi::chat($chat)['run'] === ['id' => $first['id'], 'status' => 'queued', 'cancelRequested' => false, 'kind' => 'revert', 'message' => $m] && $group($chat, $m)['back']['state'] === 'running', 'the window knows what is going and under which answer');
    $execute($first['id']);
    $post = $log()[count($log()) - 1]['body'];
    $ok($post['version'] === 4 && $post['action'] === 'revert' && !isset($post['approval']) && array_column($post['targets'], 'kind') === ['site'], 'contract 4, the only target is the site');
    $start = $store('agentStart', $first['id']);
    $rows = $actsOf($chat);
    $ok(array_keys($start) === ['revert', 'cancel'] && array_column($start['revert'], 'id') === [(int)$rows[3]['id'], (int)$rows[1]['id'], (int)$rows[0]['id']] && $start['revert'][0]['beforeKey'] === $rows[3]['before_key'] && $start['revert'][0]['result'] === ['description_full' => str_repeat('a', 32)],
        'the executor gets the changes of this answer only, the latest first, with keys and fingerprints; not a word of the chat');
    $ok($code(fn() => $store('get', $first['id'])) === 403 && $code(fn() => $store('file', $first['id'], ['fileId' => 1])) === 403 && $code(fn() => $act($first['id'])) === 400 && $code(fn() => $bridge('agentClaimWrite', $first['id'])) === 400, 'nothing of the chat, no writes of its own');
    $ids = [(int)$rows[3]['id'], (int)$rows[0]['id']];
    foreach ([[], [(int)$rows[2]['id']], [(int)$rows[4]['id']], [(int)$rows[5]['id']], ['1'], null, [999999999]] as $wrong) {
        $ok($code(fn() => $bridge('agentBack', $first['id'], ['items' => $wrong])) === 400, 'a change that is not of this list is refused: ' . json_encode($wrong));
    }
    $ok($bridge('agentBack', $first['id'], ['items' => $ids]) === ['decision' => 'do'] && $action($rows[3]['ref'])['back_state'] === 'doing' && str_contains($events($first['id']), 'Возвращаю: cms_tree_update 5 и ещё 1'), 'before every record the service is asked');
    $ok($bridge('agentBack', $first['id'], ['items' => $ids]) === ['decision' => 'do'], 'asked again after a restart: the same');
    $bridge('agentBacked', $first['id'], ['items' => [['id' => $ids[0], 'state' => 'done'], ['id' => $ids[1], 'state' => 'partial', 'reason' => 'Не вернулось: название — это уже меняли после помощника.']], 'path' => '/about']);
    $bridge('agentBacked', $first['id'], ['items' => [['id' => $ids[0], 'state' => 'failed', 'reason' => 'x']]]);
    $ok($action($rows[3]['ref'])['back_state'] === 'done' && $action($rows[0]['ref'])['back_state'] === 'partial', 'the first word on a change stays');
    $ok($code(fn() => $bridge('agentBacked', $first['id'], ['items' => [['id' => $ids[0], 'state' => 'odd']]])) === 400, 'an unknown state is refused');
    $sites[1]['users'] = [$with];
    $no = $bridge('agentBack', $first['id'], ['items' => [(int)$rows[1]['id']]]);
    $sites[1]['users'] = [1, $with, $stranger];
    $ok($no['decision'] === 'no' && $action($rows[1]['ref'])['back_state'] === null, 'the right is taken away in the middle: the next record is refused');
    ChatApi::cancel($chat, $first['id']);
    $ok(($bridge('agentBack', $first['id'], ['items' => [(int)$rows[1]['id']]])['cancel'] ?? false) === true, 'a stop: nothing new');
    $bridge('agentFinish', $first['id'], ['text' => '', 'canceled' => true, 'usage' => ['input' => 1000, 'output' => 1000, 'calls' => 5]]);
    $r = $run($first['id']);
    $ok($r['status'] === 'canceled' && (int)$r['units'] === 0 && (int)$r['tokens_input'] === 0 && $keys($first['id'])[0]['state'] === 'revoking', 'the end: no units whatever was reported, the key is withdrawn');
    $ok($messages === (int)(new Query())->from(ChatApi::MESSAGE)->where(['chat_id' => $chat])->count() && UsageLimits::state(1, 1) == $spent, 'no message in the chat, the limits are as they were');
    $after = ChatApi::usage($chat);
    $ok($after['chat'] == $before['chat'] && $after['mine'] == $before['mine'], '«Расход» does not know of it');
    $g = $group($chat, $m);
    $ok($g['back']['can'] && $g['back']['state'] === 'partial' && $g['back']['text'] === 'Возврат остановлен.' && array_column($g['items'], 'back') === ['partial', null, null, 'done', null] && $g['items'][3]['why'] === 'возвращено прежнее' && str_contains($g['items'][0]['why'], 'название'), 'the window: what came back, what did not and why; the rest can be tried again');
    $ok(str_contains(Reverts::plan($chat, $m)['items'][4]['how'], 'В прошлый раз: Не вернулось: название') && Reverts::plan($chat, $m)['items'][1]['how'] === 'прежнее уже возвращено', 'the list of the next press says what did not come back');
    $params['limits'] = [];

    // ---------- the rest, a restart ----------
    [$second, $start] = $begin($chat, $m);
    $ok(array_column($start['revert'], 'id') === [(int)$rows[1]['id'], (int)$rows[0]['id']], 'the next press takes only what is left');
    $bridge('agentBack', $second, ['items' => [(int)$rows[1]['id']]]);
    $bridge('agentBacked', $second, ['items' => [['id' => (int)$rows[1]['id'], 'state' => 'done']]]);
    $bridge('agentBack', $second, ['items' => [(int)$rows[0]['id']]]);
    $db->createCommand()->update(ChatApi::RUN, ['lease' => null], ['id' => $second])->execute();
    $execute($second);
    $ok(array_column($bridge('agentStart', $second)['revert'], 'id') === [(int)$rows[0]['id']], 'handed over again after a crash: only what was not told');
    RunJobHandler::close($run($second), 'failed', 'Исполнитель SkeekS AI перестал отвечать, поручение прервано. Выполненные шаги сохранены в ходе работы.');
    $g = $group($chat, $m);
    $ok($action($rows[0]['ref'])['back_state'] === 'failed' && $g['back']['can'] && !str_contains((string)$g['back']['text'], 'оручени') && $g['items'][1]['why'] === 'снята с публикации', 'broken off: open again, in words about the way back: ' . $g['back']['text']);
    $ok($bridge('agentBacked', $second, ['items' => [['id' => (int)$rows[0]['id'], 'state' => 'done']]]) === ['done' => true], 'a word that came too late does no harm');
    $x = $send(['chatId' => $chat]);
    $execute($x);
    $told = $store('agentStart', $x);
    $back = $told['siteReverted'];
    $ok(count($back) === 2 && array_column($back, 'hidden') === [false, true] && $back[1]['run'] === $second && $back[0]['path'] === '/about' && !in_array((int)$rows[3]['id'], array_column($told['siteDone'], 'id'), true) && $told['journal'] === true, 'the next order: the engine is told what is back; these are not among the done any more');
    $finish($x);
    [$third] = $begin($chat, $m);
    $bridge('agentBack', $third, ['items' => [(int)$rows[0]['id']]]);
    $bridge('agentBacked', $third, ['items' => [['id' => (int)$rows[0]['id'], 'state' => 'done']]]);
    $bridge('agentFinish', $third, ['text' => '']);
    $g = $group($chat, $m);
    $ok($g['back'] === ['can' => false, 'why' => null, 'state' => 'done', 'text' => null] && $code(fn() => Reverts::start($chat, $m)) === 409 && str_contains($text, 'уже возвращено'), 'everything is back: no button, a press says so');

    // ---------- «Спрашивать разрешение»: the confirmed action goes through the journal, with the setting off ----------
    $params['siteApproval'] = false;
    $ask = $send(['project' => $p]);
    $execute($ask);
    $ok($bridge('agentStart', $ask)['journal'] === true && $log()[count($log()) - 1]['body']['version'] === 2, 'an ordinary run, contract 2, is told of the journal');
    $ok($code(fn() => $act($ask)) === 400, 'by itself it writes nothing');
    $bridge('agentFinish', $ask, ['text' => 'Подтвердите.', 'pending' => ['id' => 'press-2', 'tool' => 'cms_tree_create', 'args' => ['parent_id' => 1, 'name' => 'Акция', 'publish' => true], 'target' => 'site', 'messageId' => $message($ask)]]);
    $asked = (int)$run($ask)['chat_id'];
    $button = ChatApi::confirm($asked, 'press-2')['id'];
    $execute($button);
    $bridge('agentStart', $button);
    $ok($act($button, ['confirm' => 'press-other'])['decision'] === 'no' && $code(fn() => $act($button)) === 400, 'only with the number of the pressed button');
    $a = $act($button, ['ref' => 'confirm-press-2-000000', 'confirm' => 'press-2', 'tool' => 'cms_tree_create', 'args' => ['parent_id' => 1, 'name' => 'Акция', 'publish' => true]]);
    $ok($a['decision'] === 'do' && !isset($a['patch'], $a['notice'], $a['reason']) && $a['title'] === 'cms_tree_create Акция', 'done to the letter: nothing is put right after the employee has read it');
    $ok($bridge('agentClaimWrite', $button)['claimed'] === false, 'an older executor taking the run over does not do it again');
    $acted($button, 'confirm-press-2-000000', 'done', ['object' => 21, 'way' => 'hide']);
    $finish($button);
    $ok(count($group($asked, $message($ask))['items']) === 1 && $group($asked, $message($ask))['back']['can'], 'under the same answer, with the button, though the mode is switched off for the installation');
    [$undo] = $begin($asked, $message($ask));
    $bridge('agentBack', $undo, ['items' => [(int)$actsOf($asked)[0]['id']]]);
    $bridge('agentBacked', $undo, ['items' => [['id' => (int)$actsOf($asked)[0]['id'], 'state' => 'done']]]);
    $bridge('agentFinish', $undo, ['text' => '']);
    $ok($group($asked, $message($ask))['back']['state'] === 'done', 'and is taken back');
    $claimed = $send(['chatId' => $asked]);
    $execute($claimed);
    $bridge('agentStart', $claimed);
    $bridge('agentFinish', $claimed, ['text' => 'Подтвердите.', 'pending' => ['id' => 'press-3', 'tool' => 'cms_tree_update', 'args' => ['id' => 5], 'target' => 'site', 'messageId' => $message($claimed)]]);
    $button = ChatApi::confirm($asked, 'press-3')['id'];
    $execute($button);
    $bridge('agentStart', $button);
    $ok($bridge('agentClaimWrite', $button)['claimed'] === true, 'an older executor confirms the former way');
    $ok($act($button, ['confirm' => 'press-3'])['repeat'] === 'unknown', 'a newer one taking the run over does not do it again');
    $finish($button);
    $crm = $send(['project' => $p]);
    $execute($crm);
    $bridge('agentStart', $crm);
    $bridge('agentFinish', $crm, ['text' => 'Подтвердите.', 'pending' => ['id' => 'press-4', 'tool' => 'cms_task_create', 'args' => ['name' => 'a']]]);
    $button = ChatApi::confirm((int)$run($crm)['chat_id'], 'press-4')['id'];
    $execute($button);
    $ok($bridge('agentStart', $button)['confirmed']['target']['kind'] === 'crm' && $bridge('agentClaimWrite', $button)['claimed'] === true && !$actsOf((int)$run($crm)['chat_id']), 'an action in the CRM is confirmed as before, outside the journal');
    $finish($button);
    $params['siteApproval'] = true;

    // ---------- an undone change, an old executor, the site goes away ----------
    $broken = $work([['cms_tree_update', 5, 'back', ['state' => 'undone', 'reason' => 'Страница /a после изменения не открывается.']], ['cms_tree_update', 6, 'back', []]]);
    $c = (int)$run($broken)['chat_id'];
    $ok($actsOf($c)[0]['state'] === 'undone' && $actsOf($c)[0]['before_key'] === null && count($group($c, $message($broken))['items']) === 1 && str_contains($events($broken), 'Не получилось: cms_tree_update 5. Страница /a'), 'a change taken back at once: in the progress with its reason, not among the done');
    $mode('old');
    $late = Reverts::start($c, $message($broken))['id'];
    $code(fn() => $execute($late));
    $ok($run($late)['status'] === 'failed' && str_contains($group($c, $message($broken))['back']['text'], 'ещё не умеет возвращать') && $group($c, $message($broken))['back']['can'], 'an executor from before this contract: a clear text, the button stays');
    $mode('accept');
    $gone = Reverts::start($c, $message($broken))['id'];
    ProjectTargets::remove($p);
    $execute($gone);
    $ok($run($gone)['status'] === 'failed' && str_contains($group($c, $message($broken))['back']['why'], 'больше не подключён'), 'the site is taken from the project: nothing is written, no button, the reason');
    ProjectTargets::set($p, 'quick_site:2');
    $ok($code(fn() => Reverts::start($c, $message($broken))) === 409, 'another site is not written to');
    ProjectTargets::remove($p);
    ProjectTargets::set($p, 'quick_site:1');
    $ok($group($c, $message($broken))['back']['can'], 'the same site again: the button is back');

    // ---------- thirty days ----------
    $ok(in_array(substr((string)$actsOf($c)[1]['before_key'], strlen($p . '/')), StorageSync::liveObjects($p), true), 'the cleanup of the store keeps the former state');
    $db->createCommand()->update(RunActions::TABLE, ['expires_at' => time() - 1], ['chat_id' => $c])->execute();
    $ok(str_contains((string)$group($c, $message($broken))['back']['why'], '30 дней') && !$group($c, $message($broken))['back']['can'] && $code(fn() => Reverts::start($c, $message($broken))) === 409, 'past the term, even before the cleanup: no button, the reason');
    RunActions::expire();
    $ok(str_contains((string)$group($c, $message($broken))['back']['why'], '30 дней'), 'after the cleanup the same');
    $stay = $work([['cms_storage_file_upload', 7, 'stay', []]]);
    $ok(str_contains((string)$group((int)$run($stay)['chat_id'], $message($stay))['back']['why'], 'Возвращать нечего'), 'only files were sent: nothing to take back, said so');

    // ---------- a queued one is cancelled, a chat with a run is not deleted ----------
    $q = $work([['cms_tree_update', 5, 'back', []]]);
    $c = (int)$run($q)['chat_id'];
    $id = Reverts::start($c, $message($q))['id'];
    $ok($code(fn() => ChatApi::delete($c)) === 409 && $code(fn() => Approval::set($c, 'auto')) === 200, 'the chat is busy');
    ChatApi::cancel($c, $id);
    $ok($run($id)['status'] === 'canceled' && $group($c, $message($q))['back']['can'] && $group($c, $message($q))['back']['text'] === 'Возврат остановлен.', 'a stop before the beginning');
    ChatApi::delete($c);
    $ok(!(new Query())->from(ChatApi::RUN)->where(['id' => $id])->exists(), 'a deleted chat takes it along');
    echo "OK: $checks checks — «Вернуть как было»: one answer, the list, rights, one run at a time, results, both modes, units and limits, thirty days.\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n" . substr($error->getTraceAsString(), 0, 1200) . "\n");
    $exit = 1;
} finally {
    $transaction->rollBack();
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob("$dir/*") ?: []);
    @rmdir($dir);
}
exit($exit);
