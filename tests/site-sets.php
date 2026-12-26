<?php
/**
 * Sets of skills for a site (src/SiteSets.php, Skills, SiteBrief::forModel; docs/site-sets.md): what a run of each set gets and what it never meets, whose
 * choice the look is, the advice of site_craft beside the brief, the look and the check, the texts of others — nothing that starts by itself and their
 * licences. No database, no site, the programs of others are read and not started.
 *
 *   php tests/site-sets.php
 */
foreach (['SiteSets', 'Skills', 'SiteKinds', 'SiteLook', 'SiteBrief'] as $class) {
    require dirname(__DIR__) . '/src/' . $class . '.php';
}

use skeeks\cms\ai\service\SiteBrief;
use skeeks\cms\ai\service\SiteLook;
use skeeks\cms\ai\service\SiteSets;
use skeeks\cms\ai\service\Skills;

$checks = 0;
$ok = static function ($condition, string $label) use (&$checks) {
    if (!$condition) {
        fwrite(STDERR, "FAILED: $label\n");
        exit(1);
    }
    echo 'ok ' . ++$checks . " — $label\n";
};
$root = dirname(__DIR__) . '/knowledge/targets/quick_site/';
$run = static fn(string $set, bool $client = true, string $way = 'brief'): array => array_column(Skills::forRun($client, 'quick_site', 5, $way, $set), null, 'name');
$text = static fn(array $skills): string => implode("\n", array_map(static fn($s) => $s['name'] . "\n" . $s['description'] . "\n" . $s['body'], $skills));
[$base, $craft, $four] = [$run('base'), $run('craft'), $run('four')];

// ---------- each has its own ----------
$ok(array_keys($base) === ['quick_site', 'frontend-design', 'site_brief'] && array_keys($craft) === ['quick_site', 'frontend-design', 'site_brief', 'site_craft']
    && array_keys($four) === ['quick_site', 'site_brief', 'emil-design-eng', 'taste-skill', 'ui-ux-pro-max'], 'the skills of every set');
$ok(array_keys($run('four', false)) === ['site-content', ...array_keys($four)] && $run('no-such') === $base && $run('../sets/four') === $base, 'an employee has those of the studio as well; an unknown name is the ordinary set');
$ok($run('four', true, 'kit') === $run('base', true, 'kit') && !array_filter(array_keys($run('four', true, 'kit')), static fn($n) => isset($four[$n]) && $n !== 'quick_site'), 'the former way of making has no sets');
$ours = ['base' => $text($base), 'craft' => $text($craft), 'four' => $text(array_intersect_key($four, ['quick_site' => 1, 'site_brief' => 1]))];
$ok(!preg_match('/site_craft|taste|ui-ux|emil/i', $ours['base']) && !preg_match('/taste|ui-ux|emil|impeccable/i', $ours['craft']) && !preg_match('/site_craft|frontend-design|look обязателен|выбирает программа|fonts\.css|drawing\.(say|floor)/u', $text($four)), 'none reads of another set, and the one of the skills is not told of a look by the program');
$ok(!array_filter($ours, static fn($t) => preg_match('/^\[[а-я_ a-z]+\] /mu', $t)), 'no marks are left');
foreach (['craft' => 'site_craft', 'four' => 'ui-ux-pro-max'] as $set => $name) {
    $ok(!array_filter(array_diff(array_keys(SiteSets::titles()), [$set]), static fn($other) => isset($run($other)[$name]) || Skills::file(true, 'quick_site', $name, 'data/styles.csv', $other) !== null), $name . ': neither its text nor its files come to another set');
}
// The words for the set of today are the ones there were before the sets: its lines are only marked, never changed for the sake of another set.
$lines = array_filter(preg_split('/\R/u', (string)file_get_contents($root . 'skills/site_brief/SKILL.md')), static fn($l) => !preg_match('/^(\[(в один заход|без скрипта)\] )?\[(вид навыков|с site_craft|сотруднику|из набора|в заходах|со скриптом)\]/u', $l));
$ok(count($lines) > 60 && implode("\n", preg_replace('/^(\[(вид программы|клиенту|по брифу|в один заход|без скрипта)\] ?)+/u', '', $lines)) === $base['site_brief']['body'] && substr_count($base['site_brief']['body'], 'look обязателен') === 1, 'the ordinary set reads every line of its own and no other');
// The first site in passes (SitePasses): the same skills, a few lines instead of others.
$inPasses = static fn(string $set): string => implode("\n", array_column(Skills::forRun(true, 'quick_site', 5, 'brief', $set, false, true), 'body'));
foreach (array_keys(SiteSets::titles()) as $set) {
    $t = $inPasses($set);
    $ok(str_contains($t, 'site_plan') && str_contains($t, 'коротко на первом экране и подробно в своём разделе') && !str_contains($t, 'не больше двух раз') && str_contains($text($run($set)), 'не больше двух раз') && !preg_match('/Снимков — два|обычно 4–8|закажи все сразу|в уме, без лишних|^\[[а-я_ a-z]+\] /mu', $t) && !str_contains($text($run($set)), 'site_plan'), "$set: in passes nothing is told of one go, and the other way round");
}
$ok(str_contains($inPasses('four'), 'Чисел автора не держись') && !str_contains($text($four), 'Чисел автора') && str_contains($inPasses('four'), 'ничего не выдумывай') && str_contains($inPasses('base'), 'look обязателен'), 'the numbers of the author are put aside in passes only; the truth and the look of the program stay');
$ok(str_contains($craft['site_brief']['body'], 'прочитай site_craft') && str_replace("- До вёрстки прочитай site_craft: картинки, буквы, кнопки, движение, первый экран.\n", '', $craft['site_brief']['body']) === $base['site_brief']['body'], 'the set with site_craft has one line more');

// ---------- whose choice the look is ----------
$brief = ['kind' => 'venue', 'state' => 'build', 'look' => SiteLook::pick(['kind' => 'venue', 'photos' => true, 'made' => true, 'own' => false, 'drawing' => false], [], 'x')] + SiteBrief::blank();
$ok(!SiteSets::free('base') && !SiteSets::free('craft') && SiteSets::free('four'), 'the setting of a set says who chooses the look');
foreach (['base', 'craft'] as $set) {
    $m = SiteBrief::forModel($brief, $set);
    $ok(count(array_intersect_key($m['look'], array_flip(['hero', 'fonts', 'palette', 'order', 'footer', 'motion', 'manner']))) === 7 && !isset($m['lookBy']), $set . ': the look of the program, whole');
}
$m = SiteBrief::forModel($brief, 'four');
$ok(array_keys($m['look']) === ['manner'] && $m['lookBy'] === 'skills' && !array_intersect([$m['look']['manner']['say']], array_column(array_map(static fn($c) => ['say' => SiteLook::title('manner', $c)], SiteLook::values()['manner']), 'say')), 'four: nothing of the look is imposed, even one chosen before');
$ok(str_contains($m['look']['manner']['prompt'], 'no people') && empty($m['look']['manner']['figures']) && str_contains($m['look']['manner']['prompt'], 'logos') && $m['pictures'] === 'made', 'four: pictures are made and have what a picture never has');
$ok(SiteBrief::forModel(['state' => 'talk'] + $brief, 'four')['look'] === null && array_keys(SiteBrief::forModel(['plain' => true] + $brief, 'four')['look']) === ['drawing'] && SiteBrief::forModel(['fields' => ['photos' => ['v' => 'none', 'from' => 'said', 'k' => 'venue']]] + $brief, 'four')['look'] === [], 'four: no look before the build; a drawing by code in any way when nothing can be made; nothing when pictures are refused');
$named = SiteBrief::forModel(['fields' => ['look.manner' => ['v' => 'watercolor', 'from' => 'said', 'k' => 'venue']]] + $brief, 'four')['look'];
$ok($named === ['manner' => SiteLook::manner('watercolor')] && SiteBrief::forModel(['fields' => ['photos' => ['v' => 'own', 'from' => 'said', 'k' => 'venue']]] + $brief, 'four')['pictureLimit'] === 2 && $m['pictureLimit'] === 16, 'four: a manner named by the person is his word; the number of pictures is limited as with any set');
$ok(array_diff_key($m, ['look' => 1, 'lookBy' => 1]) === array_diff_key(SiteBrief::forModel($brief), ['look' => 1]), 'four: all the rest of the brief is the same');

// ---------- the scenes: a matter of the brief, not of a taste ----------
$told = ['fields' => ['content.facts' => ['v' => array_map(static fn($t) => ['title' => $t], ['Окошко кассира', 'Обжарка по вторникам', 'Компостер', 'Лавка у пути', 'Чабрец с дачи', 'Гудок в полдень']), 'from' => 'said', 'k' => 'venue']]] + $brief;
$scenes = array_map(static fn($set) => SiteBrief::forModel($told, $set)['scenes'], array_keys(SiteSets::titles()));
$ok(array_column($scenes[0], 'scene') === ['main', 'side', 'side', 'side', 'side', null] && $scenes[0] === $scenes[1] && $scenes[0] === $scenes[2] && SiteBrief::forModel($told, 'four')['first'] === true, 'the facts and their scenes are the same with every set');
$about = static fn(array $skills): array => array_values(preg_grep('/content\.facts|\*\*scenes\*\*|План — по сценам|Мысль pages\.heading|Не выдавай созданное|\["scenes"\]/u', preg_split('/\R/u', $skills['site_brief']['body'])));
$ok(count($about($base)) === 6 && $about($base) === $about($craft) && $about($base) === $about($four), 'the words of facts, scenes, the plan of pictures and what is never made are the same line by line');
$ok(substr_count($four['site_brief']['body'], 'scene — id её сцены, scale') === 1 && substr_count($base['site_brief']['body'], 'scene — id её сцены, scale') === 1, 'a picture is ordered for its scene and with its scale by every set');

// ---------- site_craft beside the brief, the look and the check ----------
$body = $craft['site_craft']['body'];
$ok(strlen((string)file_get_contents($root . 'sets/craft/site_craft/SKILL.md')) <= 9216, 'site_craft is not longer than 9 KB: ' . strlen($body));
$ok(!preg_match('/<script|javascript|\bjs\b|addEventListener|querySelector|IntersectionObserver|react|gsap|npm|onclick|скрипт/iu', $body), 'site_craft: no advice that needs a script');
$fonts = array_unique(array_merge(...array_map(static fn($f) => array_slice(SiteLook::words(['hero' => 'split', 'fonts' => $f, 'palette' => 'fir', 'order' => 'rail', 'footer' => 'line', 'motion' => 'lift'])['fonts'], 0, 2), SiteLook::values()['fonts'])));
$ok(!preg_match('/googleapis|font-family:|@font-face/i', $body) && !array_filter($fonts, static fn($f) => mb_strlen($f) > 4 && str_contains($body, $f)) && str_contains($body, 'Бери только шрифты из fonts'), 'site_craft names no font of its own: only those of the look, all with Cyrillic');
$ok(!preg_match('/#[0-9a-f]{3,8}\b|rgb\(/i', $body) && !array_filter(SiteLook::values()['palette'], static fn($p) => str_contains($body, $p)), 'site_craft names no colour');
$ok(preg_match('/Главное — бриф.+затем look, затем этот навык/u', $body) && preg_match('/4\.5 : 1.+24 px — 3 : 1/u', $body) && str_contains($body, 'от 44 px') && str_contains($body, 'prefers-reduced-motion: no-preference') && !preg_match('/infinite/', $body), 'site_craft: the brief first, the numbers of the check, motion as the check wants it');
$ok(!preg_match('/data-scene|content\.facts|\bscale:|\bside\b|detail|соседн\S+ (сцен|блок)|план картин/iu', $body) && str_contains($body, 'картинка главной сцены'), 'site_craft: leans on the scenes and does not tell their rules again');
$ok(str_contains($body, 'событие первого экрана 1–2 с') && !preg_match('/\b(?:[3-9]|\d\d)(?:–\d+)? с\b/u', $body), 'site_craft: motion of the first screen is over while the check looks, two seconds');
$ok(!preg_match('/\bCRM\b|сотрудник|админк|движ(ок|к)|модел[ьи]|openai|anthropic|claude|codex|gpt|kimi/iu', $body), 'site_craft: nothing of the studio and of what the assistant is made of');

$ok(str_contains($body, 'в subject о них не пиши') && str_contains($body, 'site_pictures') && !preg_match('/сними|сфотографир|закажи (команд|зал|здани)|интерьер|бариста/iu', $body), 'site_craft: pictures as site_pictures takes them — the manner, the colour and the size are the program\'s, nothing it refuses');

// ---------- the texts of others ----------
$tree = static fn(string $folder): array => array_values(array_filter(array_map(static fn($f) => str_replace('\\', '/', (string)$f), iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)), false)), 'is_file'));
foreach (['site_craft' => 'craft', 'taste-skill' => 'four', 'emil-design-eng' => 'four', 'ui-ux-pro-max' => 'four'] as $name => $set) {
    $notice = (string)file_get_contents($root . "sets/$set/$name/NOTICE.md");
    $licences = implode('', array_map('file_get_contents', glob($root . "sets/$set/$name/LICENSE*.txt")));
    $ok(preg_match('/\b[0-9a-f]{40}\b/', $notice) && preg_match('/MIT/', $notice) && preg_match('/Permission is hereby granted/', $licences) && preg_match('/Copyright \(c\) 20\d\d/', $licences), $name . ': where it is from, the commit and the licence');
}
$ok(str_contains((string)file_get_contents($root . 'sets/craft/site_craft/LICENSE-APACHE.txt'), 'Apache License') && str_contains((string)file_get_contents($root . 'sets/craft/site_craft/NOTICE.md'), 'файл изменён'), 'site_craft: the licence of Apache and a word of the changes');
$bad = [];
foreach ($tree($root . 'sets/four') as $path) {
    $t = (string)file_get_contents($path);
    str_ends_with($path, 'SKILL.md') && preg_match('/\A---\n(.*?)\n---\n/s', str_replace("\r\n", "\n", $t), $head) && preg_match('/^(hooks|allowed-tools|command|context|agent|disable-model-invocation)\s*:|type: command/m', $head[1]) && $bad[] = "$path: starts by itself";
    preg_match('/^!`|^```!/m', $t) && $bad[] = "$path: a command run while it is read";
    in_array(pathinfo($path, PATHINFO_EXTENSION), ['md', 'csv', 'py', 'txt'], true) || $bad[] = "$path: odd kind of a file";
    if (str_ends_with($path, '.py')) {
        preg_match_all('/^\s*(?:import|from)\s+([\w.]+)/m', $t, $m);
        array_diff($m[1], ['argparse', 'collections', 'core', 'csv', 'datetime', 'design_system', 'difflib', 'hashlib', 'html', 'io', 'itertools', 'json', 'math', 'os', 'pathlib', 'preview', 're', 'reasoning_contract', 'sys', 'tempfile', 'typing', 'unicodedata']) && $bad[] = "$path: another library";
        preg_match('/\b(eval|exec|compile|__import__)\(|os\.(system|popen|exec|spawn)|subprocess|socket|urllib/', preg_replace('/\bre\.compile\(/', '', $t)) && $bad[] = "$path: runs or asks something";
    }
}
$ok(!$bad, 'four: nothing starts by itself, the search has no network and starts no programs ' . implode('; ', $bad));
$ok(!preg_match('/node "|\.mjs"/', $four['taste-skill']['body']) && !array_filter($four['taste-skill']['files'], static fn($f) => !str_ends_with($f, '.md')), 'four: taste-skill without its programs');
$lost = [];
foreach (['taste-skill', 'emil-design-eng', 'ui-ux-pro-max'] as $name) {
    foreach ($four[$name]['files'] ?? [] as $file) {
        Skills::file(true, 'quick_site', $name, $file, 'four') === null && $lost[] = $file;
    }
    is_dir($root . "sets/four/$name/files") && count($tree($root . "sets/four/$name/files")) !== count($four[$name]['files']) && $lost[] = $name;
}
$ok(!$lost && in_array('scripts/search.py', $four['ui-ux-pro-max']['files'], true) && in_array('subskills/image-direction/SKILL.md', $four['taste-skill']['files'], true) && Skills::file(true, 'quick_site', 'ui-ux-pro-max', '../SKILL.md', 'four') === null, 'four: every file is given by its name and nothing else ' . implode(' ', $lost));
$ok(count(array_unique(array_column($four, 'label'))) === 1 && !preg_match('/taste|ux|emil/i', $four['taste-skill']['label']) && count(array_filter($four, static fn($s) => isset($s['label']))) === 3, 'four: the chat calls all three by one plain name');

foreach (['base' => $base, 'craft' => $craft, 'four' => $four] as $set => $skills) {
    echo "size $set: " . array_sum(array_map(static fn($s) => mb_strlen($s['body']), $skills)) . ' characters, ' . implode(', ', array_map(static fn($s) => $s['name'] . ' ' . mb_strlen($s['body']), $skills)) . "\n";
}
echo "OK: $checks checks\n";
