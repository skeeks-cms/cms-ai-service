<?php
/**
 * Sets of skills for a site (src/SiteSets.php, docs/site-sets.md), in process on the local stand: the ordinary set without a word of the studio, the choice
 * for one project and its rights, what a run of each set gets over the bridge and what is written down, an executor that knows nothing of the sets, a site
 * already begun. The executor is a test double, no model. One transaction, rolled back.
 *
 *   SKEEKS_AI_TEST=local php /shared-vendor/skeeks/cms-ai-service/tests/site-sets-stand.php
 */

declare(strict_types=1);

use skeeks\cms\ai\service\AiAccess;
use skeeks\cms\ai\service\ChatApi;
use skeeks\cms\ai\service\Projects;
use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteLook;
use skeeks\cms\ai\service\SiteSets;
use yii\db\Query;

require __DIR__ . '/support/approval-bench.php';
try {
    $olga = (int)(new Query())->from('{{%cms_user}}')->where(['is_active' => 1])->andWhere(['>', 'id', 1])->min('id');
    foreach ([AiAccess::PERMISSION, AiAccess::enginePermission('codex')] as $name) {
        $auth->getAssignment($name, $olga) || $auth->assign($auth->getPermission($name), $olga);
    }
    $auth->invalidateCache();
    foreach (range(1, 6) as $i) {
        TestSiteTarget::$sites[$i] = ['code' => "s$i", 'name' => "Сайт $i", 'url' => "https://s$i.example", 'address' => "https://s$i.sites.example", 'users' => [1, $olga]];
    }
    $next = 0;
    /** The form of the project's settings with some fields changed. */
    $save = static fn(int $project, array $change) => Projects::saveSettings($project, $change + Projects::settings($project));
    $new = static function (?string $set = null) use (&$next, $olga, $save): int {
        $project = (int)Projects::create(['name' => 'Проект ' . ++$next, 'target' => "quick_site:$next", 'members' => [$olga]])['id'];
        $set === null || $save($project, ['siteSet' => $set]);
        return $project;
    };
    $begin = static function (int $project, array $can) use ($send, $execute, $bridge, $run): array {
        $id = $send(['project' => $project, 'message' => 'Кофейня, Липовая, 7, с 8 до 22', 'approval' => 'auto']);
        $execute($id);
        return [$id, (int)$run($id)['chat_id'], $bridge('agentStart', $id, $can)];
    };
    $names = static fn(array $start): array => array_values(array_diff(array_column($start['knowledge']['skills'], 'name'), ['site-content']));
    $fields = array_map(static fn($f, $v) => ['field' => $f, 'value' => $v, 'from' => 'said'], ['about.what', 'contact.phone', 'contact.address', 'contact.hours'], ['кофейня', '84951112233', 'Липовая, 7', 'с 8 до 22']);
    $build = static fn(int $id, array $can): array => $bridge('agentBrief', $id, ['kind' => 'venue', 'build' => true, 'set' => $fields] + $can)['brief'];
    $old = ['brief' => 2];
    $now = ['brief' => 2, 'skillFiles' => 1];
    $looks = static fn(): array => json_decode((string)(new Query())->from(SiteLook::TABLE)->where(['site_id' => (int)Yii::$app->skeeks->site->id])->select('recent')->scalar(), true) ?: [];

    // ---------- the ordinary one ----------
    $p = $new();
    [$id, $chat, $start] = $begin($p, $old);
    $ok(SiteSets::of($p) === 'base' && Projects::settings($p)['siteSet'] === 'base' && $names($start) === ['quick_site', 'frontend-design', 'site_brief'] && $run($id)['site_set'] === 'base', 'nobody has chosen: the set of today, and the run says so');
    $ok(!isset($start['brief']['lookBy']) && $bridge('agentSkillFile', $id, ['skill' => 'ui-ux-pro-max', 'file' => 'data/styles.csv'])['text'] === null, 'no file of another set is given');
    $b = $build($id, ['pictures' => 1]);
    $ok(isset($b['look']['hero'], $b['look']['fonts'], $b['look']['motion']), 'the program has chosen the look');
    $ok($code(fn() => $save($p, ['siteSet' => 'four'])) === 409 && str_contains($text, 'уже начат') && SiteSets::of($p) === 'base', 'a site already begun keeps its set: ' . $text);

    // ---------- with site_craft, an executor of today ----------
    $p = $new('craft');
    [$id, , $start] = $begin($p, $old);
    $ok($names($start) === ['quick_site', 'frontend-design', 'site_brief', 'site_craft'] && $run($id)['site_set'] === 'craft', 'site_craft comes to an executor that knows nothing of the sets');
    $ok(count($build($id, ['pictures' => 1])['look']) === 7, 'the look is still the program\'s, whole');

    // ---------- the skills of others ----------
    $p = $new('four');
    [$id, $chat, $start] = $begin($p, $now);
    $ok($names($start) === ['quick_site', 'site_brief', 'emil-design-eng', 'taste-skill', 'ui-ux-pro-max'] && $run($id)['site_set'] === 'four' && $start['brief']['lookBy'] === 'skills', 'its own skills and nobody else\'s, the look is theirs');
    $ok(str_contains((string)$bridge('agentSkillFile', $id, ['skill' => 'ui-ux-pro-max', 'file' => 'scripts/search.py'])['text'], 'argparse') && $bridge('agentSkillFile', $id, ['skill' => 'site_craft', 'file' => 'x.css'])['text'] === null, 'its files are given by their names');
    $was = $looks();
    $b = $build($id, ['pictures' => 1]);
    $ok($b['state'] === 'build' && array_keys($b['look']) === ['manner'] && SiteBrief::get($p)['look'] === null && $looks() === $was, 'built: no look of the program, neither told nor kept nor counted among the last ones');
    $ok($b['fields']['contact.phone']['value'] === '84951112233' && $b['blocks'] && $b['action'] && $b['ready'], 'the brief and the words of the person stay');
    $again = $bridge('agentBrief', $id, []);
    $ok(array_keys($again['brief']['look']) === ['manner'], 'the check reads the same brief');
    $card = json_encode(ChatApi::chat($chat)['brief'], JSON_UNESCAPED_UNICODE);
    $ok(!preg_match('/four|taste|skill|набор|lookBy/iu', $card), 'the card says nothing of the set');
    SiteBrief::save($chat, ChatApi::chat($chat)['brief']['revision'], 'look.tone', 'dark');
    $ok(SiteBrief::get($p)['look'] === null && $bridge('agentBrief', $id, [])['brief']['fields']['look.tone']['value'] === 'dark', 'a line of the card corrected brings no look of the program either');
    $bridge('agentFinish', $id, ['text' => 'Готово']);

    $p = $new('four');
    [$id, , $start] = $begin($p, $old);
    $ok($names($start) === ['quick_site', 'frontend-design', 'site_brief'] && $run($id)['site_set'] === 'base' && !isset($start['brief']['lookBy']) && isset($build($id, ['pictures' => 1])['look']['hero']), 'an executor that cannot lay the files works as before, and the run says with what');

    // ---------- whose setting it is ----------
    $p = $new();
    $ok($code(fn() => $save($p, ['siteSet' => 'nope'])) === 400, 'an unknown set is not taken');
    $as($olga);
    $ok($code(fn() => $save($p, ['siteSet' => 'craft'])) === 403 && SiteSets::of($p) === 'base', 'a member who does not manage the project does not change it');
    $ok($code(fn() => $save($p, ['instructions' => 'Пиши кратко'])) === 200 && Projects::settings($p)['instructions'] === 'Пиши кратко', 'the form sent back with the same set saves the rest');
    $as(1);
    $ok($code(fn() => $save($p, ['siteSet' => 'craft', 'revision' => 77])) === 409 && SiteSets::of($p) === 'base', 'settings changed by somebody else: neither is saved');
    $save($p, ['siteSet' => 'craft']);
    $save($p, ['siteSet' => 'base']);
    $ok(Projects::row($p)['site_set'] === null, 'taken back while nothing is begun');

    $id = $send(['message' => 'Просто вопрос']);
    $execute($id);
    $bridge('agentStart', $id, $now);
    $ok($run($id)['site_set'] === null, 'a run that is not about a site has no set');
    echo "OK: $checks checks\n";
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
