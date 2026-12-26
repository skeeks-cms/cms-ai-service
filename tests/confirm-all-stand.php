<?php
/**
 * A site being made (README, «Сайт в разработке»), in process on the local stand: an employee in «Подтверждать за меня» is asked nothing, every other one is
 * — another employee without the right, a client, the ordinary mode, a site handed over in the middle; the mode a new chat opens with and who remembers it.
 * Everything is written in one transaction that is rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/confirm-all-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\Approval;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\ProjectTargets;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\RunActions;
use skeeks\cms\ai\service\Space;
use yii\db\Query;

require __DIR__ . '/support/approval-bench.php';
try {
    $people = [];
    foreach ((new Query())->from('{{%cms_user}}')->where(['is_active' => 1])->andWhere(['>', 'id', 1])->select('id')->orderBy('id')->limit(500)->column() as $id) {
        if (!$auth->checkAccess((int)$id, AiAccess::PERMISSION) && count($people) < 2) {
            $people[] = (int)$id;
        }
    }
    [$with, $without] = $people;
    foreach ($people as $id) {
        foreach ([AiAccess::PERMISSION, AiAccess::enginePermission('codex')] as $name) {
            $auth->getAssignment($name, $id) || $auth->assign($auth->getPermission($name), $id);
        }
    }
    $auth->invalidateCache();
    $sites = &TestSiteTarget::$sites;
    $site = static fn(string $code, array $more = []): array => $more + ['code' => $code, 'name' => 'Сайт ' . $code, 'url' => 'https://' . $code . '.example', 'address' => 'https://' . $code . '.sites.example', 'users' => [1, $with], 'development' => true];
    $sites = [1 => $site('rosa'), 2 => $site('mak', ['development' => false]), 3 => $site('new', ['state' => 'closed', 'status' => 'Создаётся', 'reason' => 'Сайт ещё создаётся.'])];
    $seen = [];
    // As the rules of a quick site: a question becomes a deed with `development`; `odd` is a kind that asks all the same.
    TestSiteTarget::$judge = static function (array $action, array $context) use (&$seen): array {
        $seen = $context;
        $text = json_encode($action['args']);
        return match (true) {
            str_contains($text, 'never') => ['decision' => 'no', 'reason' => 'Пустая шапка ломает сайт.'],
            str_contains($text, 'broken') => throw new RuntimeException('broken'),
            str_contains($text, 'odd') || (str_contains($text, 'risky') && empty($context['development'])) => ['decision' => 'ask', 'reason' => 'Меняется адрес страницы.', 'title' => 'Раздел', 'object' => 'tree'],
            default => ['decision' => 'do', 'title' => 'Раздел', 'object' => 'tree'],
        };
    };
    $p = Projects::create(['name' => 'Роза', 'members' => [$with, $without], 'target' => 'quick_site:1'])['id'];
    $risky = ['args' => ['id' => 2, 'attributes' => ['code' => 'risky']]];
    $modeOf = static fn(int $project): ?string => ChatApi::blank($project)['approval']['mode'] ?? null;

    // ---------- a new project of a site being made ----------
    $ok(ChatApi::blank($p)['approval'] === ['mode' => 'auto', 'site' => ['name' => 'Сайт rosa', 'url' => 'https://rosa.example'], 'closed' => null, 'refusal' => null, 'development' => true], 'a new chat opens in «Подтверждать за меня», the window knows why');
    $old = $send(['project' => $p]);
    $ok($run($old)['approval'] === null, 'a window that says nothing of the mode: asks, as it always did');
    ChatApi::cancel((int)$run($old)['chat_id'], $old);
    $one = $send(['project' => $p, 'approval' => 'auto']);
    $chat = (int)$run($one)['chat_id'];
    $execute($one);
    $start = $store('agentStart', $one);
    $ok($start['approval'] === 'auto' && $start['confirmAll'] === true && $start['audience'] === 'employee', 'the executor is told that nothing is asked');
    $x = $act($one, $risky);
    $ok($x['decision'] === 'do' && $seen['development'] === true && $action($x['ref'])['state'] === 'doing' && $action($x['ref'])['before_key'] !== null, 'what is a question elsewhere is done at once, with its former state in the journal');
    $acted($one, $x['ref']);
    $no = $act($one, ['args' => ['id' => 2, 'x' => 'never']]);
    $ok($no['decision'] === 'no' && $no['reason'] === 'Пустая шапка ломает сайт.', 'what breaks the site is refused');
    $odd = $act($one, ['args' => ['id' => 2, 'x' => 'odd']]);
    $ok($odd['decision'] === 'no' && $odd['reason'] === 'Меняется адрес страницы.' && $action($odd['ref'])['state'] === 'refused' && !str_contains($events($one), 'Нужно ваше подтверждение'), 'a kind that asks all the same: a refusal for the assistant, never a card');
    $broken = $act($one, ['args' => ['id' => 2, 'x' => 'broken']]);
    $ok($broken['decision'] === 'no' && str_contains($broken['reason'], 'повтори позже'), 'a kind that breaks changes nothing and asks nobody');
    // Beyond the site: no key of the CRM, no other target.
    $ok($run($one)['credential'] === null && array_column($log()[count($log()) - 1]['body']['targets'], 'kind') === ['site'] && $code(fn() => $store('previewTree', $one, ['treeId' => 1])) === 400, 'the CRM is closed as ever: the run has the site and nothing else');

    // ---------- the site is handed over in the middle ----------
    $sites[1]['development'] = false;
    $x = $act($one, $risky);
    $ok($x['decision'] === 'ask' && $x['reason'] === 'Меняется адрес страницы.' && empty($seen['development']), 'handed over while the run goes: the very next change is asked');
    $ok(!isset(ChatApi::chat($chat)['approval']['development']) && $modeOf($p) === 'ask', 'the window says nothing of it, a new chat asks: what was offered is no choice');
    $sites[1]['development'] = 1;
    $act($one, $risky);
    $ok(empty($seen['development']), 'only true is true');
    $sites[1]['development'] = true;
    $finish($one);

    // ---------- the ordinary mode, a client ----------
    $two = $send(['project' => $p, 'approval' => 'ask']);
    $execute($two);
    $ok($store('agentStart', $two)['confirmAll'] === false && $code(fn() => $act($two)) === 400, '«Спрашивать разрешение» asks on such a site too');
    $finish($two);
    $ok($modeOf($p) === 'ask' && (new Query())->from(Approval::CHOICE)->where(['ai_project_id' => $p, 'user_id' => 1])->select('mode')->scalar() === 'ask', 'the choice is remembered for the next chat');
    $as($with);
    $ok($modeOf($p) === 'auto', 'and is his own: another employee with the right to the site is not touched by it');
    $as($without);
    $ok(ChatApi::blank($p)['approval'] === null && $code(fn() => $send(['project' => $p, 'approval' => 'auto'])) === 409, 'an employee without the right to the site has no mode at all');
    $as(1);
    $three = $send(['chatId' => $chat]);
    $r = $run($three);
    $c = $row($chat);
    $ok(Approval::everything($r, $c) && !Approval::everything(['space_deal_id' => 5] + $r, $c) && !Approval::everything(['created_by' => $without] + $r, $c) && !Approval::everything(['approval' => null] + $r, $c), 'a client’s run, a run of somebody without the right, an ordinary run: never');
    Space::enter(5);
    $ok(Approval::preset($p, ProjectTargets::state($p, 1)) === 'ask', 'a client is offered nothing new');
    Space::enter(null);
    ChatApi::cancel($chat, $three);

    // ---------- the memory of the choice ----------
    Approval::set($chat, 'ask');
    Approval::set($chat, 'auto');
    $ok($modeOf($p) === 'auto', 'changed in a chat that is there: remembered as well');
    $sites[1]['development'] = false;
    $ok($modeOf($p) === 'auto', 'chosen by himself, it stays when the site is handed over — with its ordinary questions');
    $q = Projects::create(['name' => 'Мак', 'target' => 'quick_site:2'])['id'];
    $ok($modeOf($q) === 'ask', 'a new project of a site handed over asks');
    $four = $send(['project' => $q, 'approval' => 'auto']);
    ChatApi::cancel((int)$run($four)['chat_id'], $four);
    $ok($modeOf($q) === 'auto', 'chosen with the first message: remembered');
    ProjectTargets::remove($q);
    ProjectTargets::set($q, 'quick_site:2');
    $ok($modeOf($q) === 'ask', 'the site taken away: the choice is gone with it');
    $sites[1]['development'] = true;

    // ---------- a chat begun by the program, a build ----------
    $n1 = Projects::create(['name' => 'Новый', 'target' => 'quick_site:3'])['id'];
    $begun = ChatApi::begin($n1, 'codex', 'Сайт: новый', [['assistant', 'Бриф готов.']]);
    $ok($row($begun)['approval'] === 'auto' && $row($begun)['approval_record'] === 'quick_site:3' && $modeOf($n1) === 'ask' && $code(fn() => $send(['chatId' => $begun])) === 409, 'the site is still being created: the chat has the mode already, orders wait for the site');
    $sites[3]['state'] = 'ready';
    $five = $send(['chatId' => $begun]);
    $ok($run($five)['approval'] === 'auto' && Approval::everything($run($five), $row($begun)), 'and work in it when it is there');
    ChatApi::cancel($begun, $five);
    $bare = Projects::create(['name' => 'Сам'])['id'];
    ProjectTargets::remove($n1);
    ProjectTargets::set($bare, 'quick_site:3');
    $six = $send(['project' => $bare]);
    $asks = (int)$run($six)['chat_id'];
    ChatApi::cancel($asks, $six);
    $build = (int)ChatApi::send(['chatId' => $asks, 'message' => 'Собери сайт по брифу.', 'clientKey' => 'confirm-all-' . bin2hex(random_bytes(8))], [], 'auto')['id'];
    $ok($run($build)['approval'] === 'auto' && $row($asks)['approval'] === 'auto' && $row($asks)['approval_run'] === null, 'after «Собрать сайт» the chat keeps the mode');
    ChatApi::cancel($asks, $build);
    Approval::set($asks, 'ask');
    $again = (int)ChatApi::send(['chatId' => $asks, 'message' => 'Собери сайт по брифу.', 'clientKey' => 'confirm-all-' . bin2hex(random_bytes(8))], [], 'auto')['id'];
    $ok($run($again)['approval'] === 'auto' && (int)$row($asks)['approval_run'] === $again, 'chosen to be asked: only for the build, as before');
    echo "OK: $checks checks — a site being made: nothing is asked, whom it does not concern, the memory of the choice.\n";
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . "\n" . substr($error->getTraceAsString(), 0, 1200) . "\n");
    $exit = 1;
} finally {
    Space::enter(null);
    $transaction->rollBack();
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob("$dir/*") ?: []);
    @rmdir($dir);
}
exit($exit);
