<?php
/**
 * Shared skills (src/Skills.php, knowledge/): the words for an employee and a client from one text, files of a skill only by their
 * names, the order of samples by the project, and the samples themselves. No database, no site.
 *
 *   php tests/skills.php [<src/ai/SiteMarkup.php of cms-hosting> [<vendor/autoload.php with mck89/peast>]]
 *
 * With the rules of cms-hosting every sample is also judged as the site would judge it: none may stop the assistant with a question.
 */
require dirname(__DIR__) . '/src/Skills.php';
require dirname(__DIR__) . '/src/SiteSets.php';

use skeeks\cms\ai\service\Skills;

$checks = 0;
$ok = static function ($condition, string $label) use (&$checks) {
    if (!$condition) {
        fwrite(STDERR, "FAILED: $label\n");
        exit(1);
    }
    echo 'ok ' . ++$checks . " — $label\n";
};
$by = static fn(array $skills) => array_column($skills, null, 'name');
// Two ways to make a site: by the brief (the ordinary one) and by the samples.
$brief = [$by(Skills::forRun(false, 'quick_site', 5)), $by(Skills::forRun(true, 'quick_site', 5))];
$staff = $by(Skills::forRun(false, 'quick_site', 5, 'kit'));
$client = $by(Skills::forRun(true, 'quick_site', 5, 'kit'));
$ok(array_keys($brief[0]) === ['site-content', 'quick_site', 'frontend-design', 'site_brief'] && array_keys($brief[1]) === ['quick_site', 'frontend-design', 'site_brief'], 'by the brief: its skill and frontend-design, never the samples beside them');
$text = implode("\n", array_merge(array_column($brief[0], 'body'), array_column($brief[1], 'body')));
$ok(!preg_match('/site_compose|site_build|^\[[а-я ]+\] /mu', $text) && str_contains($brief[1]['quick_site']['body'], 'сначала навык site_brief') && !str_contains($staff['quick_site']['body'], 'site_brief'), 'each way reads only of itself, no marks are left');
$own = $brief[1]['quick_site']['body'] . $brief[1]['site_brief']['body'];
$ok(!preg_match('/\bCRM\b|сотрудник|админк|движ(ок|к)|модел[ьи]|openai|anthropic|claude|codex|gpt|kimi/iu', $own) && str_contains($own, 'site_pictures') && $brief[0]['site_brief']['body'] === $brief[1]['site_brief']['body'], 'a client reads nothing of the studio in our own words, his site is made the same way');
$folder = dirname(__DIR__) . '/knowledge/targets/quick_site/skills/frontend-design/';
$ok(is_file($folder . 'LICENSE.txt') && str_contains((string)file_get_contents($folder . 'LICENSE.txt'), 'Apache License') && is_file($folder . 'NOTICE.md') && sha1(str_replace("\r\n", "\n", (string)file_get_contents($folder . 'SKILL.md'))) === '0104e02516f7149f19eceab54581762f53a4174c', 'frontend-design is as its authors wrote it, with the licence and where it is from');
$ok(mb_strlen($brief[1]['site_brief']['body']) < 9900 && max(array_map(static fn($s) => mb_strlen($s['description']), $brief[1])) <= 260, 'the skill of the brief is short: ' . mb_strlen($brief[1]['site_brief']['body']));
// Scripts of pages: a skill of its own and other lines in the two that speak of them, only for a run that may write one.
$with = [$by(Skills::forRun(false, 'quick_site', 5, 'brief', 'base', true)), $by(Skills::forRun(true, 'quick_site', 5, 'brief', 'base', true))];
$ok(!isset($brief[0]['page_script'], $brief[1]['page_script'], $staff['page_script']) && !in_array('page_script', Skills::names(true, 'quick_site'), true) && isset($with[0]['page_script'], $with[1]['page_script']) && !preg_match('/page_script/', $text), 'the skill of scripts comes only to a run that may write one');
$ok(str_contains($brief[1]['site_brief']['body'], '- Скриптов нет.') && !str_contains($with[1]['site_brief']['body'], 'Скриптов нет') && str_contains($with[1]['site_brief']['body'], 'page_script') && str_contains($with[1]['quick_site']['body'], 'page_script') && !preg_match('/^\[/mu', $with[1]['quick_site']['body'] . $with[1]['site_brief']['body']), 'one rule about scripts, never both');
$ok($with[1]['page_script']['files'] === ['calculator.js', 'filter.js', 'gallery.js', 'scene.html', 'scene.js'] && mb_strlen($with[1]['page_script']['body']) < 5000 && mb_strlen($with[1]['page_script']['description']) <= 260 && !preg_match('/\bCRM\b|сотрудник|админк|движ(ок|к)|модел[ьи]|openai|anthropic|claude|codex/iu', $with[1]['page_script']['body']), 'the skill of scripts is short and is read by a client as well: ' . mb_strlen($with[1]['page_script']['body']));
if (is_file((string)($argv[2] ?? '')) && is_file(dirname((string)($argv[1] ?? '')) . '/SiteScript.php')) {
    require $argv[2];
    require_once $argv[1];
    require_once dirname($argv[1]) . '/SiteScript.php';
    foreach ($with[1]['page_script']['files'] as $file) {
        $sample = (string)Skills::file(true, 'quick_site', 'page_script', $file);
        $why = str_ends_with($file, '.html') ? (new \skeeks\hosting\ai\SiteMarkup(['https://a.example']))->closed()->html($sample) : \skeeks\hosting\ai\SiteScript::check($sample);
        $ok($why === null, $file . ' passes the rules of the site' . $why);
    }
}
$all = implode("\n", array_merge(array_column($staff, 'body'), array_column($client, 'body'), array_column($client, 'description')));

$ok(array_keys($staff) === ['site-content', 'quick_site', 'site_build'] && array_keys($client) === ['quick_site', 'site_build'], 'a site gives two skills; the skills of the studio only to an employee');
$ok(array_keys($by(Skills::forRun(false, null, 5))) === ['site-content'] && Skills::forRun(true, null, 5) === [] && Skills::forRun(true, '../client', 5) === [], 'without a site none of them');
$ok(!preg_match('/^\[(сотруднику|клиенту)\]|\{\{каталог/mu', $all), 'no marks of the source are left');
$ok(preg_match('/до трёх картинок/u', $staff['site_build']['body']) && !preg_match('/до трёх картинок/u', $client['site_build']['body']) && preg_match('/создавай одну картинку/u', $client['site_build']['body']), 'pictures without a question: three for an employee, one for a client');
$ok(!preg_match('/\bCRM\b|сотрудник|админк|движ(ок|к)|модел[ьи]/iu', implode("\n", array_column($client, 'body'))), 'a client reads nothing of the studio and of what the assistant is made of');
$files = $client['site_build']['files'];
$texts = array_combine($files, array_map(static fn($f) => Skills::file(true, 'quick_site', 'site_build', $f), $files));
$ok(!preg_match('/openai|anthropic|claude|codex|gpt|kimi|moonshot|deepseek|gemini/i', $all . implode("\n", $texts)), 'no names of those who make the models');
$ok(count($files) >= 36 && !array_filter($texts, static fn($t) => !is_string($t) || $t === '') && $files === $staff['site_build']['files'] && !isset($client['quick_site']['files']), count($files) . ' files, each is given by its name');
$ok(count(array_filter(['../SKILL.md', 'hero/../base.css', '/etc/passwd', 'hero', '', null, ['base.css'], 'hero/arc.html%00', 'HERO/arc.html'], static fn($f) => Skills::file(true, 'quick_site', 'site_build', $f) !== null)) === 0
    && Skills::file(true, 'quick_site', 'site-content', 'base.css') === null && Skills::file(true, null, 'site_build', 'base.css') === null && Skills::file(true, 'quick_site', '../site_build', 'base.css') === null, 'nothing else is given: a path, another skill, a run without a site');
$order = static function (int $project, string $group = 'hero/') use ($by) { preg_match_all('~^- `(' . $group . '[\w-]+)` — ~mu', strstr($by(Skills::forRun(true, 'quick_site', $project, 'kit'))['site_build']['body'], '### Характеры'), $m); return $m[1]; };
$first = array_map(static fn($p) => $order($p)[0], range(1, 48));
$look = array_map(static fn($p) => $order($p, '')[0], range(1, 48));
$ok($order(5) === $order(5) && count(array_unique($first)) >= 7 && max(array_count_values($first)) < 16 && count(array_unique($look)) >= 7 && max(array_count_values($look)) < 16, 'the order of samples and characters is the project\'s own: the same for one, none is the first for all');
$ok(count($order(5)) === 3, 'only three first screens are described to one project');
$names = array_values(array_filter(array_map(static fn($f) => preg_match('~^(characters)/([\w-]+)\.css$|^([\w-]+/[\w-]+)\.html$~', $f, $m) ? ($m[3] ?? $m[2]) : null, $files)));
$ok(!array_filter([1, 5, 48], static function ($p) use ($by, $names) {
    $list = strstr($by(Skills::forRun(true, 'quick_site', $p, 'kit'))['site_build']['body'], '### Характеры');
    return array_filter($names, static fn($n) => substr_count($list, '`' . $n . '`') !== 1);
}), count($names) . ' characters and blocks are named, each once');
$ok(!array_filter($texts, static fn($t) => !preg_match('~^(?:<!--|/\*)\s*.{40,}?(?:-->|\*/)~su', $t)) && !array_filter($texts, static fn($t, $f) => str_ends_with($f, '.html') && !preg_match('~^<!--[^\n]*Кому: [^\n]*-->~u', $t), ARRAY_FILTER_USE_BOTH), 'every file says what it is and whom it suits');
$ok(!array_filter($texts, static fn($t, $f) => str_starts_with($f, 'hero/') && !preg_match('/@media \(prefers-reduced-motion:no-preference\)\{\s*\.[\w-]+ [^{]+\{animation:[\w-]+ [\d.]+s/', $t), ARRAY_FILTER_USE_BOTH), 'every first screen moves by itself when it is opened, not only after the scroll');
$characters = array_filter($texts, static fn($f) => str_starts_with($f, 'characters/'), ARRAY_FILTER_USE_KEY);
$ok(count($characters) === 8 && !array_filter($characters, static fn($t) => array_filter(['fonts', 'families', 'hero', 'header', 'footer', 'blocks'], static fn($k) => !preg_match('/^' . $k . ': \S/m', $t)) || array_filter(['em', 'bg', 'ink', 'muted', 'soft', 'accent', 'on-accent', 'display', 'text'], static fn($v) => !str_contains($t, '--' . $v . ':'))), 'eight characters, each whole: fonts, colours, what suits it');
$ok(max(array_map(static fn($s) => mb_strlen($s['description']), $client)) <= 230 && mb_strlen($client['site_build']['body']) < 14000, 'what every order carries is short, the text is ' . mb_strlen($client['site_build']['body']) . ': ' . array_sum(array_map(static fn($s) => mb_strlen($s['name'] . $s['description']) + 5, $client)) . ' characters');

foreach ($texts as $file => $text) {
    $css = str_ends_with($file, '.css');
    $bad = [];
    preg_match('/<script|\son\w+=|https?:|\/\/fonts|@import/i', $text) && $bad[] = 'a script or a foreign address';
    preg_match('/animation(?!-)[^;}]*:|animation:/', $text) && !preg_match('/prefers-reduced-motion/', $text) && $bad[] = 'motion for those who switched it off';
    preg_match('/animation-timeline/', $text) && !preg_match('/@supports \(animation-timeline:view\(\)\)/', $text) && $bad[] = 'a scroll effect without a fallback';
    preg_match('/class="[^"]*\b(row|col|card|lead|nav|navbar|container|badge|modal|collapse|fade|show)\b/', $text) && $bad[] = 'a class of the theme';
    if (!$css) {
        substr_count($text, '<h1') === (str_starts_with($file, 'hero/') ? 1 : 0) || $bad[] = 'h1';
        preg_match_all('/<img [^>]*>/', $text, $m);
        array_filter($m[0], static fn($i) => !preg_match('/ width="\d+" height="\d+"/', $i) || !preg_match('/ alt="/', $i)) && $bad[] = 'a picture without its size or alt';
        str_contains($text, '{{') || $bad[] = 'no marks to fill';
        preg_match('/\d{3}[- ]\d\d[- ]\d\d|\d+ ?₽|₽ ?\d/', $text) && $bad[] = 'something that looks like a real price or phone';
    }
    $ok(!$bad, $file . ($bad ? ': ' . implode(', ', $bad) : ''));
}
if (isset($argv[1])) {
    require_once $argv[1];
    $markup = new \skeeks\hosting\ai\SiteMarkup(['https://site.example']);
    foreach ($texts as $file => $text) {
        $why = str_ends_with($file, '.css') ? $markup->css($text) : $markup->html((string)preg_replace(['/mailto:\{\{[^{}]+\}\}/', '/\{\{[^{}]+\}\}/'], ['mailto:a@b.ru', 'x'], $text));
        $ok($why === null, $file . ' is written to a site without a question' . ($why === null ? '' : ': ' . $why));
    }
} else {
    echo "SKIP — the rules of the site: no path to SiteMarkup.php\n";
}
echo "OK: $checks checks\n";
